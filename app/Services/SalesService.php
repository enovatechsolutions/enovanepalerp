<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Client;
use App\Models\CompanySetting;
use App\Models\CreditNote;
use App\Models\CreditNoteItem;
use App\Models\ExchangeRate;
use App\Models\FiscalPeriod;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceItem;
use App\Models\TaxRate;
use App\Support\BikramSambatCalendar;
use App\Support\Money;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class SalesService
{
    public function __construct(
        private readonly JournalPostingService $journalService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function createQuotation(array $data): Quotation
    {
        return DB::transaction(function () use ($data) {
            $client = Client::findOrFail($data['client_id']);
            $date = $data['quotation_date'];
            $bs = BikramSambatCalendar::adToBs($date);
            $currency = strtoupper($data['currency_code'] ?? $client->currency_code);
            $fxRate = $currency === 'NPR'
                ? '1.00000000'
                : (string) ($data['exchange_rate'] ?? ExchangeRate::resolveRate($currency, $date));

            $computed = $this->computeLines($data['items'], $data['supply_type'], $fxRate);

            $quotation = Quotation::create([
                'quotation_number' => $this->nextNumber(CompanySetting::current()?->quotation_prefix ?? 'QTN', $bs['year'], Quotation::class, 'quotation_number'),
                'client_id' => $client->id,
                'quotation_date' => $date,
                'bs_date' => $bs['formatted'],
                'valid_until' => $data['valid_until'] ?? null,
                'supply_type' => $data['supply_type'],
                'currency_code' => $currency,
                'exchange_rate' => $fxRate,
                'subtotal' => $computed['subtotal'],
                'discount_total' => $computed['discount_total'],
                'vat_amount' => $computed['vat_amount'],
                'grand_total' => $computed['grand_total'],
                'base_grand_total' => $computed['base_grand_total'],
                'status' => 'draft',
                'notes' => $data['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            foreach ($computed['lines'] as $line) {
                QuotationItem::create([
                    'quotation_id' => $quotation->id,
                    'item_id' => $line['item_id'],
                    'description' => $line['description'],
                    'quantity' => $line['quantity'],
                    'unit' => $line['unit'],
                    'unit_price' => $line['unit_price'],
                    'discount_amount' => $line['discount_amount'],
                    'tax_rate_id' => $line['tax_rate_id'],
                    'tax_rate_snapshot' => $line['tax_rate_snapshot'],
                    'tax_type_snapshot' => $line['tax_type_snapshot'],
                    'line_subtotal' => $line['line_subtotal'],
                    'tax_amount' => $line['tax_amount'],
                    'line_total' => $line['line_total'],
                    'revenue_account_id' => $line['revenue_account_id'],
                ]);
            }

            $this->auditLogger->log('quotation.created', $quotation, null, ['quotation_number' => $quotation->quotation_number]);

            return $quotation->load(['client', 'items']);
        });
    }

    public function convertQuotationToInvoice(Quotation $quotation, string $invoiceDate): SalesInvoice
    {
        return DB::transaction(function () use ($quotation, $invoiceDate) {
            $locked = Quotation::with(['items', 'client'])->lockForUpdate()->findOrFail($quotation->id);

            if ($locked->status === 'converted' && $locked->converted_invoice_id) {
                throw new LogicException('Quotation has already been converted to an invoice.');
            }

            $invoice = $this->createInvoice([
                'client_id' => $locked->client_id,
                'quotation_id' => $locked->id,
                'invoice_date' => $invoiceDate,
                'due_date' => date('Y-m-d', strtotime($invoiceDate." +{$locked->client->payment_terms_days} days")),
                'supply_type' => $locked->supply_type,
                'currency_code' => $locked->currency_code,
                'exchange_rate' => $locked->exchange_rate,
                'notes' => $locked->notes,
                'items' => $locked->items->map(fn (QuotationItem $item) => [
                    'item_id' => $item->item_id,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit' => $item->unit,
                    'unit_price' => $item->unit_price,
                    'discount_amount' => $item->discount_amount,
                    'tax_rate_id' => $item->tax_rate_id,
                    'revenue_account_id' => $item->revenue_account_id,
                ])->all(),
            ]);

            $locked->update([
                'status' => 'converted',
                'converted_invoice_id' => $invoice->id,
            ]);

            return $invoice;
        });
    }

    public function createInvoice(array $data): SalesInvoice
    {
        return DB::transaction(function () use ($data) {
            $client = Client::findOrFail($data['client_id']);
            $date = $data['invoice_date'];
            $bs = BikramSambatCalendar::adToBs($date);
            $currency = strtoupper($data['currency_code'] ?? $client->currency_code);
            $fxRate = $currency === 'NPR'
                ? '1.00000000'
                : (string) ($data['exchange_rate'] ?? ExchangeRate::resolveRate($currency, $date));

            $computed = $this->computeLines($data['items'], $data['supply_type'], $fxRate);

            $invoice = SalesInvoice::create([
                'invoice_number' => $this->nextNumber(CompanySetting::current()?->sales_invoice_prefix ?? 'INV', $bs['year'], SalesInvoice::class, 'invoice_number'),
                'client_id' => $client->id,
                'quotation_id' => $data['quotation_id'] ?? null,
                'invoice_date' => $date,
                'bs_date' => $bs['formatted'],
                'vat_period' => $bs['vat_period'],
                'due_date' => $data['due_date'] ?? date('Y-m-d', strtotime($date." +{$client->payment_terms_days} days")),
                'supply_type' => $data['supply_type'],
                'currency_code' => $currency,
                'exchange_rate' => $fxRate,
                'subtotal' => $computed['subtotal'],
                'discount_total' => $computed['discount_total'],
                'taxable_amount' => $computed['taxable_amount'],
                'zero_rated_amount' => $computed['zero_rated_amount'],
                'exempt_amount' => $computed['exempt_amount'],
                'vat_amount' => $computed['vat_amount'],
                'grand_total' => $computed['grand_total'],
                'base_taxable_amount' => $computed['base_taxable_amount'],
                'base_zero_rated_amount' => $computed['base_zero_rated_amount'],
                'base_exempt_amount' => $computed['base_exempt_amount'],
                'base_vat_amount' => $computed['base_vat_amount'],
                'base_grand_total' => $computed['base_grand_total'],
                'status' => SalesInvoice::STATUS_DRAFT,
                'payment_status' => SalesInvoice::PAYMENT_UNPAID,
                'created_by' => Auth::id(),
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($computed['lines'] as $line) {
                SalesInvoiceItem::create([
                    'sales_invoice_id' => $invoice->id,
                    ...$line,
                ]);
            }

            $this->auditLogger->log('sales_invoice.created', $invoice, null, ['invoice_number' => $invoice->invoice_number]);

            return $invoice->load(['client', 'items']);
        });
    }

    public function postInvoice(SalesInvoice $invoice): SalesInvoice
    {
        return DB::transaction(function () use ($invoice) {
            $locked = SalesInvoice::with(['client', 'items'])->lockForUpdate()->findOrFail($invoice->id);

            if ($locked->status !== SalesInvoice::STATUS_DRAFT) {
                throw new LogicException("Invoice {$locked->invoice_number} is already {$locked->status}.");
            }

            $this->assertVatPeriodUnlocked($locked->vat_period);

            $settings = CompanySetting::current() ?? throw new LogicException('Company settings are missing.');
            $arAccountId = $locked->client->ar_account_id ?? $settings->ar_account_id;
            $outputVatAccountId = $settings->output_vat_account_id;

            if (! $arAccountId || ! $outputVatAccountId) {
                throw new LogicException('AR or Output VAT control accounts are not configured.');
            }

            $jeLines = [
                [
                    'account_id' => $arAccountId,
                    'client_id' => $locked->client_id,
                    'description' => "Sales Invoice {$locked->invoice_number} — {$locked->client->name}",
                    'debit_npr' => $locked->base_grand_total,
                    'credit_npr' => '0',
                    'currency_code' => $locked->currency_code,
                    'fx_debit' => $locked->grand_total,
                    'fx_credit' => '0',
                    'exchange_rate' => $locked->exchange_rate,
                ],
            ];

            foreach ($locked->items as $item) {
                $jeLines[] = [
                    'account_id' => $item->revenue_account_id,
                    'client_id' => $locked->client_id,
                    'description' => $item->description,
                    'debit_npr' => '0',
                    'credit_npr' => $item->base_line_subtotal,
                    'currency_code' => $locked->currency_code,
                    'fx_debit' => '0',
                    'fx_credit' => $item->line_subtotal,
                    'exchange_rate' => $locked->exchange_rate,
                ];
            }

            if (Money::gt($locked->base_vat_amount, '0')) {
                $jeLines[] = [
                    'account_id' => $outputVatAccountId,
                    'client_id' => $locked->client_id,
                    'description' => "Output VAT 13% on {$locked->invoice_number}",
                    'debit_npr' => '0',
                    'credit_npr' => $locked->base_vat_amount,
                    'currency_code' => $locked->currency_code,
                    'fx_debit' => '0',
                    'fx_credit' => $locked->vat_amount,
                    'exchange_rate' => $locked->exchange_rate,
                ];
            }

            $je = $this->journalService->createAndPost(
                entryDate: $locked->invoice_date->toDateString(),
                description: "Sales Invoice {$locked->invoice_number} ({$locked->client->name})",
                lines: $jeLines,
                sourceType: SalesInvoice::class,
                sourceId: $locked->id,
            );

            $locked->update([
                'status' => SalesInvoice::STATUS_POSTED,
                'journal_entry_id' => $je->id,
                'posted_at' => now(),
                'posted_by' => Auth::id(),
            ]);

            $this->auditLogger->log('sales_invoice.posted', $locked, null, [
                'invoice_number' => $locked->invoice_number,
                'journal_entry_id' => $je->id,
            ]);

            return $locked->fresh(['client', 'items', 'journalEntry']);
        });
    }

    public function reverseInvoice(SalesInvoice $invoice, string $reversalDate, string $reason): SalesInvoice
    {
        return DB::transaction(function () use ($invoice, $reversalDate, $reason) {
            $locked = SalesInvoice::with('journalEntry')->lockForUpdate()->findOrFail($invoice->id);

            if ($locked->status !== SalesInvoice::STATUS_POSTED) {
                throw new LogicException('Only posted invoices can be reversed.');
            }
            if (Money::gt($locked->paid_amount, '0') || Money::gt($locked->tds_withheld_amount, '0') || Money::gt($locked->credited_amount, '0')) {
                throw new LogicException('Cannot reverse an invoice that already has payments or credit notes applied.');
            }

            $this->assertVatPeriodUnlocked($locked->vat_period);

            if ($locked->journalEntry) {
                $this->journalService->reverseEntry($locked->journalEntry, $reversalDate, $reason);
            }

            $locked->update(['status' => SalesInvoice::STATUS_REVERSED]);
            $this->auditLogger->log('sales_invoice.reversed', $locked, null, ['reason' => $reason]);

            return $locked->fresh(['client', 'items', 'journalEntry']);
        });
    }

    public function createAndPostCreditNote(array $data): CreditNote
    {
        return DB::transaction(function () use ($data) {
            $invoice = SalesInvoice::with('client')->lockForUpdate()->findOrFail($data['sales_invoice_id']);
            if ($invoice->status !== SalesInvoice::STATUS_POSTED) {
                throw new LogicException('Credit notes can only be issued against a posted sales invoice.');
            }

            $date = $data['note_date'];
            $bs = BikramSambatCalendar::adToBs($date);
            $this->assertVatPeriodUnlocked($bs['vat_period']);

            $fxRate = (string) $invoice->exchange_rate;
            $invoice->loadMissing('items');
            $originalSnapshotRate = $invoice->items->first()?->tax_rate_snapshot;
            $computed = $this->computeLines(
                $data['items'],
                $invoice->supply_type,
                $fxRate,
                $originalSnapshotRate !== null ? (string) $originalSnapshotRate : null
            );

            $remainingCreditable = Money::sub($invoice->grand_total, $invoice->credited_amount, 2);
            if (Money::gt($computed['grand_total'], $remainingCreditable)) {
                throw new InvalidArgumentException("Credit note total ({$computed['grand_total']}) exceeds remaining invoice amount ({$remainingCreditable}).");
            }

            $cn = CreditNote::create([
                'credit_note_number' => $this->nextNumber(CompanySetting::current()?->credit_note_prefix ?? 'CN', $bs['year'], CreditNote::class, 'credit_note_number'),
                'sales_invoice_id' => $invoice->id,
                'client_id' => $invoice->client_id,
                'note_date' => $date,
                'bs_date' => $bs['formatted'],
                'vat_period' => $bs['vat_period'],
                'reason' => $data['reason'],
                'currency_code' => $invoice->currency_code,
                'exchange_rate' => $fxRate,
                'taxable_amount' => $computed['taxable_amount'],
                'zero_rated_amount' => $computed['zero_rated_amount'],
                'exempt_amount' => $computed['exempt_amount'],
                'vat_amount' => $computed['vat_amount'],
                'grand_total' => $computed['grand_total'],
                'base_taxable_amount' => $computed['base_taxable_amount'],
                'base_vat_amount' => $computed['base_vat_amount'],
                'base_grand_total' => $computed['base_grand_total'],
                'status' => 'draft',
                'created_by' => Auth::id(),
            ]);

            foreach ($computed['lines'] as $line) {
                CreditNoteItem::create([
                    'credit_note_id' => $cn->id,
                    'item_id' => $line['item_id'],
                    'description' => $line['description'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'tax_rate_id' => $line['tax_rate_id'],
                    'tax_name_snapshot' => $line['tax_name_snapshot'],
                    'tax_rate_snapshot' => $line['tax_rate_snapshot'],
                    'tax_type_snapshot' => $line['tax_type_snapshot'],
                    'line_subtotal' => $line['line_subtotal'],
                    'tax_amount' => $line['tax_amount'],
                    'line_total' => $line['line_total'],
                    'base_line_subtotal' => $line['base_line_subtotal'],
                    'base_tax_amount' => $line['base_tax_amount'],
                    'base_line_total' => $line['base_line_total'],
                    'revenue_account_id' => $line['revenue_account_id'],
                ]);
            }

            $settings = CompanySetting::current() ?? throw new LogicException('Company settings missing.');
            $arAccountId = $invoice->client->ar_account_id ?? $settings->ar_account_id;
            $outputVatAccountId = $settings->output_vat_account_id;

            $jeLines = [];
            foreach ($computed['lines'] as $line) {
                $jeLines[] = [
                    'account_id' => $line['revenue_account_id'],
                    'client_id' => $invoice->client_id,
                    'description' => "Credit Note {$cn->credit_note_number}: {$line['description']}",
                    'debit_npr' => $line['base_line_subtotal'],
                    'credit_npr' => '0',
                    'currency_code' => $invoice->currency_code,
                    'fx_debit' => $line['line_subtotal'],
                    'fx_credit' => '0',
                    'exchange_rate' => $fxRate,
                ];
            }

            if (Money::gt($computed['base_vat_amount'], '0')) {
                $jeLines[] = [
                    'account_id' => $outputVatAccountId,
                    'client_id' => $invoice->client_id,
                    'description' => "Output VAT adjustment on {$cn->credit_note_number}",
                    'debit_npr' => $computed['base_vat_amount'],
                    'credit_npr' => '0',
                    'currency_code' => $invoice->currency_code,
                    'fx_debit' => $computed['vat_amount'],
                    'fx_credit' => '0',
                    'exchange_rate' => $fxRate,
                ];
            }

            $jeLines[] = [
                'account_id' => $arAccountId,
                'client_id' => $invoice->client_id,
                'description' => "AR reduction via {$cn->credit_note_number} (Ref: {$invoice->invoice_number})",
                'debit_npr' => '0',
                'credit_npr' => $computed['base_grand_total'],
                'currency_code' => $invoice->currency_code,
                'fx_debit' => '0',
                'fx_credit' => $computed['grand_total'],
                'exchange_rate' => $fxRate,
            ];

            $je = $this->journalService->createAndPost(
                entryDate: $date,
                description: "Sales Credit Note {$cn->credit_note_number} against {$invoice->invoice_number}",
                lines: $jeLines,
                sourceType: CreditNote::class,
                sourceId: $cn->id,
            );

            $cn->update([
                'status' => 'posted',
                'journal_entry_id' => $je->id,
                'posted_at' => now(),
                'posted_by' => Auth::id(),
            ]);

            $newCredited = Money::add($invoice->credited_amount, $computed['grand_total'], 2);
            $effectiveTotal = Money::sub($invoice->grand_total, $newCredited, 2);
            $settled = Money::add($invoice->paid_amount, $invoice->tds_withheld_amount, 2);
            $paymentStatus = Money::gte($settled, $effectiveTotal)
                ? SalesInvoice::PAYMENT_PAID
                : (Money::gt($settled, '0') ? SalesInvoice::PAYMENT_PARTIAL : SalesInvoice::PAYMENT_UNPAID);

            $invoice->update([
                'credited_amount' => Money::normalize($newCredited, 4),
                'payment_status' => $paymentStatus,
            ]);

            $this->auditLogger->log('credit_note.posted', $cn, null, [
                'credit_note_number' => $cn->credit_note_number,
                'sales_invoice_number' => $invoice->invoice_number,
            ]);

            return $cn->fresh(['client', 'salesInvoice', 'items', 'journalEntry']);
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawLines
     */
    private function computeLines(array $rawLines, string $supplyType, string $fxRate, ?string $defaultRateOverride = null): array
    {
        $defaultDomRevId = Account::where('code', '4010')->value('id');
        $defaultExpRevId = Account::where('code', '4020')->value('id');

        $subtotal = '0.00';
        $discountTotal = '0.00';
        $taxable = '0.00';
        $zeroRated = '0.00';
        $exempt = '0.00';
        $vatTotal = '0.00';
        $baseTaxable = '0.00';
        $baseZeroRated = '0.00';
        $baseExempt = '0.00';
        $baseVat = '0.00';
        $lines = [];

        foreach ($rawLines as $raw) {
            $item = ! empty($raw['item_id']) ? Item::find($raw['item_id']) : null;
            $qty = Money::normalize($raw['quantity'] ?? '1', 4);
            $unitPrice = Money::normalize($raw['unit_price'], 4);
            $discount = Money::round($raw['discount_amount'] ?? '0', 2);

            $gross = Money::round(Money::mul($qty, $unitPrice, 4), 2);
            $lineNet = Money::sub($gross, $discount, 2);
            if (Money::lt($lineNet, '0')) {
                throw new InvalidArgumentException('Line net amount cannot be negative.');
            }

            $taxRate = ! empty($raw['tax_rate_id'])
                ? TaxRate::findOrFail($raw['tax_rate_id'])
                : $this->defaultTaxRateForSupply($supplyType);

            $rate = $supplyType === 'domestic_taxable' && $taxRate->tax_type === TaxRate::TYPE_VAT_STANDARD
                ? ($defaultRateOverride !== null && empty($raw['tax_rate_id']) ? $defaultRateOverride : (string) $taxRate->rate)
                : '0.0000';

            $taxType = match ($supplyType) {
                'export_zero_rated' => TaxRate::TYPE_VAT_ZERO,
                'exempt' => TaxRate::TYPE_VAT_EXEMPT,
                default => $taxRate->tax_type,
            };

            $taxAmount = Money::percent($lineNet, $rate, 2);
            $lineTotal = Money::add($lineNet, $taxAmount, 2);

            $baseLineNet = Money::toBaseNpr($lineNet, $fxRate, 2);
            $baseLineTax = Money::toBaseNpr($taxAmount, $fxRate, 2);
            $baseLineTotal = Money::add($baseLineNet, $baseLineTax, 2);

            $revAccountId = $raw['revenue_account_id']
                ?? $item?->revenue_account_id
                ?? ($supplyType === 'export_zero_rated' ? $defaultExpRevId : $defaultDomRevId);

            if (! $revAccountId) {
                throw new LogicException('Revenue account could not be resolved for invoice line.');
            }

            $subtotal = Money::add($subtotal, $gross, 2);
            $discountTotal = Money::add($discountTotal, $discount, 2);
            $vatTotal = Money::add($vatTotal, $taxAmount, 2);
            $baseVat = Money::add($baseVat, $baseLineTax, 2);

            if ($taxType === TaxRate::TYPE_VAT_STANDARD) {
                $taxable = Money::add($taxable, $lineNet, 2);
                $baseTaxable = Money::add($baseTaxable, $baseLineNet, 2);
            } elseif ($taxType === TaxRate::TYPE_VAT_ZERO) {
                $zeroRated = Money::add($zeroRated, $lineNet, 2);
                $baseZeroRated = Money::add($baseZeroRated, $baseLineNet, 2);
            } else {
                $exempt = Money::add($exempt, $lineNet, 2);
                $baseExempt = Money::add($baseExempt, $baseLineNet, 2);
            }

            $lines[] = [
                'item_id' => $item?->id,
                'description' => $raw['description'] ?? $item?->name ?? 'IT Services',
                'quantity' => $qty,
                'unit' => $raw['unit'] ?? $item?->unit ?? 'Project',
                'unit_price' => $unitPrice,
                'discount_amount' => Money::normalize($discount, 4),
                'tax_rate_id' => $taxRate->id,
                'tax_name_snapshot' => $taxRate->name,
                'tax_rate_snapshot' => Money::normalize($rate, 4),
                'tax_type_snapshot' => $taxType,
                'line_subtotal' => Money::normalize($lineNet, 4),
                'tax_amount' => Money::normalize($taxAmount, 4),
                'line_total' => Money::normalize($lineTotal, 4),
                'base_line_subtotal' => Money::normalize($baseLineNet, 4),
                'base_tax_amount' => Money::normalize($baseLineTax, 4),
                'base_line_total' => Money::normalize($baseLineTotal, 4),
                'revenue_account_id' => $revAccountId,
            ];
        }

        $grandTotal = Money::sum([$taxable, $zeroRated, $exempt, $vatTotal], 2);
        $baseGrandTotal = Money::sum([$baseTaxable, $baseZeroRated, $baseExempt, $baseVat], 2);

        return [
            'subtotal' => Money::normalize($subtotal, 4),
            'discount_total' => Money::normalize($discountTotal, 4),
            'taxable_amount' => Money::normalize($taxable, 4),
            'zero_rated_amount' => Money::normalize($zeroRated, 4),
            'exempt_amount' => Money::normalize($exempt, 4),
            'vat_amount' => Money::normalize($vatTotal, 4),
            'grand_total' => Money::normalize($grandTotal, 4),
            'base_taxable_amount' => Money::normalize($baseTaxable, 4),
            'base_zero_rated_amount' => Money::normalize($baseZeroRated, 4),
            'base_exempt_amount' => Money::normalize($baseExempt, 4),
            'base_vat_amount' => Money::normalize($baseVat, 4),
            'base_grand_total' => Money::normalize($baseGrandTotal, 4),
            'lines' => $lines,
        ];
    }

    private function defaultTaxRateForSupply(string $supplyType): TaxRate
    {
        $code = match ($supplyType) {
            'export_zero_rated' => 'VAT-0-EXPORT',
            'exempt' => 'VAT-EXEMPT',
            default => 'VAT-13',
        };

        return TaxRate::where('code', $code)->firstOrFail();
    }

    private function assertVatPeriodUnlocked(string $vatPeriod): void
    {
        $period = FiscalPeriod::where('period_code', $vatPeriod)->first();
        if ($period && $period->is_vat_locked) {
            throw new LogicException("VAT period {$vatPeriod} is locked and cannot accept new VAT postings.");
        }
    }

    private function nextNumber(string $prefix, int $bsYear, string $modelClass, string $column): string
    {
        $pattern = "{$prefix}-{$bsYear}-";
        $latest = $modelClass::where($column, 'like', $pattern.'%')->orderByDesc('id')->value($column);
        $seq = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        return sprintf('%s%05d', $pattern, $seq);
    }
}
