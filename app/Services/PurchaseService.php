<?php

namespace App\Services;

use App\Models\Account;
use App\Models\CompanySetting;
use App\Models\DebitNote;
use App\Models\DebitNoteItem;
use App\Models\ExchangeRate;
use App\Models\FiscalPeriod;
use App\Models\Item;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\TaxRate;
use App\Models\TdsCategory;
use App\Models\TdsEntry;
use App\Models\Vendor;
use App\Support\BikramSambatCalendar;
use App\Support\Money;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class PurchaseService
{
    public function __construct(
        private readonly JournalPostingService $journalService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function createPurchase(array $data): PurchaseInvoice
    {
        return DB::transaction(function () use ($data) {
            $vendor = Vendor::findOrFail($data['vendor_id']);
            $date = $data['bill_date'];
            $bs = BikramSambatCalendar::adToBs($date);
            $currency = strtoupper($data['currency_code'] ?? $vendor->currency_code);
            $fxRate = $currency === 'NPR'
                ? '1.00000000'
                : (string) ($data['exchange_rate'] ?? ExchangeRate::resolveRate($currency, $date));

            $purchaseType = $data['purchase_type'] ?? ($vendor->is_non_resident ? 'reverse_charge_service' : 'local');
            $isReverseCharge = (bool) ($data['is_reverse_charge'] ?? ($purchaseType === 'reverse_charge_service'));

            $computed = $this->computeLines($data['items'], $fxRate, $isReverseCharge);

            $tdsCategory = ! empty($data['tds_category_id'])
                ? TdsCategory::findOrFail($data['tds_category_id'])
                : ($vendor->default_tds_category_id ? TdsCategory::find($vendor->default_tds_category_id) : null);

            $tdsRate = '0.0000';
            $tdsAmount = '0.00';
            $baseTdsAmount = '0.00';

            $tdsEligibleBase = Money::add($computed['taxable_amount'], $computed['exempt_amount'], 2);
            $baseTdsEligibleBase = Money::add($computed['base_taxable_amount'], $computed['base_exempt_amount'], 2);

            if ($tdsCategory && Money::gte($baseTdsEligibleBase, (string) $tdsCategory->threshold_amount)) {
                $tdsRate = (string) $tdsCategory->rate;
                // Nepal Income Tax rule: TDS is calculated on taxable/base amount EXCLUDING VAT
                $tdsAmount = Money::percent($tdsEligibleBase, $tdsRate, 2);
                $baseTdsAmount = Money::toBaseNpr($tdsAmount, $fxRate, 2);
            }

            // For reverse-charge foreign services, vendor invoice amount excludes self-assessed Nepal VAT
            $vendorBilledGrandTotal = $isReverseCharge
                ? Money::add($computed['taxable_amount'], $computed['exempt_amount'], 2)
                : $computed['grand_total'];
            $baseVendorBilledGrandTotal = $isReverseCharge
                ? Money::add($computed['base_taxable_amount'], $computed['base_exempt_amount'], 2)
                : $computed['base_grand_total'];

            $netPayable = Money::sub($vendorBilledGrandTotal, $tdsAmount, 2);
            $baseNetPayable = Money::sub($baseVendorBilledGrandTotal, $baseTdsAmount, 2);

            $bill = PurchaseInvoice::create([
                'bill_number' => $this->nextNumber(CompanySetting::current()?->purchase_invoice_prefix ?? 'BILL', $bs['year'], PurchaseInvoice::class, 'bill_number'),
                'vendor_invoice_number' => $data['vendor_invoice_number'],
                'vendor_id' => $vendor->id,
                'bill_date' => $date,
                'bs_date' => $bs['formatted'],
                'vat_period' => $bs['vat_period'],
                'due_date' => $data['due_date'] ?? date('Y-m-d', strtotime($date." +{$vendor->payment_terms_days} days")),
                'purchase_type' => $purchaseType,
                'is_reverse_charge' => $isReverseCharge,
                'customs_declaration_no' => $data['customs_declaration_no'] ?? null,
                'currency_code' => $currency,
                'exchange_rate' => $fxRate,
                'taxable_amount' => $computed['taxable_amount'],
                'exempt_amount' => $computed['exempt_amount'],
                'input_vat_total' => $computed['input_vat_total'],
                'claimable_vat_amount' => $computed['claimable_vat_amount'],
                'non_claimable_vat_amount' => $computed['non_claimable_vat_amount'],
                'reverse_charge_vat_amount' => $isReverseCharge ? $computed['input_vat_total'] : '0.0000',
                'tds_category_id' => $tdsCategory?->id,
                'tds_rate_snapshot' => Money::normalize($tdsRate, 4),
                'tds_amount' => Money::normalize($tdsAmount, 4),
                'grand_total' => Money::normalize($vendorBilledGrandTotal, 4),
                'net_payable_amount' => Money::normalize($netPayable, 4),
                'base_taxable_amount' => $computed['base_taxable_amount'],
                'base_exempt_amount' => $computed['base_exempt_amount'],
                'base_input_vat_total' => $computed['base_input_vat_total'],
                'base_claimable_vat_amount' => $computed['base_claimable_vat_amount'],
                'base_non_claimable_vat_amount' => $computed['base_non_claimable_vat_amount'],
                'base_reverse_charge_vat_amount' => $isReverseCharge ? $computed['base_input_vat_total'] : '0.0000',
                'base_tds_amount' => Money::normalize($baseTdsAmount, 4),
                'base_grand_total' => Money::normalize($baseVendorBilledGrandTotal, 4),
                'base_net_payable_amount' => Money::normalize($baseNetPayable, 4),
                'status' => PurchaseInvoice::STATUS_DRAFT,
                'payment_status' => PurchaseInvoice::PAYMENT_UNPAID,
                'created_by' => Auth::id(),
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($computed['lines'] as $line) {
                PurchaseInvoiceItem::create([
                    'purchase_invoice_id' => $bill->id,
                    ...$line,
                ]);
            }

            $this->auditLogger->log('purchase_invoice.created', $bill, null, ['bill_number' => $bill->bill_number]);

            return $bill->load(['vendor', 'items', 'tdsCategory']);
        });
    }

    public function postPurchase(PurchaseInvoice $bill): PurchaseInvoice
    {
        return DB::transaction(function () use ($bill) {
            $locked = PurchaseInvoice::with(['vendor', 'items'])->lockForUpdate()->findOrFail($bill->id);

            if ($locked->status !== PurchaseInvoice::STATUS_DRAFT) {
                throw new LogicException("Purchase bill {$locked->bill_number} is already {$locked->status}.");
            }

            $this->assertVatPeriodUnlocked($locked->vat_period);

            $settings = CompanySetting::current() ?? throw new LogicException('Company settings missing.');
            $apAccountId = $locked->vendor->ap_account_id ?? $settings->ap_account_id;
            $inputVatAccountId = $settings->input_vat_account_id;
            $reverseChargeVatAccountId = $settings->reverse_charge_vat_account_id;
            $tdsPayableAccountId = $settings->tds_payable_account_id;

            $jeLines = [];

            foreach ($locked->items as $item) {
                // Non-claimable input VAT is capitalized into the expense/asset account
                $expenseOrAssetDebit = Money::add($item->base_line_subtotal, $item->base_non_claimable_vat_amount, 2);

                $jeLines[] = [
                    'account_id' => $item->expense_account_id,
                    'vendor_id' => $locked->vendor_id,
                    'description' => $item->description.(Money::gt($item->base_non_claimable_vat_amount, '0') ? ' (incl. non-claimable VAT)' : ''),
                    'debit_npr' => $expenseOrAssetDebit,
                    'credit_npr' => '0',
                    'currency_code' => $locked->currency_code,
                    'fx_debit' => Money::add($item->line_subtotal, $item->non_claimable_vat_amount, 2),
                    'fx_credit' => '0',
                    'exchange_rate' => $locked->exchange_rate,
                ];
            }

            if (Money::gt($locked->base_claimable_vat_amount, '0')) {
                $jeLines[] = [
                    'account_id' => $inputVatAccountId,
                    'vendor_id' => $locked->vendor_id,
                    'description' => "Claimable Input VAT on {$locked->bill_number}",
                    'debit_npr' => $locked->base_claimable_vat_amount,
                    'credit_npr' => '0',
                    'currency_code' => $locked->currency_code,
                    'fx_debit' => $locked->claimable_vat_amount,
                    'fx_credit' => '0',
                    'exchange_rate' => $locked->exchange_rate,
                ];
            }

            $jeLines[] = [
                'account_id' => $apAccountId,
                'vendor_id' => $locked->vendor_id,
                'description' => "Payable for {$locked->bill_number} — {$locked->vendor->name}",
                'debit_npr' => '0',
                'credit_npr' => $locked->base_net_payable_amount,
                'currency_code' => $locked->currency_code,
                'fx_debit' => '0',
                'fx_credit' => $locked->net_payable_amount,
                'exchange_rate' => $locked->exchange_rate,
            ];

            if (Money::gt($locked->base_tds_amount, '0')) {
                $jeLines[] = [
                    'account_id' => $tdsPayableAccountId,
                    'vendor_id' => $locked->vendor_id,
                    'description' => "TDS Payable ({$locked->tds_rate_snapshot}%) on {$locked->bill_number}",
                    'debit_npr' => '0',
                    'credit_npr' => $locked->base_tds_amount,
                    'currency_code' => $locked->currency_code,
                    'fx_debit' => '0',
                    'fx_credit' => $locked->tds_amount,
                    'exchange_rate' => $locked->exchange_rate,
                ];
            }

            if ($locked->is_reverse_charge && Money::gt($locked->base_reverse_charge_vat_amount, '0')) {
                $jeLines[] = [
                    'account_id' => $reverseChargeVatAccountId,
                    'vendor_id' => $locked->vendor_id,
                    'description' => "Reverse Charge VAT Payable 13% on {$locked->bill_number}",
                    'debit_npr' => '0',
                    'credit_npr' => $locked->base_reverse_charge_vat_amount,
                    'currency_code' => $locked->currency_code,
                    'fx_debit' => '0',
                    'fx_credit' => $locked->reverse_charge_vat_amount,
                    'exchange_rate' => $locked->exchange_rate,
                ];
            }

            $je = $this->journalService->createAndPost(
                entryDate: $locked->bill_date->toDateString(),
                description: "Purchase Bill {$locked->bill_number} ({$locked->vendor->name})",
                lines: $jeLines,
                sourceType: PurchaseInvoice::class,
                sourceId: $locked->id,
            );

            $locked->update([
                'status' => PurchaseInvoice::STATUS_POSTED,
                'journal_entry_id' => $je->id,
                'posted_at' => now(),
                'posted_by' => Auth::id(),
            ]);

            if (Money::gt($locked->base_tds_amount, '0')) {
                TdsEntry::create([
                    'direction' => 'payable',
                    'party_type' => Vendor::class,
                    'party_id' => $locked->vendor_id,
                    'source_type' => PurchaseInvoice::class,
                    'source_id' => $locked->id,
                    'tds_category_id' => $locked->tds_category_id,
                    'tds_rate_snapshot' => $locked->tds_rate_snapshot,
                    'taxable_base_npr' => Money::add($locked->base_taxable_amount, $locked->base_exempt_amount, 4),
                    'tds_amount_npr' => $locked->base_tds_amount,
                    'transaction_date' => $locked->bill_date->toDateString(),
                    'bs_date' => $locked->bs_date,
                    'bs_period' => $locked->vat_period,
                    'status' => 'pending',
                ]);
            }

            $this->auditLogger->log('purchase_invoice.posted', $locked, null, [
                'bill_number' => $locked->bill_number,
                'journal_entry_id' => $je->id,
            ]);

            return $locked->fresh(['vendor', 'items', 'tdsCategory', 'journalEntry']);
        });
    }

    public function reversePurchase(PurchaseInvoice $bill, string $reversalDate, string $reason): PurchaseInvoice
    {
        return DB::transaction(function () use ($bill, $reversalDate, $reason) {
            $locked = PurchaseInvoice::with('journalEntry')->lockForUpdate()->findOrFail($bill->id);

            if ($locked->status !== PurchaseInvoice::STATUS_POSTED) {
                throw new LogicException('Only posted purchase bills can be reversed.');
            }
            if (Money::gt($locked->paid_amount, '0') || Money::gt($locked->debited_amount, '0')) {
                throw new LogicException('Cannot reverse a bill that already has payments or debit notes applied.');
            }

            $this->assertVatPeriodUnlocked($locked->vat_period);

            if ($locked->journalEntry) {
                $this->journalService->reverseEntry($locked->journalEntry, $reversalDate, $reason);
            }

            $locked->update(['status' => PurchaseInvoice::STATUS_REVERSED]);
            TdsEntry::where('source_type', PurchaseInvoice::class)
                ->where('source_id', $locked->id)
                ->update(['status' => 'reversed']);
            $this->auditLogger->log('purchase_invoice.reversed', $locked, null, ['reason' => $reason]);

            return $locked->fresh(['vendor', 'items', 'journalEntry']);
        });
    }

    public function createAndPostDebitNote(array $data): DebitNote
    {
        return DB::transaction(function () use ($data) {
            $bill = PurchaseInvoice::with(['vendor', 'items'])->lockForUpdate()->findOrFail($data['purchase_invoice_id']);
            if ($bill->status !== PurchaseInvoice::STATUS_POSTED) {
                throw new LogicException('Debit notes can only be recorded against a posted purchase bill.');
            }

            $date = $data['note_date'];
            $bs = BikramSambatCalendar::adToBs($date);
            $this->assertVatPeriodUnlocked($bs['vat_period']);

            $fxRate = (string) $bill->exchange_rate;
            $computed = $this->computeLines($data['items'], $fxRate, $bill->is_reverse_charge);

            $noteTotal = $bill->is_reverse_charge
                ? Money::add($computed['taxable_amount'], $computed['exempt_amount'], 2)
                : $computed['grand_total'];
            $baseNoteTotal = $bill->is_reverse_charge
                ? Money::add($computed['base_taxable_amount'], $computed['base_exempt_amount'], 2)
                : $computed['base_grand_total'];

            $remainingDebitable = Money::sub($bill->net_payable_amount, $bill->debited_amount, 2);
            if (Money::gt($noteTotal, $remainingDebitable)) {
                throw new InvalidArgumentException("Debit note amount ({$noteTotal}) exceeds remaining bill payable ({$remainingDebitable}).");
            }

            $dn = DebitNote::create([
                'debit_note_number' => $this->nextNumber(CompanySetting::current()?->debit_note_prefix ?? 'DN', $bs['year'], DebitNote::class, 'debit_note_number'),
                'purchase_invoice_id' => $bill->id,
                'vendor_id' => $bill->vendor_id,
                'note_date' => $date,
                'bs_date' => $bs['formatted'],
                'vat_period' => $bs['vat_period'],
                'reason' => $data['reason'],
                'currency_code' => $bill->currency_code,
                'exchange_rate' => $fxRate,
                'taxable_amount' => $computed['taxable_amount'],
                'exempt_amount' => $computed['exempt_amount'],
                'vat_amount' => $computed['input_vat_total'],
                'claimable_vat_amount' => $computed['claimable_vat_amount'],
                'non_claimable_vat_amount' => $computed['non_claimable_vat_amount'],
                'grand_total' => Money::normalize($noteTotal, 4),
                'base_taxable_amount' => $computed['base_taxable_amount'],
                'base_claimable_vat_amount' => $computed['base_claimable_vat_amount'],
                'base_non_claimable_vat_amount' => $computed['base_non_claimable_vat_amount'],
                'base_grand_total' => Money::normalize($baseNoteTotal, 4),
                'status' => 'draft',
                'created_by' => Auth::id(),
            ]);

            foreach ($computed['lines'] as $line) {
                DebitNoteItem::create([
                    'debit_note_id' => $dn->id,
                    'item_id' => $line['item_id'],
                    'description' => $line['description'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'tax_rate_id' => $line['tax_rate_id'],
                    'tax_name_snapshot' => $line['tax_name_snapshot'],
                    'tax_rate_snapshot' => $line['tax_rate_snapshot'],
                    'tax_type_snapshot' => $line['tax_type_snapshot'],
                    'vat_claimability' => $line['vat_claimability'],
                    'claimable_ratio_snapshot' => $line['claimable_ratio_snapshot'],
                    'line_subtotal' => $line['line_subtotal'],
                    'tax_amount' => $line['tax_amount'],
                    'claimable_vat_amount' => $line['claimable_vat_amount'],
                    'non_claimable_vat_amount' => $line['non_claimable_vat_amount'],
                    'line_total' => $line['line_total'],
                    'base_line_subtotal' => $line['base_line_subtotal'],
                    'base_claimable_vat_amount' => $line['base_claimable_vat_amount'],
                    'base_non_claimable_vat_amount' => $line['base_non_claimable_vat_amount'],
                    'base_line_total' => $line['base_line_total'],
                    'expense_account_id' => $line['expense_account_id'],
                ]);
            }

            $settings = CompanySetting::current() ?? throw new LogicException('Company settings missing.');
            $apAccountId = $bill->vendor->ap_account_id ?? $settings->ap_account_id;
            $inputVatAccountId = $settings->input_vat_account_id;

            $jeLines = [
                [
                    'account_id' => $apAccountId,
                    'vendor_id' => $bill->vendor_id,
                    'description' => "AP reduction via {$dn->debit_note_number} (Ref: {$bill->bill_number})",
                    'debit_npr' => $baseNoteTotal,
                    'credit_npr' => '0',
                    'currency_code' => $bill->currency_code,
                    'fx_debit' => $noteTotal,
                    'fx_credit' => '0',
                    'exchange_rate' => $fxRate,
                ],
            ];

            foreach ($computed['lines'] as $line) {
                $jeLines[] = [
                    'account_id' => $line['expense_account_id'],
                    'vendor_id' => $bill->vendor_id,
                    'description' => "Debit Note {$dn->debit_note_number}: {$line['description']}",
                    'debit_npr' => '0',
                    'credit_npr' => Money::add($line['base_line_subtotal'], $line['base_non_claimable_vat_amount'], 2),
                    'currency_code' => $bill->currency_code,
                    'fx_debit' => '0',
                    'fx_credit' => Money::add($line['line_subtotal'], $line['non_claimable_vat_amount'], 2),
                    'exchange_rate' => $fxRate,
                ];
            }

            if (Money::gt($computed['base_claimable_vat_amount'], '0')) {
                $jeLines[] = [
                    'account_id' => $inputVatAccountId,
                    'vendor_id' => $bill->vendor_id,
                    'description' => "Claimable Input VAT reversal on {$dn->debit_note_number}",
                    'debit_npr' => '0',
                    'credit_npr' => $computed['base_claimable_vat_amount'],
                    'currency_code' => $bill->currency_code,
                    'fx_debit' => '0',
                    'fx_credit' => $computed['claimable_vat_amount'],
                    'exchange_rate' => $fxRate,
                ];
            }

            if ($bill->is_reverse_charge && Money::gt($computed['base_input_vat_total'], '0')) {
                $jeLines[] = [
                    'account_id' => $settings->reverse_charge_vat_account_id,
                    'vendor_id' => $bill->vendor_id,
                    'description' => "Reverse charge VAT reversal on {$dn->debit_note_number}",
                    'debit_npr' => $computed['base_input_vat_total'],
                    'credit_npr' => '0',
                    'currency_code' => $bill->currency_code,
                    'fx_debit' => $computed['input_vat_total'],
                    'fx_credit' => '0',
                    'exchange_rate' => $fxRate,
                ];
            }

            $je = $this->journalService->createAndPost(
                entryDate: $date,
                description: "Purchase Debit Note {$dn->debit_note_number} against {$bill->bill_number}",
                lines: $jeLines,
                sourceType: DebitNote::class,
                sourceId: $dn->id,
            );

            $dn->update([
                'status' => 'posted',
                'journal_entry_id' => $je->id,
                'posted_at' => now(),
                'posted_by' => Auth::id(),
            ]);

            $newDebited = Money::add($bill->debited_amount, $noteTotal, 2);
            $effectivePayable = Money::sub($bill->net_payable_amount, $newDebited, 2);
            $paymentStatus = Money::gte($bill->paid_amount, $effectivePayable)
                ? PurchaseInvoice::PAYMENT_PAID
                : (Money::gt($bill->paid_amount, '0') ? PurchaseInvoice::PAYMENT_PARTIAL : PurchaseInvoice::PAYMENT_UNPAID);

            $bill->update([
                'debited_amount' => Money::normalize($newDebited, 4),
                'payment_status' => $paymentStatus,
            ]);

            $this->auditLogger->log('debit_note.posted', $dn, null, [
                'debit_note_number' => $dn->debit_note_number,
                'purchase_bill_number' => $bill->bill_number,
            ]);

            return $dn->fresh(['vendor', 'purchaseInvoice', 'items', 'journalEntry']);
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawLines
     */
    private function computeLines(array $rawLines, string $fxRate, bool $isReverseCharge): array
    {
        $defaultExpenseId = Account::where('code', '5120')->value('id');
        $defaultVat13 = TaxRate::where('code', 'VAT-13')->firstOrFail();

        $taxable = '0.00';
        $exempt = '0.00';
        $vatTotal = '0.00';
        $claimableTotal = '0.00';
        $nonClaimableTotal = '0.00';
        $baseTaxable = '0.00';
        $baseExempt = '0.00';
        $baseVatTotal = '0.00';
        $baseClaimable = '0.00';
        $baseNonClaimable = '0.00';
        $lines = [];

        foreach ($rawLines as $raw) {
            $item = ! empty($raw['item_id']) ? Item::find($raw['item_id']) : null;
            $qty = Money::normalize($raw['quantity'] ?? '1', 4);
            $unitPrice = Money::normalize($raw['unit_price'], 4);
            $lineNet = Money::round(Money::mul($qty, $unitPrice, 4), 2);

            $taxRate = ! empty($raw['tax_rate_id'])
                ? TaxRate::findOrFail($raw['tax_rate_id'])
                : ($item?->defaultPurchaseTaxRate ?? $defaultVat13);

            $rate = $taxRate->tax_type === TaxRate::TYPE_VAT_STANDARD || $isReverseCharge
                ? ($isReverseCharge && $taxRate->tax_type !== TaxRate::TYPE_VAT_STANDARD ? (string) $defaultVat13->rate : (string) $taxRate->rate)
                : '0.0000';
            $taxType = $isReverseCharge ? TaxRate::TYPE_VAT_STANDARD : $taxRate->tax_type;

            $taxAmount = Money::percent($lineNet, $rate, 2);

            $claimability = $raw['vat_claimability'] ?? $item?->default_vat_claimability ?? 'full';
            $ratio = match ($claimability) {
                'none' => '0.0000',
                'partial' => Money::normalize($raw['claimable_ratio'] ?? $item?->default_claimable_ratio ?? '0.4000', 4),
                default => '1.0000',
            };

            $claimableVat = Money::round(Money::mul($taxAmount, $ratio, 4), 2);
            $nonClaimableVat = Money::sub($taxAmount, $claimableVat, 2);
            $lineTotal = Money::add($lineNet, $taxAmount, 2);

            $baseLineNet = Money::toBaseNpr($lineNet, $fxRate, 2);
            $baseTax = Money::toBaseNpr($taxAmount, $fxRate, 2);
            $baseClaimableLine = Money::round(Money::mul($baseTax, $ratio, 4), 2);
            $baseNonClaimableLine = Money::sub($baseTax, $baseClaimableLine, 2);
            $baseLineTotal = Money::add($baseLineNet, $baseTax, 2);

            $expenseAccountId = $raw['expense_account_id'] ?? $item?->expense_account_id ?? $defaultExpenseId;
            if (! $expenseAccountId) {
                throw new LogicException('Expense or asset account could not be resolved.');
            }

            if ($taxType === TaxRate::TYPE_VAT_STANDARD) {
                $taxable = Money::add($taxable, $lineNet, 2);
                $baseTaxable = Money::add($baseTaxable, $baseLineNet, 2);
            } else {
                $exempt = Money::add($exempt, $lineNet, 2);
                $baseExempt = Money::add($baseExempt, $baseLineNet, 2);
            }

            $vatTotal = Money::add($vatTotal, $taxAmount, 2);
            $claimableTotal = Money::add($claimableTotal, $claimableVat, 2);
            $nonClaimableTotal = Money::add($nonClaimableTotal, $nonClaimableVat, 2);
            $baseVatTotal = Money::add($baseVatTotal, $baseTax, 2);
            $baseClaimable = Money::add($baseClaimable, $baseClaimableLine, 2);
            $baseNonClaimable = Money::add($baseNonClaimable, $baseNonClaimableLine, 2);

            $lines[] = [
                'item_id' => $item?->id,
                'description' => $raw['description'] ?? $item?->name ?? 'Operating Expense',
                'quantity' => $qty,
                'unit' => $raw['unit'] ?? $item?->unit ?? 'Unit',
                'unit_price' => $unitPrice,
                'tax_rate_id' => $taxRate->id,
                'tax_name_snapshot' => $taxRate->name,
                'tax_rate_snapshot' => Money::normalize($rate, 4),
                'tax_type_snapshot' => $taxType,
                'vat_claimability' => $claimability,
                'claimable_ratio_snapshot' => $ratio,
                'line_subtotal' => Money::normalize($lineNet, 4),
                'tax_amount' => Money::normalize($taxAmount, 4),
                'claimable_vat_amount' => Money::normalize($claimableVat, 4),
                'non_claimable_vat_amount' => Money::normalize($nonClaimableVat, 4),
                'line_total' => Money::normalize($lineTotal, 4),
                'base_line_subtotal' => Money::normalize($baseLineNet, 4),
                'base_tax_amount' => Money::normalize($baseTax, 4),
                'base_claimable_vat_amount' => Money::normalize($baseClaimableLine, 4),
                'base_non_claimable_vat_amount' => Money::normalize($baseNonClaimableLine, 4),
                'base_line_total' => Money::normalize($baseLineTotal, 4),
                'expense_account_id' => $expenseAccountId,
            ];
        }

        $grandTotal = Money::sum([$taxable, $exempt, $vatTotal], 2);
        $baseGrandTotal = Money::sum([$baseTaxable, $baseExempt, $baseVatTotal], 2);

        return [
            'taxable_amount' => Money::normalize($taxable, 4),
            'exempt_amount' => Money::normalize($exempt, 4),
            'input_vat_total' => Money::normalize($vatTotal, 4),
            'claimable_vat_amount' => Money::normalize($claimableTotal, 4),
            'non_claimable_vat_amount' => Money::normalize($nonClaimableTotal, 4),
            'grand_total' => Money::normalize($grandTotal, 4),
            'base_taxable_amount' => Money::normalize($baseTaxable, 4),
            'base_exempt_amount' => Money::normalize($baseExempt, 4),
            'base_input_vat_total' => Money::normalize($baseVatTotal, 4),
            'base_claimable_vat_amount' => Money::normalize($baseClaimable, 4),
            'base_non_claimable_vat_amount' => Money::normalize($baseNonClaimable, 4),
            'base_grand_total' => Money::normalize($baseGrandTotal, 4),
            'lines' => $lines,
        ];
    }

    private function assertVatPeriodUnlocked(string $vatPeriod): void
    {
        $period = FiscalPeriod::where('period_code', $vatPeriod)->first();
        if ($period && $period->is_vat_locked) {
            throw new LogicException("VAT period {$vatPeriod} is locked.");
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
