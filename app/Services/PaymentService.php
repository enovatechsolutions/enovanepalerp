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
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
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

    /**
     * @param  array<string, mixed>  $data
     */
    public function recordClientReceipt(array $data): Payment
    {
        return DB::transaction(function () use ($data): Payment {
            $client = Client::findOrFail($data['client_id']);
            $bank = BankAccount::findOrFail($data['bank_account_id']);
            $cheque = $this->resolveChequeMeta($data);
            $effectiveDate = $cheque['effective_date'];
            $bs = BikramSambatCalendar::adToBs($effectiveDate);
            $currency = strtoupper($data['currency_code'] ?? $bank->currency_code);
            $fxRate = $currency === 'NPR'
                ? '1.00000000'
                : (string) ($data['exchange_rate'] ?? ExchangeRate::resolveRate($currency, $effectiveDate));

            $validated = $this->validateReceiptAllocations($client, $data['allocations'], $currency, $fxRate);
            $totalCash = $validated['total_cash'];
            $totalTds = $validated['total_tds'];
            $baseCashNpr = Money::toBaseNpr($totalCash, $fxRate, 2);
            $baseTdsNpr = Money::toBaseNpr($totalTds, $fxRate, 2);
            $fxGainLossNpr = Money::sub(Money::add($baseCashNpr, $baseTdsNpr, 2), $validated['total_ar_cleared_npr'], 2);

            $isPendingCheque = $cheque['is_pending'];

            $payment = Payment::create(array_merge([
                'payment_number' => $this->nextPaymentNumber('RCPT', $bs['year']),
                'direction' => Payment::DIRECTION_RECEIPT,
                'client_id' => $client->id,
                'bank_account_id' => $bank->id,
                'payment_date' => $effectiveDate,
                'bs_date' => $bs['formatted'],
                'vat_period' => $bs['vat_period'],
                'payment_method' => $cheque['payment_method'],
                'reference_no' => $cheque['reference_no'],
                'currency_code' => $currency,
                'exchange_rate' => $fxRate,
                'gross_settled_amount' => Money::normalize(Money::add($totalCash, $totalTds, 2), 4),
                'tds_amount' => Money::normalize($totalTds, 4),
                'net_cash_amount' => Money::normalize($totalCash, 4),
                'base_net_cash_npr' => Money::normalize($baseCashNpr, 4),
                'base_tds_npr' => Money::normalize($baseTdsNpr, 4),
                'fx_gain_loss_npr' => Money::normalize($fxGainLossNpr, 4),
                'status' => $isPendingCheque ? Payment::STATUS_PENDING_CLEARANCE : Payment::STATUS_POSTED,
                'created_by' => Auth::id(),
                'notes' => $data['notes'] ?? null,
            ], $cheque['fields']));

            foreach ($validated['records'] as $rec) {
                PaymentAllocation::create([
                    'payment_id' => $payment->id,
                    'allocatable_type' => SalesInvoice::class,
                    'allocatable_id' => $rec['invoice']->id,
                    'cash_allocated_amount' => $rec['cash_allocated_amount'],
                    'tds_allocated_amount' => $rec['tds_allocated_amount'],
                    'tds_category_id' => $rec['tds_category_id'],
                    'total_settled_amount' => $rec['total_settled_amount'],
                    'base_settled_at_doc_rate_npr' => $rec['base_settled_at_doc_rate_npr'],
                    'fx_gain_loss_npr' => $rec['fx_gain_loss_npr'],
                ]);
            }

            if ($isPendingCheque) {
                $this->auditLogger->log('payment.cheque_received_pending', $payment, null, [
                    'payment_number' => $payment->payment_number,
                    'cheque_number' => $payment->cheque_number,
                    'cheque_date' => $payment->cheque_date?->format('Y-m-d'),
                    'cheque_received_date' => $payment->cheque_received_date?->format('Y-m-d'),
                ]);
            } else {
                $this->postReceiptSettlement($payment, $client, $bank, $effectiveDate, $bs);
                $this->auditLogger->log('payment.receipt_posted', $payment, null, [
                    'payment_number' => $payment->payment_number,
                    'cheque_number' => $payment->cheque_number,
                ]);
            }

            return $payment->fresh(['client', 'bankAccount', 'allocations.allocatable', 'journalEntry']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function recordVendorPayment(array $data): Payment
    {
        return DB::transaction(function () use ($data): Payment {
            $vendor = Vendor::findOrFail($data['vendor_id']);
            $bank = BankAccount::findOrFail($data['bank_account_id']);
            $cheque = $this->resolveChequeMeta($data);
            $effectiveDate = $cheque['effective_date'];
            $bs = BikramSambatCalendar::adToBs($effectiveDate);
            $currency = strtoupper($data['currency_code'] ?? $bank->currency_code);
            $fxRate = $currency === 'NPR'
                ? '1.00000000'
                : (string) ($data['exchange_rate'] ?? ExchangeRate::resolveRate($currency, $effectiveDate));

            $validated = $this->validateDisbursementAllocations($vendor, $data['allocations'], $currency, $fxRate);
            $totalCash = $validated['total_cash'];
            $baseCashNpr = Money::toBaseNpr($totalCash, $fxRate, 2);
            $fxGainLossNpr = Money::sub($validated['total_ap_cleared_npr'], $baseCashNpr, 2);

            $isPendingCheque = $cheque['is_pending'];

            $payment = Payment::create(array_merge([
                'payment_number' => $this->nextPaymentNumber(CompanySetting::current()?->payment_prefix ?? 'PAY', $bs['year']),
                'direction' => Payment::DIRECTION_DISBURSEMENT,
                'vendor_id' => $vendor->id,
                'bank_account_id' => $bank->id,
                'payment_date' => $effectiveDate,
                'bs_date' => $bs['formatted'],
                'vat_period' => $bs['vat_period'],
                'payment_method' => $cheque['payment_method'],
                'reference_no' => $cheque['reference_no'],
                'currency_code' => $currency,
                'exchange_rate' => $fxRate,
                'gross_settled_amount' => Money::normalize($totalCash, 4),
                'tds_amount' => '0.0000',
                'net_cash_amount' => Money::normalize($totalCash, 4),
                'base_net_cash_npr' => Money::normalize($baseCashNpr, 4),
                'base_tds_npr' => '0.0000',
                'fx_gain_loss_npr' => Money::normalize($fxGainLossNpr, 4),
                'status' => $isPendingCheque ? Payment::STATUS_PENDING_CLEARANCE : Payment::STATUS_POSTED,
                'created_by' => Auth::id(),
                'notes' => $data['notes'] ?? null,
            ], $cheque['fields']));

            foreach ($validated['records'] as $rec) {
                PaymentAllocation::create([
                    'payment_id' => $payment->id,
                    'allocatable_type' => PurchaseInvoice::class,
                    'allocatable_id' => $rec['bill']->id,
                    'cash_allocated_amount' => $rec['cash_allocated_amount'],
                    'tds_allocated_amount' => '0.0000',
                    'total_settled_amount' => $rec['total_settled_amount'],
                    'base_settled_at_doc_rate_npr' => $rec['base_settled_at_doc_rate_npr'],
                    'fx_gain_loss_npr' => $rec['fx_gain_loss_npr'],
                ]);
            }

            if ($isPendingCheque) {
                $this->auditLogger->log('payment.cheque_issued_pending', $payment, null, [
                    'payment_number' => $payment->payment_number,
                    'cheque_number' => $payment->cheque_number,
                    'cheque_date' => $payment->cheque_date?->format('Y-m-d'),
                    'cheque_received_date' => $payment->cheque_received_date?->format('Y-m-d'),
                ]);
            } else {
                $this->postDisbursementSettlement($payment, $vendor, $bank, $effectiveDate, $bs);
                $this->auditLogger->log('payment.disbursement_posted', $payment, null, [
                    'payment_number' => $payment->payment_number,
                    'cheque_number' => $payment->cheque_number,
                ]);
            }

            return $payment->fresh(['vendor', 'bankAccount', 'allocations.allocatable', 'journalEntry']);
        });
    }

    /**
     * Mark a pending cheque as cleared on the actual Amount Received / Cleared Date and post GL + invoice settlement.
     *
     * @param  array<string, mixed>  $data
     */
    public function clearCheque(Payment $payment, array $data): Payment
    {
        return DB::transaction(function () use ($payment, $data): Payment {
            $locked = Payment::with(['allocations', 'client', 'vendor', 'bankAccount'])
                ->lockForUpdate()
                ->findOrFail($payment->id);

            if ($locked->payment_method !== 'cheque') {
                throw new LogicException("Payment {$locked->payment_number} is not a cheque transaction.");
            }

            if ($locked->cheque_status !== Payment::CHEQUE_PENDING || $locked->status !== Payment::STATUS_PENDING_CLEARANCE) {
                throw new LogicException("Cheque {$locked->cheque_number} is already {$locked->cheque_status}.");
            }

            $clearedDate = (string) $data['cleared_date'];
            $clearedBs = BikramSambatCalendar::adToBs($clearedDate);
            $bank = ! empty($data['bank_account_id'])
                ? BankAccount::findOrFail($data['bank_account_id'])
                : $locked->bankAccount;

            $currency = strtoupper($locked->currency_code ?: $bank->currency_code);
            $fxRate = $currency === 'NPR'
                ? '1.00000000'
                : (string) ($data['exchange_rate'] ?? ExchangeRate::resolveRate($currency, $clearedDate));

            if ($locked->direction === Payment::DIRECTION_RECEIPT) {
                $client = Client::findOrFail($locked->client_id);
                $allocInput = $locked->allocations->map(fn (PaymentAllocation $a): array => [
                    'sales_invoice_id' => $a->allocatable_id,
                    'cash_amount' => $a->cash_allocated_amount,
                    'tds_amount' => $a->tds_allocated_amount,
                    'tds_category_id' => $a->tds_category_id,
                ])->all();

                $revalidated = $this->validateReceiptAllocations($client, $allocInput, $currency, $fxRate);
                $baseCashNpr = Money::toBaseNpr($revalidated['total_cash'], $fxRate, 2);
                $baseTdsNpr = Money::toBaseNpr($revalidated['total_tds'], $fxRate, 2);
                $fxGainLossNpr = Money::sub(Money::add($baseCashNpr, $baseTdsNpr, 2), $revalidated['total_ar_cleared_npr'], 2);

                $this->syncClearedAllocations($locked->allocations, $revalidated['records']);

                $locked->update([
                    'bank_account_id' => $bank->id,
                    'payment_date' => $clearedDate,
                    'bs_date' => $clearedBs['formatted'],
                    'vat_period' => $clearedBs['vat_period'],
                    'cheque_cleared_date' => $clearedDate,
                    'cheque_cleared_bs_date' => $clearedBs['formatted'],
                    'cheque_status' => Payment::CHEQUE_CLEARED,
                    'status' => Payment::STATUS_POSTED,
                    'exchange_rate' => $fxRate,
                    'base_net_cash_npr' => Money::normalize($baseCashNpr, 4),
                    'base_tds_npr' => Money::normalize($baseTdsNpr, 4),
                    'fx_gain_loss_npr' => Money::normalize($fxGainLossNpr, 4),
                    'notes' => $data['notes'] ?? $locked->notes,
                ]);

                $this->postReceiptSettlement($locked->fresh(['allocations']), $client, $bank, $clearedDate, $clearedBs);
            } else {
                $vendor = Vendor::findOrFail($locked->vendor_id);
                $allocInput = $locked->allocations->map(fn (PaymentAllocation $a): array => [
                    'purchase_invoice_id' => $a->allocatable_id,
                    'cash_amount' => $a->cash_allocated_amount,
                ])->all();

                $revalidated = $this->validateDisbursementAllocations($vendor, $allocInput, $currency, $fxRate);
                $baseCashNpr = Money::toBaseNpr($revalidated['total_cash'], $fxRate, 2);
                $fxGainLossNpr = Money::sub($revalidated['total_ap_cleared_npr'], $baseCashNpr, 2);

                $this->syncClearedAllocations($locked->allocations, $revalidated['records']);

                $locked->update([
                    'bank_account_id' => $bank->id,
                    'payment_date' => $clearedDate,
                    'bs_date' => $clearedBs['formatted'],
                    'vat_period' => $clearedBs['vat_period'],
                    'cheque_cleared_date' => $clearedDate,
                    'cheque_cleared_bs_date' => $clearedBs['formatted'],
                    'cheque_status' => Payment::CHEQUE_CLEARED,
                    'status' => Payment::STATUS_POSTED,
                    'exchange_rate' => $fxRate,
                    'base_net_cash_npr' => Money::normalize($baseCashNpr, 4),
                    'fx_gain_loss_npr' => Money::normalize($fxGainLossNpr, 4),
                    'notes' => $data['notes'] ?? $locked->notes,
                ]);

                $this->postDisbursementSettlement($locked->fresh(['allocations']), $vendor, $bank, $clearedDate, $clearedBs);
            }

            $this->auditLogger->log('payment.cheque_cleared', $locked, null, [
                'payment_number' => $locked->payment_number,
                'cheque_number' => $locked->cheque_number,
                'cheque_cleared_date' => $clearedDate,
            ]);

            return $locked->fresh(['client', 'vendor', 'bankAccount', 'allocations.allocatable', 'journalEntry']);
        });
    }

    /**
     * Mark a pending or cleared cheque as bounced/dishonoured (reversing GL/AR/AP if already posted).
     */
    public function markChequeBounced(Payment $payment, string $reason, ?string $bounceDate = null): Payment
    {
        return DB::transaction(function () use ($payment, $reason, $bounceDate): Payment {
            $locked = Payment::with(['allocations', 'journalEntry'])
                ->lockForUpdate()
                ->findOrFail($payment->id);

            if ($locked->payment_method !== 'cheque') {
                throw new LogicException("Payment {$locked->payment_number} is not a cheque transaction.");
            }

            if ($locked->cheque_status === Payment::CHEQUE_BOUNCED || $locked->status === Payment::STATUS_REVERSED) {
                throw new LogicException("Cheque {$locked->cheque_number} is already {$locked->cheque_status}.");
            }

            if ($locked->status === Payment::STATUS_PENDING_CLEARANCE) {
                $locked->update([
                    'cheque_status' => Payment::CHEQUE_BOUNCED,
                    'status' => Payment::STATUS_BOUNCED,
                    'cheque_bounce_reason' => $reason,
                ]);
            } elseif ($locked->status === Payment::STATUS_POSTED) {
                $this->undoPosting($locked, $bounceDate ?? max(now()->toDateString(), $locked->payment_date->toDateString()), "Cheque Bounced ({$locked->cheque_number}): {$reason}", bankShowsBoth: true);

                $locked->update([
                    'cheque_status' => Payment::CHEQUE_BOUNCED,
                    'status' => Payment::STATUS_REVERSED,
                    'cheque_bounce_reason' => $reason,
                ]);
            } else {
                throw new LogicException("Cannot bounce cheque in status {$locked->status}.");
            }

            $this->auditLogger->log('payment.cheque_bounced', $locked, null, [
                'payment_number' => $locked->payment_number,
                'cheque_number' => $locked->cheque_number,
                'reason' => $reason,
            ]);

            return $locked->fresh(['client', 'vendor', 'bankAccount', 'allocations.allocatable', 'journalEntry']);
        });
    }

    public function reversePayment(Payment $payment, string $reversalDate, string $reason): Payment
    {
        return DB::transaction(function () use ($payment, $reversalDate, $reason): Payment {
            $locked = Payment::with(['allocations', 'journalEntry'])->lockForUpdate()->findOrFail($payment->id);

            if ($locked->payment_method === 'cheque') {
                throw new LogicException("Payment {$locked->payment_number} was made by cheque. Mark the cheque as bounced instead.");
            }
            if ($locked->status !== Payment::STATUS_POSTED) {
                throw new LogicException("Only posted payments can be reversed (current status: {$locked->status}).");
            }

            $this->undoPosting($locked, $reversalDate, $reason);

            $locked->update(['status' => Payment::STATUS_REVERSED]);
            $this->auditLogger->log('payment.reversed', $locked, null, [
                'payment_number' => $locked->payment_number,
                'reason' => $reason,
            ]);

            return $locked->fresh(['client', 'vendor', 'bankAccount', 'allocations.allocatable', 'journalEntry']);
        });
    }

    public function settleTdsPayable(TdsEntry $tdsEntry, int $bankAccountId, string $settlementDate, string $voucherNo): TdsEntry
    {
        return DB::transaction(function () use ($tdsEntry, $bankAccountId, $settlementDate, $voucherNo): TdsEntry {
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

    public function undoTdsVerification(TdsEntry $tdsEntry): TdsEntry
    {
        if ($tdsEntry->direction !== 'receivable' || $tdsEntry->status !== 'verified') {
            throw new LogicException('Only verified receivable TDS entries can be set back to pending.');
        }

        $certificateNo = $tdsEntry->certificate_or_voucher_no;
        $tdsEntry->update([
            'status' => 'pending',
            'certificate_or_voucher_no' => null,
            'settled_at' => null,
        ]);

        $this->auditLogger->log('tds.verification_undone', $tdsEntry, ['certificate_no' => $certificateNo]);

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

    /**
     * @param  array<string, mixed>  $data
     * @return array{payment_method: string, reference_no: ?string, is_pending: bool, effective_date: string, fields: array<string, mixed>}
     */
    private function resolveChequeMeta(array $data): array
    {
        $method = $data['payment_method'] ?? 'bank_transfer';

        if ($method !== 'cheque') {
            return [
                'payment_method' => $method,
                'reference_no' => $data['reference_no'] ?? null,
                'is_pending' => false,
                'effective_date' => (string) $data['payment_date'],
                'fields' => [],
            ];
        }

        $chequeNumber = trim((string) ($data['cheque_number'] ?? $data['reference_no'] ?? ''));
        if ($chequeNumber === '') {
            throw new InvalidArgumentException('Cheque number is required when payment method is cheque.');
        }

        $requestedStatus = $data['cheque_status'] ?? 'cleared';
        $isPending = $requestedStatus === Payment::CHEQUE_PENDING;

        $chequeDate = (string) ($data['cheque_date'] ?? $data['payment_date'] ?? $data['cheque_received_date'] ?? '');
        if ($chequeDate === '') {
            throw new InvalidArgumentException('Cheque date is required for cheque payments.');
        }

        $receivedDate = (string) ($data['cheque_received_date'] ?? $chequeDate);
        $chequeBs = BikramSambatCalendar::adToBs($chequeDate);
        $receivedBs = BikramSambatCalendar::adToBs($receivedDate);

        if ($isPending) {
            return [
                'payment_method' => 'cheque',
                'reference_no' => $data['reference_no'] ?? $chequeNumber,
                'is_pending' => true,
                'effective_date' => $chequeDate,
                'fields' => [
                    'cheque_number' => $chequeNumber,
                    'cheque_bank_name' => $data['cheque_bank_name'] ?? null,
                    'cheque_date' => $chequeDate,
                    'cheque_bs_date' => $chequeBs['formatted'],
                    'cheque_received_date' => $receivedDate,
                    'cheque_received_bs_date' => $receivedBs['formatted'],
                    'cheque_cleared_date' => null,
                    'cheque_cleared_bs_date' => null,
                    'cheque_status' => Payment::CHEQUE_PENDING,
                ],
            ];
        }

        $clearedDate = (string) ($data['cheque_cleared_date'] ?? $data['payment_date'] ?? '');
        if ($clearedDate === '') {
            throw new InvalidArgumentException('Amount received / cheque cleared date is required when recording a cleared cheque.');
        }
        $clearedBs = BikramSambatCalendar::adToBs($clearedDate);

        return [
            'payment_method' => 'cheque',
            'reference_no' => $data['reference_no'] ?? $chequeNumber,
            'is_pending' => false,
            'effective_date' => $clearedDate,
            'fields' => [
                'cheque_number' => $chequeNumber,
                'cheque_bank_name' => $data['cheque_bank_name'] ?? null,
                'cheque_date' => $chequeDate,
                'cheque_bs_date' => $chequeBs['formatted'],
                'cheque_received_date' => $receivedDate,
                'cheque_received_bs_date' => $receivedBs['formatted'],
                'cheque_cleared_date' => $clearedDate,
                'cheque_cleared_bs_date' => $clearedBs['formatted'],
                'cheque_status' => Payment::CHEQUE_CLEARED,
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $allocations
     * @return array{total_cash: string, total_tds: string, total_ar_cleared_npr: string, records: array<int, array<string, mixed>>}
     */
    private function validateReceiptAllocations(Client $client, array $allocations, string $currency, string $fxRate): array
    {
        $this->assertEachDocumentOnce(array_column($allocations, 'sales_invoice_id'));

        $totalCash = '0.00';
        $totalTds = '0.00';
        $totalArClearedNpr = '0.00';
        $records = [];

        foreach ($allocations as $alloc) {
            $invoice = SalesInvoice::lockForUpdate()->findOrFail($alloc['sales_invoice_id']);
            if ($invoice->status !== SalesInvoice::STATUS_POSTED || $invoice->client_id !== $client->id) {
                throw new LogicException("Invoice {$invoice->invoice_number} is invalid or not posted for this client.");
            }
            $this->assertPaidInDocumentCurrency("Invoice {$invoice->invoice_number}", $invoice->currency_code, $currency);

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
                throw new InvalidArgumentException(
                    "Allocated amount ({$settled}) exceeds outstanding invoice balance ({$outstanding}) on {$invoice->invoice_number}."
                );
            }

            $docRate = (string) $invoice->exchange_rate;
            $arClearedAtDocRateNpr = Money::toBaseNpr($settled, $docRate, 2);
            $settledAtPaymentRateNpr = Money::toBaseNpr($settled, $fxRate, 2);
            $lineFxDiff = Money::sub($settledAtPaymentRateNpr, $arClearedAtDocRateNpr, 2);

            $totalCash = Money::add($totalCash, $cashAlloc, 2);
            $totalTds = Money::add($totalTds, $tdsAlloc, 2);
            $totalArClearedNpr = Money::add($totalArClearedNpr, $arClearedAtDocRateNpr, 2);

            $records[] = [
                'invoice' => $invoice,
                'cash_allocated_amount' => Money::normalize($cashAlloc, 4),
                'tds_allocated_amount' => Money::normalize($tdsAlloc, 4),
                'tds_category_id' => $alloc['tds_category_id'] ?? null,
                'total_settled_amount' => Money::normalize($settled, 4),
                'base_settled_at_doc_rate_npr' => Money::normalize($arClearedAtDocRateNpr, 4),
                'fx_gain_loss_npr' => Money::normalize($lineFxDiff, 4),
            ];
        }

        return [
            'total_cash' => $totalCash,
            'total_tds' => $totalTds,
            'total_ar_cleared_npr' => $totalArClearedNpr,
            'records' => $records,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $allocations
     * @return array{total_cash: string, total_ap_cleared_npr: string, records: array<int, array<string, mixed>>}
     */
    private function validateDisbursementAllocations(Vendor $vendor, array $allocations, string $currency, string $fxRate): array
    {
        $this->assertEachDocumentOnce(array_column($allocations, 'purchase_invoice_id'));

        $totalCash = '0.00';
        $totalApClearedNpr = '0.00';
        $records = [];

        foreach ($allocations as $alloc) {
            $bill = PurchaseInvoice::lockForUpdate()->findOrFail($alloc['purchase_invoice_id']);
            if ($bill->status !== PurchaseInvoice::STATUS_POSTED || $bill->vendor_id !== $vendor->id) {
                throw new LogicException("Bill {$bill->bill_number} is invalid or not posted for this vendor.");
            }
            $this->assertPaidInDocumentCurrency("Bill {$bill->bill_number}", $bill->currency_code, $currency);

            $cashAlloc = Money::round($alloc['cash_amount'], 2);
            if (Money::lte($cashAlloc, '0')) {
                throw new InvalidArgumentException('Allocated payment amount must be positive.');
            }

            $effectivePayable = Money::sub($bill->net_payable_amount, $bill->debited_amount, 2);
            $outstanding = Money::sub($effectivePayable, $bill->paid_amount, 2);
            if (Money::gt($cashAlloc, $outstanding)) {
                throw new InvalidArgumentException(
                    "Allocated amount ({$cashAlloc}) exceeds outstanding bill balance ({$outstanding}) on {$bill->bill_number}."
                );
            }

            $docRate = (string) $bill->exchange_rate;
            $apClearedAtDocRateNpr = Money::toBaseNpr($cashAlloc, $docRate, 2);
            $paidAtPaymentRateNpr = Money::toBaseNpr($cashAlloc, $fxRate, 2);
            $lineFxDiff = Money::sub($apClearedAtDocRateNpr, $paidAtPaymentRateNpr, 2);

            $totalCash = Money::add($totalCash, $cashAlloc, 2);
            $totalApClearedNpr = Money::add($totalApClearedNpr, $apClearedAtDocRateNpr, 2);

            $records[] = [
                'bill' => $bill,
                'cash_allocated_amount' => Money::normalize($cashAlloc, 4),
                'total_settled_amount' => Money::normalize($cashAlloc, 4),
                'base_settled_at_doc_rate_npr' => Money::normalize($apClearedAtDocRateNpr, 4),
                'fx_gain_loss_npr' => Money::normalize($lineFxDiff, 4),
            ];
        }

        return [
            'total_cash' => $totalCash,
            'total_ap_cleared_npr' => $totalApClearedNpr,
            'records' => $records,
        ];
    }

    /**
     * Every amount is compared with the balance from before the payment, so two amounts for one document could overpay it.
     *
     * @param  array<int, int|string>  $documentIds
     */
    private function assertEachDocumentOnce(array $documentIds): void
    {
        if (count($documentIds) !== count(array_unique(array_map(intval(...), $documentIds)))) {
            throw new InvalidArgumentException('The same document is listed twice. Enter one amount for it.');
        }
    }

    /**
     * The amounts are subtracted from the balance of the document, so they are in its currency, whatever the bank uses.
     *
     * @throws InvalidArgumentException when they are not, because the difference would be booked as an exchange gain or loss
     */
    private function assertPaidInDocumentCurrency(string $document, string $documentCurrency, string $paymentCurrency): void
    {
        if ($documentCurrency !== $paymentCurrency) {
            throw new InvalidArgumentException(
                "{$document} is in {$documentCurrency}, so the payment must be entered in {$documentCurrency}, not in {$paymentCurrency}."
            );
        }
    }

    /**
     * @param  array<string, mixed>  $bs
     */
    private function postReceiptSettlement(
        Payment $payment,
        Client $client,
        BankAccount $bank,
        string $date,
        array $bs,
    ): void {
        $settings = CompanySetting::current() ?? throw new LogicException('Company settings missing.');
        $arAccountId = $client->ar_account_id ?? $settings->ar_account_id;
        $tdsReceivableAccountId = $settings->tds_receivable_account_id;
        $fxAccountId = $settings->fx_gain_loss_account_id;

        $payment->loadMissing('allocations');
        $totalCash = Money::round($payment->net_cash_amount, 2);
        $totalTds = Money::round($payment->tds_amount, 2);
        $baseCashNpr = Money::round($payment->base_net_cash_npr, 2);
        $baseTdsNpr = Money::round($payment->base_tds_npr, 2);
        $fxGainLossNpr = Money::round($payment->fx_gain_loss_npr, 2);
        $totalArClearedNpr = Money::sub(Money::add($baseCashNpr, $baseTdsNpr, 2), $fxGainLossNpr, 2);

        $currency = $payment->currency_code;
        $fxRate = (string) $payment->exchange_rate;

        $jeLines = [];
        if (Money::gt($baseCashNpr, '0')) {
            $chqSuffix = $payment->cheque_number ? " (Chq #{$payment->cheque_number})" : '';
            $jeLines[] = [
                'account_id' => $bank->coa_account_id,
                'client_id' => $client->id,
                'description' => "Receipt from {$client->name}{$chqSuffix}",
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
            $jeLines[] = Money::gt($fxGainLossNpr, '0')
                ? [
                    'account_id' => $fxAccountId,
                    'client_id' => $client->id,
                    'description' => 'Realized FX Gain on receipt',
                    'debit_npr' => '0',
                    'credit_npr' => $fxGainLossNpr,
                ]
                : [
                    'account_id' => $fxAccountId,
                    'client_id' => $client->id,
                    'description' => 'Realized FX Loss on receipt',
                    'debit_npr' => ltrim($fxGainLossNpr, '-'),
                    'credit_npr' => '0',
                ];
        }

        $je = $this->journalService->createAndPost(
            entryDate: $date,
            description: "Client Receipt {$payment->payment_number} ({$client->name})",
            lines: $jeLines,
            sourceType: Payment::class,
            sourceId: $payment->id,
        );

        $payment->update(['journal_entry_id' => $je->id]);

        foreach ($payment->allocations as $alloc) {
            /** @var SalesInvoice $inv */
            $inv = SalesInvoice::lockForUpdate()->findOrFail($alloc->allocatable_id);
            $newPaid = Money::add($inv->paid_amount, $alloc->cash_allocated_amount, 2);
            $newTds = Money::add($inv->tds_withheld_amount, $alloc->tds_allocated_amount, 2);
            $effectiveTotal = Money::sub($inv->grand_total, $inv->credited_amount, 2);
            $totalSettled = Money::add($newPaid, $newTds, 2);

            $inv->update([
                'paid_amount' => Money::normalize($newPaid, 4),
                'tds_withheld_amount' => Money::normalize($newTds, 4),
                'payment_status' => Money::gte($totalSettled, $effectiveTotal)
                    ? SalesInvoice::PAYMENT_PAID
                    : SalesInvoice::PAYMENT_PARTIAL,
            ]);

            if (Money::gt($alloc->tds_allocated_amount, '0')) {
                $cat = $alloc->tds_category_id ? TdsCategory::find($alloc->tds_category_id) : null;
                TdsEntry::create([
                    'direction' => 'receivable',
                    'party_type' => Client::class,
                    'party_id' => $client->id,
                    'source_type' => Payment::class,
                    'source_id' => $payment->id,
                    'tds_category_id' => $cat?->id,
                    'tds_rate_snapshot' => $cat ? $cat->rate : '1.5000',
                    'taxable_base_npr' => $inv->base_taxable_amount,
                    'tds_amount_npr' => Money::normalize(Money::toBaseNpr($alloc->tds_allocated_amount, $fxRate, 2), 4),
                    'transaction_date' => $date,
                    'bs_date' => $bs['formatted'],
                    'bs_period' => $bs['vat_period'],
                    'status' => 'pending',
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $bs
     */
    private function postDisbursementSettlement(
        Payment $payment,
        Vendor $vendor,
        BankAccount $bank,
        string $date,
        array $bs,
    ): void {
        $settings = CompanySetting::current() ?? throw new LogicException('Company settings missing.');
        $apAccountId = $vendor->ap_account_id ?? $settings->ap_account_id;
        $fxAccountId = $settings->fx_gain_loss_account_id;

        $payment->loadMissing('allocations');
        $totalCash = Money::round($payment->net_cash_amount, 2);
        $baseCashNpr = Money::round($payment->base_net_cash_npr, 2);
        $fxGainLossNpr = Money::round($payment->fx_gain_loss_npr, 2);
        $totalApClearedNpr = Money::add($baseCashNpr, $fxGainLossNpr, 2);

        $currency = $payment->currency_code;
        $fxRate = (string) $payment->exchange_rate;
        $chqSuffix = $payment->cheque_number ? " (Chq #{$payment->cheque_number})" : '';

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
                'description' => "Payment to {$vendor->name}{$chqSuffix}",
                'debit_npr' => '0',
                'credit_npr' => $baseCashNpr,
                'currency_code' => $currency,
                'fx_debit' => '0',
                'fx_credit' => $totalCash,
                'exchange_rate' => $fxRate,
            ],
        ];

        if (! Money::isZero($fxGainLossNpr)) {
            $jeLines[] = Money::gt($fxGainLossNpr, '0')
                ? [
                    'account_id' => $fxAccountId,
                    'vendor_id' => $vendor->id,
                    'description' => 'Realized FX Gain on vendor payment',
                    'debit_npr' => '0',
                    'credit_npr' => $fxGainLossNpr,
                ]
                : [
                    'account_id' => $fxAccountId,
                    'vendor_id' => $vendor->id,
                    'description' => 'Realized FX Loss on vendor payment',
                    'debit_npr' => ltrim($fxGainLossNpr, '-'),
                    'credit_npr' => '0',
                ];
        }

        $je = $this->journalService->createAndPost(
            entryDate: $date,
            description: "Vendor Payment {$payment->payment_number} ({$vendor->name})",
            lines: $jeLines,
            sourceType: Payment::class,
            sourceId: $payment->id,
        );

        $payment->update(['journal_entry_id' => $je->id]);

        foreach ($payment->allocations as $alloc) {
            /** @var PurchaseInvoice $bill */
            $bill = PurchaseInvoice::lockForUpdate()->findOrFail($alloc->allocatable_id);
            $newPaid = Money::add($bill->paid_amount, $alloc->cash_allocated_amount, 2);
            $effectivePayable = Money::sub($bill->net_payable_amount, $bill->debited_amount, 2);

            $bill->update([
                'paid_amount' => Money::normalize($newPaid, 4),
                'payment_status' => Money::gte($newPaid, $effectivePayable)
                    ? PurchaseInvoice::PAYMENT_PAID
                    : PurchaseInvoice::PAYMENT_PARTIAL,
            ]);
        }
    }

    /**
     * @param  Collection<int, PaymentAllocation>  $existingAllocations
     * @param  array<int, array<string, mixed>>  $recalculatedRecords
     */
    private function syncClearedAllocations(mixed $existingAllocations, array $recalculatedRecords): void
    {
        foreach ($existingAllocations->values() as $idx => $alloc) {
            if (! isset($recalculatedRecords[$idx])) {
                continue;
            }
            $rec = $recalculatedRecords[$idx];
            $alloc->update([
                'base_settled_at_doc_rate_npr' => $rec['base_settled_at_doc_rate_npr'],
                'fx_gain_loss_npr' => $rec['fx_gain_loss_npr'],
            ]);
        }
    }

    private function undoPosting(Payment $payment, string $date, string $reason, bool $bankShowsBoth = false): void
    {
        if (CarbonImmutable::parse($date)->lt($payment->payment_date)) {
            throw new InvalidArgumentException("Payment {$payment->payment_number} cannot be taken back before its date, {$payment->payment_date->toDateString()}.");
        }

        $tdsEntries = TdsEntry::where('source_type', Payment::class)
            ->where('source_id', $payment->id)
            ->lockForUpdate()
            ->get();

        foreach ($tdsEntries as $tds) {
            if ($tds->status !== 'pending') {
                throw new LogicException("The TDS certificate of payment {$payment->payment_number} is verified. Undo the verification in the TDS list first.");
            }
            $tds->update(['status' => 'reversed']);
        }

        if ($payment->journalEntry?->status === JournalEntry::STATUS_POSTED) {
            $this->journalService->reverseEntry($payment->journalEntry, $date, $reason, $bankShowsBoth);
        }

        $this->rollbackInvoiceOrBillAllocations($payment);
    }

    private function rollbackInvoiceOrBillAllocations(Payment $payment): void
    {
        foreach ($payment->allocations as $alloc) {
            if ($alloc->allocatable_type === SalesInvoice::class) {
                $inv = SalesInvoice::lockForUpdate()->findOrFail($alloc->allocatable_id);
                $newPaid = Money::sub($inv->paid_amount, $alloc->cash_allocated_amount, 2);
                $newTds = Money::sub($inv->tds_withheld_amount, $alloc->tds_allocated_amount, 2);
                $settled = Money::add($newPaid, $newTds, 2);
                $effectiveTotal = Money::sub($inv->grand_total, $inv->credited_amount, 2);

                $status = Money::gte($settled, $effectiveTotal)
                    ? SalesInvoice::PAYMENT_PAID
                    : (Money::gt($settled, '0') ? SalesInvoice::PAYMENT_PARTIAL : SalesInvoice::PAYMENT_UNPAID);

                $inv->update([
                    'paid_amount' => Money::normalize(Money::gt($newPaid, '0') ? $newPaid : '0', 4),
                    'tds_withheld_amount' => Money::normalize(Money::gt($newTds, '0') ? $newTds : '0', 4),
                    'payment_status' => $status,
                ]);
            } elseif ($alloc->allocatable_type === PurchaseInvoice::class) {
                $bill = PurchaseInvoice::lockForUpdate()->findOrFail($alloc->allocatable_id);
                $newPaid = Money::sub($bill->paid_amount, $alloc->cash_allocated_amount, 2);
                $effectivePayable = Money::sub($bill->net_payable_amount, $bill->debited_amount, 2);

                $status = Money::gte($newPaid, $effectivePayable)
                    ? PurchaseInvoice::PAYMENT_PAID
                    : (Money::gt($newPaid, '0') ? PurchaseInvoice::PAYMENT_PARTIAL : PurchaseInvoice::PAYMENT_UNPAID);

                $bill->update([
                    'paid_amount' => Money::normalize(Money::gt($newPaid, '0') ? $newPaid : '0', 4),
                    'payment_status' => $status,
                ]);
            }
        }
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
