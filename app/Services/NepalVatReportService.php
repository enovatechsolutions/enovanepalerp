<?php

namespace App\Services;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\CompanySetting;
use App\Models\CreditNote;
use App\Models\DebitNote;
use App\Models\ExpenseClaim;
use App\Models\ExpenseClaimItem;
use App\Models\FinalSettlement;
use App\Models\FiscalPeriod;
use App\Models\FiscalYear;
use App\Models\Payment;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\PayrollStatutoryDeposit;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\TdsEntry;
use App\Models\VatReturn;
use App\Models\Vendor;
use App\Support\Money;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class NepalVatReportService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly JournalPostingService $journalService,
    ) {}

    /**
     * Nepal VAT Schedule 9 — Sales Register (Bikri Khata).
     */
    public function schedule9SalesRegister(string $vatPeriod): array
    {
        $invoices = SalesInvoice::with('client:id,name,pan_number')
            ->where('vat_period', $vatPeriod)
            ->whereIn('status', [SalesInvoice::STATUS_POSTED])
            ->orderBy('invoice_date')
            ->orderBy('id')
            ->get();

        $creditNotes = CreditNote::with(['client:id,name,pan_number', 'salesInvoice:id,invoice_number', 'items'])
            ->where('vat_period', $vatPeriod)
            ->where('status', 'posted')
            ->orderBy('note_date')
            ->orderBy('id')
            ->get();

        $rows = [];
        $sno = 1;

        foreach ($invoices as $inv) {
            $rows[] = [
                'sno' => $sno++,
                'doc_type' => 'Sales Invoice',
                'bs_date' => $inv->bs_date,
                'ad_date' => $inv->invoice_date->toDateString(),
                'invoice_number' => $inv->invoice_number,
                'buyer_name' => $inv->client->name,
                'buyer_pan' => $inv->client->pan_number,
                'total_sales_npr' => Money::round($inv->base_grand_total, 2),
                'exempt_sales_npr' => Money::round($inv->base_exempt_amount, 2),
                'zero_rated_export_npr' => Money::round($inv->base_zero_rated_amount, 2),
                'taxable_sales_npr' => Money::round($inv->base_taxable_amount, 2),
                'output_vat_npr' => Money::round($inv->base_vat_amount, 2),
                'remarks' => $inv->supply_type === 'export_zero_rated' ? 'Zero-Rated Export (0%)' : '',
            ];
        }

        foreach ($creditNotes as $cn) {
            $rows[] = [
                'sno' => $sno++,
                'doc_type' => 'Credit Note',
                'bs_date' => $cn->bs_date,
                'ad_date' => $cn->note_date->toDateString(),
                'invoice_number' => $cn->credit_note_number,
                'buyer_name' => $cn->client->name,
                'buyer_pan' => $cn->client->pan_number,
                'total_sales_npr' => '-'.Money::round($cn->base_grand_total, 2),
                'exempt_sales_npr' => Money::sub('0', $cn->baseExemptAmount(), 2),
                'zero_rated_export_npr' => Money::sub('0', $cn->baseZeroRatedAmount(), 2),
                'taxable_sales_npr' => '-'.Money::round($cn->base_taxable_amount, 2),
                'output_vat_npr' => '-'.Money::round($cn->base_vat_amount, 2),
                'remarks' => "Ref: {$cn->salesInvoice->invoice_number} — {$cn->reason}",
            ];
        }

        return [
            'schedule' => 'Schedule 9 — Sales Register (Bikri Khata)',
            'vat_period' => $vatPeriod,
            'rows' => $rows,
            'totals' => [
                'total_sales_npr' => Money::sum(array_column($rows, 'total_sales_npr'), 2),
                'exempt_sales_npr' => Money::sum(array_column($rows, 'exempt_sales_npr'), 2),
                'zero_rated_export_npr' => Money::sum(array_column($rows, 'zero_rated_export_npr'), 2),
                'taxable_sales_npr' => Money::sum(array_column($rows, 'taxable_sales_npr'), 2),
                'output_vat_npr' => Money::sum(array_column($rows, 'output_vat_npr'), 2),
            ],
        ];
    }

    /**
     * Nepal VAT Schedule 8 — Purchase Register (Kharid Khata).
     */
    public function schedule8PurchaseRegister(string $vatPeriod): array
    {
        $bills = PurchaseInvoice::with('vendor:id,name,pan_number')
            ->where('vat_period', $vatPeriod)
            ->whereIn('status', [PurchaseInvoice::STATUS_POSTED])
            ->orderBy('bill_date')
            ->orderBy('id')
            ->get();

        $debitNotes = DebitNote::with(['vendor:id,name,pan_number', 'purchaseInvoice:id,bill_number,is_reverse_charge', 'items'])
            ->where('vat_period', $vatPeriod)
            ->where('status', 'posted')
            ->orderBy('note_date')
            ->orderBy('id')
            ->get();

        $rows = [];
        $sno = 1;

        foreach ($bills as $bill) {
            $grossWithVat = Money::add(
                Money::add($bill->base_taxable_amount, $bill->base_exempt_amount, 2),
                $bill->base_input_vat_total,
                2
            );

            $rows[] = [
                'sno' => $sno++,
                'doc_type' => $bill->is_reverse_charge ? 'Reverse Charge Service' : ($bill->purchase_type === 'import' ? 'Import' : 'Purchase Bill'),
                'bs_date' => $bill->bs_date,
                'ad_date' => $bill->bill_date->toDateString(),
                'bill_number' => $bill->bill_number,
                'vendor_invoice_or_customs_no' => $bill->customs_declaration_no ?: $bill->vendor_invoice_number,
                'supplier_name' => $bill->vendor->name,
                'supplier_pan' => $bill->vendor->pan_number,
                'is_import' => $bill->purchase_type === 'import',
                'is_reverse_charge' => $bill->is_reverse_charge,
                'total_purchase_npr' => $grossWithVat,
                'exempt_purchase_npr' => Money::round($bill->base_exempt_amount, 2),
                'taxable_purchase_npr' => Money::round($bill->base_taxable_amount, 2),
                'total_input_vat_npr' => Money::round($bill->base_input_vat_total, 2),
                'claimable_input_vat_npr' => Money::round($bill->base_claimable_vat_amount, 2),
                'non_claimable_input_vat_npr' => Money::round($bill->base_non_claimable_vat_amount, 2),
                'remarks' => $bill->is_reverse_charge ? 'Self-assessed Reverse Charge VAT 13%' : '',
            ];
        }

        foreach ($debitNotes as $dn) {
            $grossAdj = Money::sum([
                $dn->base_taxable_amount,
                $dn->baseExemptAmount(),
                $dn->base_claimable_vat_amount,
                $dn->base_non_claimable_vat_amount,
            ], 2);
            $rows[] = [
                'sno' => $sno++,
                'doc_type' => 'Debit Note',
                'bs_date' => $dn->bs_date,
                'ad_date' => $dn->note_date->toDateString(),
                'bill_number' => $dn->debit_note_number,
                'vendor_invoice_or_customs_no' => $dn->purchaseInvoice->bill_number,
                'supplier_name' => $dn->vendor->name,
                'supplier_pan' => $dn->vendor->pan_number,
                'is_import' => false,
                'is_reverse_charge' => $dn->purchaseInvoice->is_reverse_charge,
                'total_purchase_npr' => '-'.$grossAdj,
                'exempt_purchase_npr' => Money::sub('0', $dn->baseExemptAmount(), 2),
                'taxable_purchase_npr' => '-'.Money::round($dn->base_taxable_amount, 2),
                'total_input_vat_npr' => '-'.Money::round(Money::add($dn->base_claimable_vat_amount, $dn->base_non_claimable_vat_amount, 2), 2),
                'claimable_input_vat_npr' => '-'.Money::round($dn->base_claimable_vat_amount, 2),
                'non_claimable_input_vat_npr' => '-'.Money::round($dn->base_non_claimable_vat_amount, 2),
                'remarks' => "Ref: {$dn->purchaseInvoice->bill_number} — {$dn->reason}",
            ];
        }

        $claimItems = ExpenseClaimItem::with(['expenseClaim:id,claim_number,claim_type,claimant_name,vat_period,status'])
            ->whereHas('expenseClaim', fn ($q) => $q->where('vat_period', $vatPeriod)->whereIn('status', [
                ExpenseClaim::STATUS_APPROVED,
                ExpenseClaim::STATUS_PARTIAL,
                ExpenseClaim::STATUS_SETTLED,
            ]))
            ->where(function ($q) {
                $q->where('invoice_type', ExpenseClaimItem::INVOICE_FULL_TAX)
                    ->orWhere('vat_amount_npr', '>', 0);
            })
            ->orderBy('expense_date')
            ->orderBy('id')
            ->get();

        foreach ($claimItems as $item) {
            $claim = $item->expenseClaim;
            $hasVat = Money::gt((string) $item->vat_amount_npr, '0');
            $docLabel = $claim->claim_type === ExpenseClaim::TYPE_DIRECTOR_PERSONAL_PAYMENT
                ? 'Personal Payment (Tax Inv)'
                : 'Reimbursement (Tax Inv)';

            $rows[] = [
                'sno' => $sno++,
                'doc_type' => $docLabel,
                'bs_date' => $item->bs_date,
                'ad_date' => $item->expense_date->toDateString(),
                'bill_number' => $claim->claim_number,
                'vendor_invoice_or_customs_no' => $item->vendor_invoice_no ?: $claim->claim_number,
                'supplier_name' => $item->vendor_name,
                'supplier_pan' => $item->vendor_pan,
                'is_import' => false,
                'is_reverse_charge' => false,
                'total_purchase_npr' => Money::round((string) $item->gross_amount_npr, 2),
                'exempt_purchase_npr' => $hasVat ? '0.00' : Money::round((string) $item->subtotal_npr, 2),
                'taxable_purchase_npr' => $hasVat ? Money::round((string) $item->subtotal_npr, 2) : '0.00',
                'total_input_vat_npr' => Money::round((string) $item->vat_amount_npr, 2),
                'claimable_input_vat_npr' => Money::round((string) $item->claimable_vat_npr, 2),
                'non_claimable_input_vat_npr' => Money::round((string) $item->non_claimable_vat_npr, 2),
                'remarks' => "Paid by {$claim->claimant_name} ({$item->description})",
            ];
        }

        return [
            'schedule' => 'Schedule 8 — Purchase Register (Kharid Khata)',
            'vat_period' => $vatPeriod,
            'rows' => $rows,
            'totals' => [
                'total_purchase_npr' => Money::sum(array_column($rows, 'total_purchase_npr'), 2),
                'exempt_purchase_npr' => Money::sum(array_column($rows, 'exempt_purchase_npr'), 2),
                'taxable_purchase_npr' => Money::sum(array_column($rows, 'taxable_purchase_npr'), 2),
                'total_input_vat_npr' => Money::sum(array_column($rows, 'total_input_vat_npr'), 2),
                'claimable_input_vat_npr' => Money::sum(array_column($rows, 'claimable_input_vat_npr'), 2),
                'non_claimable_input_vat_npr' => Money::sum(array_column($rows, 'non_claimable_input_vat_npr'), 2),
            ],
        ];
    }

    /**
     * Nepal VAT Schedule 7 (VAT Ledger) & Schedule 10 (VAT Return Summary).
     */
    public function schedule7And10(string $vatPeriod): array
    {
        $period = FiscalPeriod::with('fiscalYear')->where('period_code', $vatPeriod)->firstOrFail();
        $company = CompanySetting::current();
        $sales = $this->schedule9SalesRegister($vatPeriod);
        $purchases = $this->schedule8PurchaseRegister($vatPeriod);

        // Previous period's closing credit carried forward
        $previousPeriod = FiscalPeriod::where('end_date', '<', $period->start_date)
            ->orderByDesc('end_date')
            ->first();
        $openingCredit = '0.00';
        if ($previousPeriod) {
            $prevReturn = VatReturn::where('fiscal_period_id', $previousPeriod->id)->first();
            $openingCredit = $prevReturn ? Money::round($prevReturn->closing_credit_npr, 2) : '0.00';
        }

        $reverseChargeOutputVat = Money::sum(
            array_map(fn ($r) => $r['is_reverse_charge'] ? $r['total_input_vat_npr'] : '0.00', $purchases['rows']),
            2
        );

        $salesOutputVat = $sales['totals']['output_vat_npr'];
        $totalOutputVat = Money::add($salesOutputVat, $reverseChargeOutputVat, 2);
        $totalClaimableInputVat = $purchases['totals']['claimable_input_vat_npr'];

        // Net VAT = Total Output VAT - Claimable Input VAT - Opening Credit Carried Forward
        $netBeforeOpening = Money::sub($totalOutputVat, $totalClaimableInputVat, 2);
        $netPosition = Money::sub($netBeforeOpening, $openingCredit, 2);

        $vatPayable = Money::gt($netPosition, '0') ? $netPosition : '0.00';
        $closingCredit = Money::lt($netPosition, '0') ? ltrim($netPosition, '-') : '0.00';

        $savedReturn = VatReturn::with(['attachments', 'settlementJournalEntry:id,entry_number'])
            ->where('bs_period', $vatPeriod)
            ->first();

        return [
            'vat_period' => $vatPeriod,
            'period_info' => $period,
            'taxpayer' => [
                'legal_name' => $company?->legal_name,
                'pan_number' => $company?->pan_number,
                'vat_number' => $company?->vat_number,
                'ird_office_name' => $company?->ird_office_name,
            ],
            'schedule_7' => [
                'opening_credit_carried_forward_npr' => $openingCredit,
                'sales_output_vat_npr' => $salesOutputVat,
                'reverse_charge_output_vat_npr' => $reverseChargeOutputVat,
                'total_output_vat_npr' => $totalOutputVat,
                'claimable_input_vat_npr' => $totalClaimableInputVat,
                'non_claimable_input_vat_npr' => $purchases['totals']['non_claimable_input_vat_npr'],
                'net_vat_payable_npr' => $vatPayable,
                'closing_credit_carried_forward_npr' => $closingCredit,
            ],
            'schedule_10' => [
                'vat_return_id' => $savedReturn?->id,
                'taxable_sales_npr' => $sales['totals']['taxable_sales_npr'],
                'export_sales_npr' => $sales['totals']['zero_rated_export_npr'],
                'exempt_sales_npr' => $sales['totals']['exempt_sales_npr'],
                'output_vat_npr' => $totalOutputVat,
                'taxable_purchases_npr' => $purchases['totals']['taxable_purchase_npr'],
                'exempt_purchases_npr' => $purchases['totals']['exempt_purchase_npr'],
                'claimable_input_vat_npr' => $totalClaimableInputVat,
                'non_claimable_input_vat_npr' => $purchases['totals']['non_claimable_input_vat_npr'],
                'opening_credit_npr' => $openingCredit,
                'net_vat_position_npr' => $netPosition,
                'vat_payable_npr' => $vatPayable,
                'excess_credit_carried_forward_npr' => $closingCredit,
                'due_date' => $period->vat_due_date->toDateString(),
                'status' => $savedReturn?->status ?? 'draft',
                'settlement_status' => $savedReturn?->settlement_status ?? 'unpaid',
                'ird_submission_no' => $savedReturn?->ird_submission_no,
                'payment_voucher_no' => $savedReturn?->payment_voucher_no,
                'payment_date' => $savedReturn?->payment_date?->toDateString(),
                'settlement_journal_entry_id' => $savedReturn?->settlement_journal_entry_id,
                'settlement_journal_entry_number' => $savedReturn?->settlementJournalEntry?->entry_number,
                'attachments' => $savedReturn?->attachments ?? [],
                'finalized_at' => $savedReturn?->finalized_at,
                'disclaimer' => $company?->ird_compliance_disclaimer,
            ],
        ];
    }

    public function finalizeSchedule10(string $vatPeriod, ?string $notes = null, ?string $irdSubmissionNo = null): VatReturn
    {
        return DB::transaction(function () use ($vatPeriod, $notes, $irdSubmissionNo) {
            $period = FiscalPeriod::lockForUpdate()->where('period_code', $vatPeriod)->firstOrFail();
            $existing = VatReturn::where('bs_period', $vatPeriod)->first();
            if ($existing && $existing->status === 'finalized') {
                throw new LogicException("VAT return for period {$vatPeriod} is already finalized.");
            }

            $summary = $this->schedule7And10($vatPeriod);
            $s7 = $summary['schedule_7'];
            $s10 = $summary['schedule_10'];

            $vatReturn = VatReturn::updateOrCreate(
                ['bs_period' => $vatPeriod],
                [
                    'fiscal_year_id' => $period->fiscal_year_id,
                    'fiscal_period_id' => $period->id,
                    'opening_credit_npr' => Money::normalize($s7['opening_credit_carried_forward_npr'], 4),
                    'local_taxable_sales_npr' => Money::normalize($s10['taxable_sales_npr'], 4),
                    'export_sales_npr' => Money::normalize($s10['export_sales_npr'], 4),
                    'exempt_sales_npr' => Money::normalize($s10['exempt_sales_npr'], 4),
                    'output_vat_npr' => Money::normalize($s7['sales_output_vat_npr'], 4),
                    'reverse_charge_output_vat_npr' => Money::normalize($s7['reverse_charge_output_vat_npr'], 4),
                    'taxable_purchases_npr' => Money::normalize($s10['taxable_purchases_npr'], 4),
                    'exempt_purchases_npr' => Money::normalize($s10['exempt_purchases_npr'], 4),
                    'claimable_input_vat_npr' => Money::normalize($s7['claimable_input_vat_npr'], 4),
                    'non_claimable_input_vat_npr' => Money::normalize($s7['non_claimable_input_vat_npr'], 4),
                    'net_vat_npr' => Money::normalize($s10['net_vat_position_npr'], 4),
                    'closing_credit_npr' => Money::normalize($s7['closing_credit_carried_forward_npr'], 4),
                    'status' => 'finalized',
                    'finalized_by' => Auth::id(),
                    'finalized_at' => now(),
                    'ird_submission_no' => $irdSubmissionNo,
                    'snapshot_payload' => $summary,
                    'notes' => $notes,
                ]
            );

            $period->update(['is_vat_locked' => true]);
            $this->auditLogger->log('vat_return.finalized', $vatReturn, null, ['bs_period' => $vatPeriod]);

            return $vatReturn->fresh(['attachments']);
        });
    }

    /**
     * Offset 2200 Output VAT and 2210 Reverse Charge VAT Payable against 1200 Input VAT Receivable
     * and record IRD bank payment.
     */
    public function settleVatReturn(string $vatPeriod, array $data): VatReturn
    {
        return DB::transaction(function () use ($vatPeriod, $data) {
            $vatReturn = VatReturn::lockForUpdate()->where('bs_period', $vatPeriod)->first();
            if (! $vatReturn || $vatReturn->status !== 'finalized') {
                $vatReturn = $this->finalizeSchedule10($vatPeriod, $data['notes'] ?? null, $data['ird_submission_no'] ?? null);
                $vatReturn = VatReturn::lockForUpdate()->findOrFail($vatReturn->id);
            }

            if ($vatReturn->settlement_status === 'settled') {
                throw new LogicException("VAT return for {$vatPeriod} is already settled.");
            }

            $outputAccId = Account::where('code', '2200')->value('id')
                ?? throw new LogicException('Account 2200 (Output VAT Payable) not found.');
            $inputAccId = Account::where('code', '1200')->value('id')
                ?? throw new LogicException('Account 1200 (Input VAT Receivable) not found.');

            $totalOutputVat = Money::add($vatReturn->output_vat_npr, $vatReturn->reverse_charge_output_vat_npr, 2);
            $availableInputCredit = Money::add($vatReturn->claimable_input_vat_npr, $vatReturn->opening_credit_npr, 2);
            $cashPayable = Money::gt($vatReturn->net_vat_npr, '0')
                ? Money::round($vatReturn->net_vat_npr, 2)
                : '0.00';

            $jeId = null;
            $bankId = null;

            $inputOffset = Money::gt($cashPayable, '0')
                ? $availableInputCredit
                : $totalOutputVat;

            // Credit/debit notes can exceed the period's sales or purchases, making any VAT total negative
            $lines = [];
            if (! Money::isZero($vatReturn->output_vat_npr)) {
                $lines[] = $this->settlementLine($outputAccId, "Clear Output VAT Payable ({$vatPeriod})", $vatReturn->output_vat_npr);
            }

            if (! Money::isZero($vatReturn->reverse_charge_output_vat_npr)) {
                $reverseChargeAccId = CompanySetting::current()?->reverse_charge_vat_account_id
                    ?? throw new LogicException('Reverse Charge VAT control account is not configured.');
                $lines[] = $this->settlementLine($reverseChargeAccId, "Clear Reverse Charge VAT Payable ({$vatPeriod})", $vatReturn->reverse_charge_output_vat_npr);
            }

            if (! Money::isZero($inputOffset)) {
                $lines[] = $this->settlementLine($inputAccId, "Offset Input VAT Receivable ({$vatPeriod})", Money::sub('0', $inputOffset, 2));
            }

            if (Money::gt($cashPayable, '0')) {
                if (empty($data['bank_account_id'])) {
                    throw new InvalidArgumentException('A bank account is required when Net VAT Payable > 0.');
                }
                $bank = BankAccount::findOrFail($data['bank_account_id']);
                $bankId = $bank->id;
                $lines[] = $this->settlementLine(
                    $bank->coa_account_id,
                    "IRD VAT Payment ({$vatPeriod}) — Voucher ".($data['payment_voucher_no'] ?? 'N/A'),
                    Money::sub('0', $cashPayable, 2),
                );
            }

            if (count($lines) >= 2) {
                $je = $this->journalService->createAndPost(
                    entryDate: $data['payment_date'],
                    description: "VAT Return Settlement ({$vatPeriod}) — IRD Sub ".($data['ird_submission_no'] ?? $vatPeriod),
                    lines: $lines,
                    sourceType: VatReturn::class,
                    sourceId: $vatReturn->id,
                );
                $jeId = $je->id;
            }

            $vatReturn->update([
                'ird_submission_no' => $data['ird_submission_no'] ?? $vatReturn->ird_submission_no,
                'payment_voucher_no' => $data['payment_voucher_no'] ?? null,
                'payment_date' => $data['payment_date'],
                'bank_account_id' => $bankId,
                'settlement_journal_entry_id' => $jeId,
                'settlement_status' => 'settled',
            ]);

            $this->auditLogger->log('vat_return.settled', $vatReturn, null, [
                'bs_period' => $vatPeriod,
                'cash_payable_npr' => $cashPayable,
                'ird_submission_no' => $vatReturn->ird_submission_no,
                'payment_voucher_no' => $vatReturn->payment_voucher_no,
            ]);

            return $vatReturn->fresh(['attachments', 'settlementJournalEntry']);
        });
    }

    /**
     * Build a journal line that debits the account when the amount is positive and credits it when negative.
     *
     * @return array{account_id: int, description: string, debit_npr: string, credit_npr: string}
     */
    private function settlementLine(int $accountId, string $description, string $amountNpr): array
    {
        $amount = Money::round($amountNpr, 2);
        $isDebit = Money::gt($amount, '0');

        return [
            'account_id' => $accountId,
            'description' => $description,
            'debit_npr' => $isDebit ? $amount : '0',
            'credit_npr' => $isDebit ? '0' : ltrim($amount, '-'),
        ];
    }

    /**
     * Update IRD submission or payment voucher reference on a finalized/settled VAT return.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateFilingReference(string $vatPeriod, array $data): VatReturn
    {
        return DB::transaction(function () use ($vatPeriod, $data) {
            $vatReturn = VatReturn::lockForUpdate()->where('bs_period', $vatPeriod)->first();
            if (! $vatReturn) {
                throw new LogicException("VAT return for {$vatPeriod} has not been finalized yet.");
            }

            $old = $vatReturn->only(['ird_submission_no', 'payment_voucher_no']);
            $vatReturn->update([
                'ird_submission_no' => $data['ird_submission_no'] ?? $vatReturn->ird_submission_no,
                'payment_voucher_no' => $data['payment_voucher_no'] ?? $vatReturn->payment_voucher_no,
            ]);

            $this->auditLogger->log('vat_return.reference_updated', $vatReturn, $old, $vatReturn->only(['ird_submission_no', 'payment_voucher_no']));

            return $vatReturn->fresh(['attachments', 'settlementJournalEntry']);
        });
    }

    /**
     * Annual IRD Annex 13 (Anusuchi-13): Party-wise annual transaction totals by PAN.
     *
     * @return array<string, mixed>
     */
    public function annex13Report(int $fiscalYearId, string $thresholdNpr = '100000.00'): array
    {
        $fy = FiscalYear::findOrFail($fiscalYearId);
        $from = $fy->start_date->toDateString();
        $to = $fy->end_date->toDateString();

        $customerRows = Client::orderBy('name')->get()->map(function (Client $client) use ($from, $to, $thresholdNpr) {
            $invoices = SalesInvoice::where('client_id', $client->id)
                ->where('status', SalesInvoice::STATUS_POSTED)
                ->whereBetween('invoice_date', [$from, $to])
                ->get();
            $credits = CreditNote::with('items')
                ->where('client_id', $client->id)
                ->where('status', 'posted')
                ->whereBetween('note_date', [$from, $to])
                ->get();
            $payments = Payment::where('client_id', $client->id)
                ->where('direction', Payment::DIRECTION_RECEIPT)
                ->where('status', 'posted')
                ->whereBetween('payment_date', [$from, $to])
                ->get();

            $taxable = Money::sub(
                Money::sum($invoices->pluck('base_taxable_amount')->all(), 2),
                Money::sum($credits->pluck('base_taxable_amount')->all(), 2),
                2
            );
            $exemptOrZero = Money::sub(
                Money::sum([
                    Money::sum($invoices->pluck('base_exempt_amount')->all(), 2),
                    Money::sum($invoices->pluck('base_zero_rated_amount')->all(), 2),
                ], 2),
                Money::sum($credits->flatMap(fn (CreditNote $note) => [$note->baseExemptAmount(), $note->baseZeroRatedAmount()])->all(), 2),
                2
            );
            $vat = Money::sub(
                Money::sum($invoices->pluck('base_vat_amount')->all(), 2),
                Money::sum($credits->pluck('base_vat_amount')->all(), 2),
                2
            );
            $totalGross = Money::sum([$taxable, $exemptOrZero, $vat], 2);
            $cashSettled = Money::sum([
                Money::sum($payments->pluck('base_net_cash_npr')->all(), 2),
                Money::sum($payments->pluck('base_tds_npr')->all(), 2),
            ], 2);
            $closing = Money::sub($totalGross, $cashSettled, 2);

            return [
                'party_type' => 'Customer',
                'party_id' => $client->id,
                'code' => $client->code,
                'name' => $client->name,
                'pan_number' => $client->pan_number,
                'taxable_amount_npr' => $taxable,
                'exempt_or_zero_npr' => $exemptOrZero,
                'vat_amount_npr' => $vat,
                'total_transaction_npr' => $totalGross,
                'settled_amount_npr' => $cashSettled,
                'closing_balance_npr' => $closing,
                'exceeds_threshold' => Money::gte($totalGross, $thresholdNpr),
            ];
        })->filter(fn ($r) => Money::gt($r['total_transaction_npr'], '0'))->values();

        $supplierRows = Vendor::orderBy('name')->get()->map(function (Vendor $vendor) use ($from, $to, $thresholdNpr) {
            $bills = PurchaseInvoice::where('vendor_id', $vendor->id)
                ->where('status', PurchaseInvoice::STATUS_POSTED)
                ->whereBetween('bill_date', [$from, $to])
                ->get();
            $debits = DebitNote::with('items')
                ->where('vendor_id', $vendor->id)
                ->where('status', 'posted')
                ->whereBetween('note_date', [$from, $to])
                ->get();
            $payments = Payment::where('vendor_id', $vendor->id)
                ->where('direction', Payment::DIRECTION_DISBURSEMENT)
                ->where('status', 'posted')
                ->whereBetween('payment_date', [$from, $to])
                ->get();

            $taxable = Money::sub(
                Money::sum($bills->pluck('base_taxable_amount')->all(), 2),
                Money::sum($debits->pluck('base_taxable_amount')->all(), 2),
                2
            );
            $exempt = Money::sub(
                Money::sum($bills->pluck('base_exempt_amount')->all(), 2),
                Money::sum($debits->map(fn (DebitNote $note) => $note->baseExemptAmount())->all(), 2),
                2
            );
            $vat = Money::sub(
                Money::sum($bills->pluck('base_input_vat_total')->all(), 2),
                Money::sum($debits->flatMap(fn (DebitNote $note) => [$note->base_claimable_vat_amount, $note->base_non_claimable_vat_amount])->all(), 2),
                2
            );
            $totalGross = Money::sum([$taxable, $exempt, $vat], 2);
            $settled = Money::sum($payments->pluck('base_net_cash_npr')->all(), 2);
            $tdsWithheld = Money::sum($bills->pluck('base_tds_amount')->all(), 2);
            $closing = Money::sub($totalGross, Money::add($settled, $tdsWithheld, 2), 2);

            return [
                'party_type' => 'Supplier',
                'party_id' => $vendor->id,
                'code' => $vendor->code,
                'name' => $vendor->name,
                'pan_number' => $vendor->pan_number,
                'taxable_amount_npr' => $taxable,
                'exempt_or_zero_npr' => $exempt,
                'vat_amount_npr' => $vat,
                'total_transaction_npr' => $totalGross,
                'settled_amount_npr' => Money::add($settled, $tdsWithheld, 2),
                'closing_balance_npr' => $closing,
                'exceeds_threshold' => Money::gte($totalGross, $thresholdNpr),
            ];
        })->filter(fn ($r) => Money::gt($r['total_transaction_npr'], '0'))->values();

        return [
            'fiscal_year' => $fy,
            'threshold_npr' => Money::round($thresholdNpr, 2),
            'customers' => $customerRows,
            'suppliers' => $supplierRows,
        ];
    }

    /**
     * Unified IRD Taxpayer Portal Filing Sheet (VAT Schedule-10 + Annex 8/9 + e-TDS + Remittance Summary)
     * structured cleanly for manual portal entry and auditor handover.
     *
     * @return array<string, mixed>
     */
    public function irdPortalFilingPack(string $vatPeriod): array
    {
        $s710 = $this->schedule7And10($vatPeriod);
        $sales = $this->schedule9SalesRegister($vatPeriod);
        $purchases = $this->schedule8PurchaseRegister($vatPeriod);
        $company = CompanySetting::current();

        $localTaxablePurchases = Money::sum(
            array_map(fn ($r) => ! $r['is_import'] ? $r['taxable_purchase_npr'] : '0.00', $purchases['rows']),
            2
        );
        $localClaimableVat = Money::sum(
            array_map(fn ($r) => ! $r['is_import'] ? $r['claimable_input_vat_npr'] : '0.00', $purchases['rows']),
            2
        );
        $importTaxablePurchases = Money::sum(
            array_map(fn ($r) => $r['is_import'] ? $r['taxable_purchase_npr'] : '0.00', $purchases['rows']),
            2
        );
        $importClaimableVat = Money::sum(
            array_map(fn ($r) => $r['is_import'] ? $r['claimable_input_vat_npr'] : '0.00', $purchases['rows']),
            2
        );

        $totalSalesValue = Money::sum([
            $s710['schedule_10']['taxable_sales_npr'],
            $s710['schedule_10']['export_sales_npr'],
            $s710['schedule_10']['exempt_sales_npr'],
        ], 2);

        $totalPurchaseValue = Money::sum([
            $localTaxablePurchases,
            $importTaxablePurchases,
            $s710['schedule_10']['exempt_purchases_npr'],
        ], 2);

        // Payroll Salary e-TDS (11211 1% SST vs 11112 Remuneration Tax)
        $payrollItems = PayrollItem::with(['employee:id,employee_code,full_name,pan_number', 'payrollRun:id,payroll_number,bs_period,run_date,bs_date,status'])
            ->whereHas('payrollRun', fn ($q) => $q->where('bs_period', $vatPeriod)->whereIn('status', [
                PayrollRun::STATUS_APPROVED,
                PayrollRun::STATUS_PARTIALLY_PAID,
                PayrollRun::STATUS_PAID,
            ]))
            ->where('income_tax_tds_npr', '>', 0)
            ->orderBy('id')
            ->get();

        $settlements = FinalSettlement::with('employee:id,employee_code,full_name,pan_number')
            ->where('bs_date', 'like', $vatPeriod.'-%')
            ->where('benefits_tax_npr', '>', 0)
            ->orderBy('id')
            ->get();

        $salaryTaxDeposits = PayrollStatutoryDeposit::where('bs_period', $vatPeriod)
            ->where('deposit_type', 'income_tax_tds')
            ->get();
        $totalSalaryTaxDeposited = Money::sum($salaryTaxDeposits->pluck('amount_npr')->all(), 2);

        $ssfItems = PayrollItem::whereHas('payrollRun', fn ($q) => $q->where('bs_period', $vatPeriod)->whereIn('status', [
            PayrollRun::STATUS_APPROVED,
            PayrollRun::STATUS_PARTIALLY_PAID,
            PayrollRun::STATUS_PAID,
        ]))->get();
        $totalSsfAccrued = Money::add(
            Money::sum($ssfItems->pluck('employee_ssf_npr')->all(), 2),
            Money::sum($ssfItems->pluck('employer_ssf_npr')->all(), 2),
            2
        );
        $totalSsfDeposited = Money::sum(
            PayrollStatutoryDeposit::where('bs_period', $vatPeriod)->where('deposit_type', 'ssf')->pluck('amount_npr')->all(),
            2
        );

        $etdsRows = [];
        $sst11211Total = '0.00';
        $remun11112Total = '0.00';
        $vendorTdsTotal = '0.00';
        $vendorTdsSettled = '0.00';
        $sno = 1;

        $salaryTaxSources = [
            ...$payrollItems->map(fn (PayrollItem $item) => [
                $item, 'Salary Payroll', $item->payrollRun->payroll_number, $item->payrollRun->bs_date, $item->payrollRun->run_date,
            ]),
            ...$settlements->map(fn (FinalSettlement $settlement) => [
                $settlement, 'Final Settlement', $settlement->settlement_number, $settlement->bs_date, $settlement->settlement_date,
            ]),
        ];

        foreach ($salaryTaxSources as [$source, $sourceCategory, $sourceRef, $paymentDateBs, $paymentDateAd]) {
            $split = $source->salaryTaxSplit();
            $sst11211Total = Money::add($sst11211Total, $split['sst_tax_npr'], 2);
            $remun11112Total = Money::add($remun11112Total, $split['remuneration_tax_npr'], 2);

            $taxHeads = [
                ['11211', '11211 — Social Security Tax (1% Salary SST)', $split['sst_payment_npr'], $split['sst_tax_npr']],
                ['11112', '11112 — Remuneration / Salary Income Tax (e-TDS)', $split['remuneration_payment_npr'], $split['remuneration_tax_npr']],
            ];

            foreach ($taxHeads as [$revenueCode, $revenueHead, $paymentAmt, $tdsAmt]) {
                if (Money::isZero($tdsAmt)) {
                    continue;
                }

                $etdsRows[] = [
                    'sno' => $sno++,
                    'source_category' => $sourceCategory,
                    'source_ref' => $sourceRef,
                    'withholdee_pan' => $source->employee?->pan_number,
                    'withholdee_name' => $source->employee?->full_name,
                    'payment_date_bs' => $paymentDateBs,
                    'payment_date_ad' => $paymentDateAd?->toDateString(),
                    'payment_amount_npr' => $paymentAmt,
                    'tds_amount_npr' => $tdsAmt,
                    'revenue_code' => $revenueCode,
                    'tds_type_label' => $revenueHead,
                    'deposit_status' => Money::gte($totalSalaryTaxDeposited, Money::add($sst11211Total, $remun11112Total, 2)) ? 'deposited' : 'pending',
                    'voucher_no' => $salaryTaxDeposits->pluck('voucher_or_etds_ref')->filter()->implode(', ') ?: null,
                ];
            }
        }

        // Vendor Service / Non-Salary Payable TDS (excluding reversed entries)
        $vendorTdsEntries = TdsEntry::with(['party', 'tdsCategory:id,code,name,section_ref,rate'])
            ->where('bs_period', $vatPeriod)
            ->where('direction', 'payable')
            ->where('status', '!=', 'reversed')
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->get();

        foreach ($vendorTdsEntries as $entry) {
            $tdsAmt = Money::round($entry->tds_amount_npr, 2);
            $vendorTdsTotal = Money::add($vendorTdsTotal, $tdsAmt, 2);
            if ($entry->status === 'settled') {
                $vendorTdsSettled = Money::add($vendorTdsSettled, $tdsAmt, 2);
            }

            $etdsRows[] = [
                'sno' => $sno++,
                'source_category' => 'Vendor / Party TDS',
                'source_ref' => $entry->tdsCategory?->code ?? 'TDS',
                'withholdee_pan' => $entry->party?->pan_number ?? null,
                'withholdee_name' => $entry->party?->name ?? 'Unknown Party',
                'payment_date_bs' => $entry->bs_date,
                'payment_date_ad' => $entry->transaction_date?->toDateString(),
                'payment_amount_npr' => Money::round($entry->taxable_base_npr, 2),
                'tds_amount_npr' => $tdsAmt,
                'revenue_code' => $entry->tdsCategory?->section_ref ?? 'Sec 88',
                'tds_type_label' => ($entry->tdsCategory?->section_ref ?? 'TDS').' — '.($entry->tdsCategory?->name ?? 'Service TDS').' ('.((float) $entry->tds_rate_snapshot).'%)',
                'deposit_status' => $entry->status,
                'voucher_no' => $entry->certificate_or_voucher_no,
            ];
        }

        // Deposits are recorded as one salary tax amount, so they cover the 11211 head first and then 11112
        $remunerationTaxDeposited = Money::gt($totalSalaryTaxDeposited, $sst11211Total)
            ? Money::sub($totalSalaryTaxDeposited, $sst11211Total, 2)
            : '0.00';
        $pendingRemunerationTax = Money::gt($remun11112Total, $remunerationTaxDeposited)
            ? Money::sub($remun11112Total, $remunerationTaxDeposited, 2)
            : '0.00';
        $pendingVendorTds = Money::sub($vendorTdsTotal, $vendorTdsSettled, 2);

        return [
            'vat_period' => $vatPeriod,
            'period_info' => $s710['period_info'],
            'taxpayer' => [
                ...$s710['taxpayer'],
                'vat_filing_frequency' => $company?->vat_filing_frequency ?? 'monthly',
                'disclaimer' => $company?->ird_compliance_disclaimer,
            ],
            'vat_portal_boxes' => [
                'vat_return_id' => $s710['schedule_10']['vat_return_id'],
                'taxable_sales_npr' => $s710['schedule_10']['taxable_sales_npr'],
                'output_vat_npr' => $s710['schedule_7']['sales_output_vat_npr'],
                'reverse_charge_output_vat_npr' => $s710['schedule_7']['reverse_charge_output_vat_npr'],
                'export_sales_npr' => $s710['schedule_10']['export_sales_npr'],
                'exempt_sales_npr' => $s710['schedule_10']['exempt_sales_npr'],
                'total_sales_npr' => $totalSalesValue,
                'total_output_vat_npr' => $s710['schedule_7']['total_output_vat_npr'],
                'local_taxable_purchases_npr' => $localTaxablePurchases,
                'local_claimable_input_vat_npr' => $localClaimableVat,
                'import_taxable_purchases_npr' => $importTaxablePurchases,
                'import_claimable_input_vat_npr' => $importClaimableVat,
                'exempt_purchases_npr' => $s710['schedule_10']['exempt_purchases_npr'],
                'non_claimable_input_vat_npr' => $s710['schedule_10']['non_claimable_input_vat_npr'],
                'total_purchases_npr' => $totalPurchaseValue,
                'total_claimable_input_vat_npr' => $s710['schedule_10']['claimable_input_vat_npr'],
                'opening_credit_npr' => $s710['schedule_10']['opening_credit_npr'],
                'net_vat_position_npr' => $s710['schedule_10']['net_vat_position_npr'],
                'vat_payable_npr' => $s710['schedule_10']['vat_payable_npr'],
                'excess_credit_carried_forward_npr' => $s710['schedule_10']['excess_credit_carried_forward_npr'],
                'due_date' => $s710['schedule_10']['due_date'],
                'status' => $s710['schedule_10']['status'],
                'settlement_status' => $s710['schedule_10']['settlement_status'],
                'ird_submission_no' => $s710['schedule_10']['ird_submission_no'],
                'payment_voucher_no' => $s710['schedule_10']['payment_voucher_no'],
                'payment_date' => $s710['schedule_10']['payment_date'],
                'finalized_at' => $s710['schedule_10']['finalized_at'],
            ],
            'sales_register' => $sales['rows'],
            'purchase_register' => $purchases['rows'],
            'etds_rows' => $etdsRows,
            'voucher_summary' => [
                [
                    'revenue_head' => 'VAT Payable (Schedule-10 — e.g. 33114 Services / 33113 Sales)',
                    'total_assessed_npr' => $s710['schedule_10']['vat_payable_npr'],
                    'deposited_npr' => $s710['schedule_10']['settlement_status'] === 'settled' ? $s710['schedule_10']['vat_payable_npr'] : '0.00',
                    'pending_npr' => $s710['schedule_10']['settlement_status'] === 'settled' ? '0.00' : $s710['schedule_10']['vat_payable_npr'],
                    'status' => $s710['schedule_10']['settlement_status'] === 'settled' ? 'settled' : $s710['schedule_10']['status'],
                ],
                [
                    'revenue_head' => '11211 — Salary Social Security Tax (1% SST)',
                    'total_assessed_npr' => $sst11211Total,
                    'deposited_npr' => Money::gte($totalSalaryTaxDeposited, $sst11211Total) ? $sst11211Total : $totalSalaryTaxDeposited,
                    'pending_npr' => Money::gt($sst11211Total, $totalSalaryTaxDeposited) ? Money::sub($sst11211Total, $totalSalaryTaxDeposited, 2) : '0.00',
                    'status' => Money::isZero($sst11211Total) || Money::gte($totalSalaryTaxDeposited, $sst11211Total) ? 'clear' : 'pending',
                ],
                [
                    'revenue_head' => '11112 — Salary Remuneration Income Tax (TDS)',
                    'total_assessed_npr' => $remun11112Total,
                    'deposited_npr' => $remunerationTaxDeposited,
                    'pending_npr' => $pendingRemunerationTax,
                    'status' => Money::isZero($pendingRemunerationTax) ? 'clear' : 'pending',
                ],
                [
                    'revenue_head' => 'Vendor / Contractor Service TDS (e-TDS)',
                    'total_assessed_npr' => $vendorTdsTotal,
                    'deposited_npr' => $vendorTdsSettled,
                    'pending_npr' => $pendingVendorTds,
                    'status' => Money::isZero($pendingVendorTds) ? 'clear' : 'pending',
                ],
                [
                    'revenue_head' => 'SSF Contributions (11% Emp + 20% Employer)',
                    'total_assessed_npr' => $totalSsfAccrued,
                    'deposited_npr' => $totalSsfDeposited,
                    'pending_npr' => Money::gt($totalSsfAccrued, $totalSsfDeposited) ? Money::sub($totalSsfAccrued, $totalSsfDeposited, 2) : '0.00',
                    'status' => Money::isZero($totalSsfAccrued) || Money::gte($totalSsfDeposited, $totalSsfAccrued) ? 'clear' : 'pending',
                ],
            ],
        ];
    }
}
