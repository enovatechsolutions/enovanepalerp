<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\Client;
use App\Models\CompanySetting;
use App\Models\ExchangeRate;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\TdsCategory;
use App\Models\TdsEntry;
use App\Models\Vendor;
use App\Support\BikramSambatCalendar;
use App\Support\Money;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class PaymentService
{
    public function __construct(
        private readonly JournalPostingService $journalService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function recordClientReceipt(array $data): Payment
    {
        return DB::transaction(function () use ($data) {
            $client = Client::findOrFail($data['client_id']);
            $bank = BankAccount::findOrFail($data['bank_account_id']);
            $date = $data['payment_date'];
            $bs = BikramSambatCalendar::adToBs($date);
            $currency = strtoupper($data['currency_code'] ?? $bank->currency_code);
            $fxRate = $currency === 'NPR'
                ? '1.00000000'
                : (string) ($data['exchange_rate'] ?? ExchangeRate::resolveRate($currency, $date));

            $settings = CompanySetting::current() ?? throw new LogicException('Company settings missing.');
            $arAccountId = $client->ar_account_id ?? $settings->ar_account_id;
            $tdsReceivableAccountId = $settings->tds_receivable_account_id;
            $fxAccountId = $settings->fx_gain_loss_account_id;

            $totalCash = '0.00';
            $totalTds = '0.00';
            $totalArClearedNpr = '0.00';
            $allocRecords = [];
            $tdsPendingRecords = [];

            foreach ($data['allocations'] as $alloc) {
                $invoice = SalesInvoice::lockForUpdate()->findOrFail($alloc['sales_invoice_id']);
                if ($invoice->status !== SalesInvoice::STATUS_POSTED || $invoice->client_id !== $client->id) {
                    throw new LogicException("Invoice {$invoice->invoice_number} is invalid or not posted for this client.");
                }

                $cashAlloc = Money::round($alloc['cash_amount'], 2);
                $tdsAlloc = Money::round($alloc['tds_amount'] ?? '0', 2);
                $settled = Money::add($cashAlloc, $tdsAlloc, 2);

                if (Money::lte($settled, '0')) {
                    throw new InvalidArgumentException('Allocated receipt amount must be positive.');
                }

                $alreadySettled = Money::add($invoice->paid_amount, $invoice->tds_withheld_amount, 2);
                $effectiveTotal = Money::sub($invoice->grand_total, $invoice->credited_amount, 2);
                $outstanding = Money::sub($effectiveTotal, $alreadySettled, 2);

                if (Money::gt($settled, $outstanding)) {
                    throw new InvalidArgumentException("Allocated amount ({$settled}) exceeds outstanding invoice balance ({$outstanding}) on {$invoice->invoice_number}.");
                }

                $docRate = (string) $invoice->exchange_rate;
                $arClearedAtDocRateNpr = Money::toBaseNpr($settled, $docRate, 2);
                $settledAtPaymentRateNpr = Money::toBaseNpr($settled, $fxRate, 2);
                $lineFxDiff = Money::sub($settledAtPaymentRateNpr, $arClearedAtDocRateNpr, 2);

                $totalCash = Money::add($totalCash, $cashAlloc, 2);
                $totalTds = Money::add($totalTds, $tdsAlloc, 2);
                $totalArClearedNpr = Money::add($totalArClearedNpr, $arClearedAtDocRateNpr, 2);

                $allocRecords[] = [
                    'invoice' => $invoice,
                    'cash_allocated_amount' => Money::normalize($cashAlloc, 4),
                    'tds_allocated_amount' => Money::normalize($tdsAlloc, 4),
                    'total_settled_amount' => Money::normalize($settled, 4),
                    'base_settled_at_doc_rate_npr' => Money::normalize($arClearedAtDocRateNpr, 4),
                    'fx_gain_loss_npr' => Money::normalize($lineFxDiff, 4),
                ];

                if (Money::gt($tdsAlloc, '0')) {
                    $tdsPendingRecords[] = [
                        'invoice' => $invoice,
                        'tds_category_id' => $alloc['tds_category_id'] ?? null,
                        'tds_amount_npr' => Money::toBaseNpr($tdsAlloc, $fxRate, 2),
                        'taxable_base_npr' => $invoice->base_taxable_amount,
                    ];
                }
            }

            $baseCashNpr = Money::toBaseNpr($totalCash, $fxRate, 2);
            $baseTdsNpr = Money::toBaseNpr($totalTds, $fxRate, 2);
            $totalDebitsNpr = Money::add($baseCashNpr, $baseTdsNpr, 2);
            $fxGainLossNpr = Money::sub($totalDebitsNpr, $totalArClearedNpr, 2); // positive = FX gain (credit), negative = FX loss (debit)

            $jeLines = [];
            if (Money::gt($baseCashNpr, '0')) {
                $jeLines[] = [
                    'account_id' => $bank->coa_account_id,
                    'client_id' => $client->id,
                    'description' => "Receipt from {$client->name}",
                    'debit_npr' => $baseCashNpr,
                    'credit_npr' => '0',
                    'currency_code' => $currency,
                    'fx_debit' => $totalCash,
                    'fx_credit' => '0',
                    'exchange_rate' => $fxRate,
                ];
            }
            if (Money::gt($baseTdsNpr, '0')) {
                $jeLines[] = [
                    'account_id' => $tdsReceivableAccountId,
                    'client_id' => $client->id,
                    'description' => "Client TDS withheld by {$client->name}",
                    'debit_npr' => $baseTdsNpr,
                    'credit_npr' => '0',
                    'currency_code' => $currency,
                    'fx_debit' => $totalTds,
                    'fx_credit' => '0',
                    'exchange_rate' => $fxRate,
                ];
            }

            $jeLines[] = [
                'account_id' => $arAccountId,
                'client_id' => $client->id,
                'description' => "AR settlement — {$client->name}",
                'debit_npr' => '0',
                'credit_npr' => $totalArClearedNpr,
                'currency_code' => $currency,
                'fx_debit' => '0',
                'fx_credit' => Money::add($totalCash, $totalTds, 2),
                'exchange_rate' => $fxRate,
            ];

            if (! Money::isZero($fxGainLossNpr)) {
                if (Money::gt($fxGainLossNpr, '0')) {
                    $jeLines[] = [
                        'account_id' => $fxAccountId,
                        'client_id' => $client->id,
                        'description' => 'Realized FX Gain on receipt',
                        'debit_npr' => '0',
                        'credit_npr' => $fxGainLossNpr,
                    ];
                } else {
                    $jeLines[] = [
                        'account_id' => $fxAccountId,
                        'client_id' => $client->id,
                        'description' => 'Realized FX Loss on receipt',
                        'debit_npr' => ltrim($fxGainLossNpr, '-'),
                        'credit_npr' => '0',
                    ];
                }
            }

            $payment = Payment::create([
                'payment_number' => $this->nextPaymentNumber('RCPT', $bs['year']),
                'direction' => Payment::DIRECTION_RECEIPT,
                'client_id' => $client->id,
                'bank_account_id' => $bank->id,
                'payment_date' => $date,
                'bs_date' => $bs['formatted'],
                'vat_period' => $bs['vat_period'],
                'payment_method' => $data['payment_method'] ?? 'bank_transfer',
                'reference_no' => $data['reference_no'] ?? null,
                'currency_code' => $currency,
                'exchange_rate' => $fxRate,
                'gross_settled_amount' => Money::normalize(Money::add($totalCash, $totalTds, 2), 4),
                'tds_amount' => Money::normalize($totalTds, 4),
                'net_cash_amount' => Money::normalize($totalCash, 4),
                'base_net_cash_npr' => Money::normalize($baseCashNpr, 4),
                'base_tds_npr' => Money::normalize($baseTdsNpr, 4),
                'fx_gain_loss_npr' => Money::normalize($fxGainLossNpr, 4),
                'status' => 'posted',
                'created_by' => Auth::id(),
                'notes' => $data['notes'] ?? null,
            ]);

            $je = $this->journalService->createAndPost(
                entryDate: $date,
                description: "Client Receipt {$payment->payment_number} ({$client->name})",
                lines: $jeLines,
                sourceType: Payment::class,
                sourceId: $payment->id,
            );

            $payment->update(['journal_entry_id' => $je->id]);

            foreach ($allocRecords as $rec) {
                /** @var SalesInvoice $inv */
                $inv = $rec['invoice'];
                PaymentAllocation::create([
                    'payment_id' => $payment->id,
                    'allocatable_type' => SalesInvoice::class,
                    'allocatable_id' => $inv->id,
                    'cash_allocated_amount' => $rec['cash_allocated_amount'],
                    'tds_allocated_amount' => $rec['tds_allocated_amount'],
                    'total_settled_amount' => $rec['total_settled_amount'],
                    'base_settled_at_doc_rate_npr' => $rec['base_settled_at_doc_rate_npr'],
                    'fx_gain_loss_npr' => $rec['fx_gain_loss_npr'],
                ]);

                $newPaid = Money::add($inv->paid_amount, $rec['cash_allocated_amount'], 2);
                $newTds = Money::add($inv->tds_withheld_amount, $rec['tds_allocated_amount'], 2);
                $effectiveTotal = Money::sub($inv->grand_total, $inv->credited_amount, 2);
                $totalSettled = Money::add($newPaid, $newTds, 2);

                $inv->update([
                    'paid_amount' => Money::normalize($newPaid, 4),
                    'tds_withheld_amount' => Money::normalize($newTds, 4),
                    'payment_status' => Money::gte($totalSettled, $effectiveTotal)
                        ? SalesInvoice::PAYMENT_PAID
                        : SalesInvoice::PAYMENT_PARTIAL,
                ]);
            }

            foreach ($tdsPendingRecords as $tdsRec) {
                $cat = ! empty($tdsRec['tds_category_id']) ? TdsCategory::find($tdsRec['tds_category_id']) : null;
                TdsEntry::create([
                    'direction' => 'receivable',
                    'party_type' => Client::class,
                    'party_id' => $client->id,
                    'source_type' => Payment::class,
                    'source_id' => $payment->id,
                    'tds_category_id' => $cat?->id,
                    'tds_rate_snapshot' => $cat ? $cat->rate : '1.5000',
                    'taxable_base_npr' => $tdsRec['taxable_base_npr'],
                    'tds_amount_npr' => Money::normalize($tdsRec['tds_amount_npr'], 4),
                    'transaction_date' => $date,
                    'bs_date' => $bs['formatted'],
                    'bs_period' => $bs['vat_period'],
                    'status' => 'pending',
                ]);
            }

            $this->auditLogger->log('payment.receipt_posted', $payment, null, ['payment_number' => $payment->payment_number]);

            return $payment->load(['client', 'bankAccount', 'allocations', 'journalEntry']);
        });
    }

    public function recordVendorPayment(array $data): Payment
    {
        return DB::transaction(function () use ($data) {
            $vendor = Vendor::findOrFail($data['vendor_id']);
            $bank = BankAccount::findOrFail($data['bank_account_id']);
            $date = $data['payment_date'];
            $bs = BikramSambatCalendar::adToBs($date);
            $currency = strtoupper($data['currency_code'] ?? $bank->currency_code);
            $fxRate = $currency === 'NPR'
                ? '1.00000000'
                : (string) ($data['exchange_rate'] ?? ExchangeRate::resolveRate($currency, $date));

            $settings = CompanySetting::current() ?? throw new LogicException('Company settings missing.');
            $apAccountId = $vendor->ap_account_id ?? $settings->ap_account_id;
            $fxAccountId = $settings->fx_gain_loss_account_id;

            $totalCash = '0.00';
            $totalApClearedNpr = '0.00';
            $allocRecords = [];

            foreach ($data['allocations'] as $alloc) {
                $bill = PurchaseInvoice::lockForUpdate()->findOrFail($alloc['purchase_invoice_id']);
                if ($bill->status !== PurchaseInvoice::STATUS_POSTED || $bill->vendor_id !== $vendor->id) {
                    throw new LogicException("Bill {$bill->bill_number} is invalid or not posted for this vendor.");
                }

                $cashAlloc = Money::round($alloc['cash_amount'], 2);
                if (Money::lte($cashAlloc, '0')) {
                    throw new InvalidArgumentException('Allocated payment amount must be positive.');
                }

                $effectivePayable = Money::sub($bill->net_payable_amount, $bill->debited_amount, 2);
                $outstanding = Money::sub($effectivePayable, $bill->paid_amount, 2);
                if (Money::gt($cashAlloc, $outstanding)) {
                    throw new InvalidArgumentException("Allocated amount ({$cashAlloc}) exceeds outstanding bill balance ({$outstanding}) on {$bill->bill_number}.");
                }

                $docRate = (string) $bill->exchange_rate;
                $apClearedAtDocRateNpr = Money::toBaseNpr($cashAlloc, $docRate, 2);
                $paidAtPaymentRateNpr = Money::toBaseNpr($cashAlloc, $fxRate, 2);
                $lineFxDiff = Money::sub($apClearedAtDocRateNpr, $paidAtPaymentRateNpr, 2);

                $totalCash = Money::add($totalCash, $cashAlloc, 2);
                $totalApClearedNpr = Money::add($totalApClearedNpr, $apClearedAtDocRateNpr, 2);

                $allocRecords[] = [
                    'bill' => $bill,
                    'cash_allocated_amount' => Money::normalize($cashAlloc, 4),
                    'total_settled_amount' => Money::normalize($cashAlloc, 4),
                    'base_settled_at_doc_rate_npr' => Money::normalize($apClearedAtDocRateNpr, 4),
                    'fx_gain_loss_npr' => Money::normalize($lineFxDiff, 4),
                ];
            }

            $baseCashNpr = Money::toBaseNpr($totalCash, $fxRate, 2);
            $fxGainLossNpr = Money::sub($totalApClearedNpr, $baseCashNpr, 2); // positive = FX gain (paid less NPR than booked)

            $jeLines = [
                [
                    'account_id' => $apAccountId,
                    'vendor_id' => $vendor->id,
                    'description' => "AP settlement — {$vendor->name}",
                    'debit_npr' => $totalApClearedNpr,
                    'credit_npr' => '0',
                    'currency_code' => $currency,
                    'fx_debit' => $totalCash,
                    'fx_credit' => '0',
                    'exchange_rate' => $fxRate,
                ],
                [
                    'account_id' => $bank->coa_account_id,
                    'vendor_id' => $vendor->id,
                    'description' => "Payment to {$vendor->name}",
                    'debit_npr' => '0',
                    'credit_npr' => $baseCashNpr,
                    'currency_code' => $currency,
                    'fx_debit' => '0',
                    'fx_credit' => $totalCash,
                    'exchange_rate' => $fxRate,
                ],
            ];

            if (! Money::isZero($fxGainLossNpr)) {
                if (Money::gt($fxGainLossNpr, '0')) {
                    $jeLines[] = [
                        'account_id' => $fxAccountId,
                        'vendor_id' => $vendor->id,
                        'description' => 'Realized FX Gain on vendor payment',
                        'debit_npr' => '0',
                        'credit_npr' => $fxGainLossNpr,
                    ];
                } else {
                    $jeLines[] = [
                        'account_id' => $fxAccountId,
                        'vendor_id' => $vendor->id,
                        'description' => 'Realized FX Loss on vendor payment',
                        'debit_npr' => ltrim($fxGainLossNpr, '-'),
                        'credit_npr' => '0',
                    ];
                }
            }

            $payment = Payment::create([
                'payment_number' => $this->nextPaymentNumber(CompanySetting::current()?->payment_prefix ?? 'PAY', $bs['year']),
                'direction' => Payment::DIRECTION_DISBURSEMENT,
                'vendor_id' => $vendor->id,
                'bank_account_id' => $bank->id,
                'payment_date' => $date,
                'bs_date' => $bs['formatted'],
                'vat_period' => $bs['vat_period'],
                'payment_method' => $data['payment_method'] ?? 'bank_transfer',
                'reference_no' => $data['reference_no'] ?? null,
                'currency_code' => $currency,
                'exchange_rate' => $fxRate,
                'gross_settled_amount' => Money::normalize($totalCash, 4),
                'tds_amount' => '0.0000',
                'net_cash_amount' => Money::normalize($totalCash, 4),
                'base_net_cash_npr' => Money::normalize($baseCashNpr, 4),
                'base_tds_npr' => '0.0000',
                'fx_gain_loss_npr' => Money::normalize($fxGainLossNpr, 4),
                'status' => 'posted',
                'created_by' => Auth::id(),
                'notes' => $data['notes'] ?? null,
            ]);

            $je = $this->journalService->createAndPost(
                entryDate: $date,
                description: "Vendor Payment {$payment->payment_number} ({$vendor->name})",
                lines: $jeLines,
                sourceType: Payment::class,
                sourceId: $payment->id,
            );

            $payment->update(['journal_entry_id' => $je->id]);

            foreach ($allocRecords as $rec) {
                /** @var PurchaseInvoice $bill */
                $bill = $rec['bill'];
                PaymentAllocation::create([
                    'payment_id' => $payment->id,
                    'allocatable_type' => PurchaseInvoice::class,
                    'allocatable_id' => $bill->id,
                    'cash_allocated_amount' => $rec['cash_allocated_amount'],
                    'tds_allocated_amount' => '0.0000',
                    'total_settled_amount' => $rec['total_settled_amount'],
                    'base_settled_at_doc_rate_npr' => $rec['base_settled_at_doc_rate_npr'],
                    'fx_gain_loss_npr' => $rec['fx_gain_loss_npr'],
                ]);

                $newPaid = Money::add($bill->paid_amount, $rec['cash_allocated_amount'], 2);
                $effectivePayable = Money::sub($bill->net_payable_amount, $bill->debited_amount, 2);

                $bill->update([
                    'paid_amount' => Money::normalize($newPaid, 4),
                    'payment_status' => Money::gte($newPaid, $effectivePayable)
                        ? PurchaseInvoice::PAYMENT_PAID
                        : PurchaseInvoice::PAYMENT_PARTIAL,
                ]);
            }

            $this->auditLogger->log('payment.disbursement_posted', $payment, null, ['payment_number' => $payment->payment_number]);

            return $payment->load(['vendor', 'bankAccount', 'allocations', 'journalEntry']);
        });
    }

    public function settleTdsPayable(TdsEntry $tdsEntry, int $bankAccountId, string $settlementDate, string $voucherNo): TdsEntry
    {
        return DB::transaction(function () use ($tdsEntry, $bankAccountId, $settlementDate, $voucherNo) {
            $locked = TdsEntry::lockForUpdate()->findOrFail($tdsEntry->id);
            if ($locked->direction !== 'payable' || $locked->status !== 'pending') {
                throw new LogicException('Only pending payable TDS entries can be deposited to IRD.');
            }

            $bank = BankAccount::findOrFail($bankAccountId);
            $settings = CompanySetting::current() ?? throw new LogicException('Company settings missing.');

            $je = $this->journalService->createAndPost(
                entryDate: $settlementDate,
                description: "IRD e-TDS Deposit Voucher {$voucherNo} (Period {$locked->bs_period})",
                lines: [
                    [
                        'account_id' => $settings->tds_payable_account_id,
                        'description' => "TDS Payable settlement — Voucher {$voucherNo}",
                        'debit_npr' => $locked->tds_amount_npr,
                        'credit_npr' => '0',
                    ],
                    [
                        'account_id' => $bank->coa_account_id,
                        'description' => "Paid to IRD via {$bank->account_name}",
                        'debit_npr' => '0',
                        'credit_npr' => $locked->tds_amount_npr,
                    ],
                ],
                sourceType: TdsEntry::class,
                sourceId: $locked->id,
            );

            $locked->update([
                'status' => 'settled',
                'certificate_or_voucher_no' => $voucherNo,
                'settled_at' => now(),
                'settlement_journal_entry_id' => $je->id,
            ]);

            $this->auditLogger->log('tds.payable_settled', $locked, null, ['voucher_no' => $voucherNo]);

            return $locked->fresh();
        });
    }

    public function verifyTdsReceivable(TdsEntry $tdsEntry, string $certificateNo): TdsEntry
    {
        if ($tdsEntry->direction !== 'receivable' || $tdsEntry->status !== 'pending') {
            throw new LogicException('Only pending receivable TDS entries can be verified.');
        }

        $tdsEntry->update([
            'status' => 'verified',
            'certificate_or_voucher_no' => $certificateNo,
            'settled_at' => now(),
        ]);

        $this->auditLogger->log('tds.receivable_verified', $tdsEntry, null, ['certificate_no' => $certificateNo]);

        return $tdsEntry->fresh();
    }

    public function transferBetweenBanks(int $fromBankId, int $toBankId, string $date, string $amountNpr, string $description): JournalEntry
    {
        if ($fromBankId === $toBankId) {
            throw new InvalidArgumentException('Source and destination bank/cash accounts must differ.');
        }

        $from = BankAccount::findOrFail($fromBankId);
        $to = BankAccount::findOrFail($toBankId);
        $rounded = Money::round($amountNpr, 2);

        return $this->journalService->createAndPost(
            entryDate: $date,
            description: "Bank/Cash Transfer: {$description}",
            lines: [
                [
                    'account_id' => $to->coa_account_id,
                    'description' => "Transfer in from {$from->account_name}",
                    'debit_npr' => $rounded,
                    'credit_npr' => '0',
                ],
                [
                    'account_id' => $from->coa_account_id,
                    'description' => "Transfer out to {$to->account_name}",
                    'debit_npr' => '0',
                    'credit_npr' => $rounded,
                ],
            ],
        );
    }

    private function nextPaymentNumber(string $prefix, int $bsYear): string
    {
        $pattern = "{$prefix}-{$bsYear}-";
        $latest = Payment::where('payment_number', 'like', $pattern.'%')->orderByDesc('id')->value('payment_number');
        $seq = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        return sprintf('%s%05d', $pattern, $seq);
    }
}
