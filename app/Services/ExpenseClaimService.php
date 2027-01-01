<?php

namespace App\Services;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\CompanySetting;
use App\Models\Employee;
use App\Models\ExpenseClaim;
use App\Models\ExpenseClaimItem;
use App\Models\ExpenseClaimSettlement;
use App\Models\FiscalPeriod;
use App\Models\TaxRate;
use App\Models\TdsCategory;
use App\Models\TdsEntry;
use App\Models\Vendor;
use App\Support\BikramSambatCalendar;
use App\Support\IncomeTaxRules;
use App\Support\Money;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class ExpenseClaimService
{
    public const PAN_INVOICE_LIMIT_NPR = '2000.00';

    public const ABBREVIATED_INVOICE_LIMIT_NPR = '10000.00';

    public function __construct(
        private readonly JournalPostingService $journalService,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Create an employee expense reimbursement claim or a Pvt. Ltd. director personal payment record.
     *
     * @param  array<string, mixed>  $data
     */
    public function createClaim(array $data): ExpenseClaim
    {
        return DB::transaction(function () use ($data) {
            $claimType = (string) $data['claim_type'];
            if (! in_array($claimType, [ExpenseClaim::TYPE_EMPLOYEE_REIMBURSEMENT, ExpenseClaim::TYPE_DIRECTOR_PERSONAL_PAYMENT], true)) {
                throw new InvalidArgumentException('Invalid claim type. Only employee_reimbursement or director_personal_payment is permitted.');
            }

            $employee = null;
            if ($claimType === ExpenseClaim::TYPE_EMPLOYEE_REIMBURSEMENT) {
                if (empty($data['employee_id'])) {
                    throw new InvalidArgumentException('Employee is required for an expense reimbursement claim.');
                }
                $employee = Employee::findOrFail($data['employee_id']);
            } elseif (! empty($data['employee_id'])) {
                $employee = Employee::findOrFail($data['employee_id']);
            }

            $claimantName = $employee
                ? $employee->full_name
                : trim((string) ($data['claimant_name'] ?? ''));
            if ($claimantName === '') {
                throw new InvalidArgumentException('Director / claimant name is required.');
            }
            $claimantPan = $employee?->pan_number ?: ($data['claimant_pan'] ?? null);

            $claimDate = (string) $data['claim_date'];
            $bs = BikramSambatCalendar::adToBs($claimDate);

            $directorFundSource = $claimType === ExpenseClaim::TYPE_DIRECTOR_PERSONAL_PAYMENT
                ? ($data['director_fund_source'] ?? 'personal_bank_transfer')
                : null;
            $directorPaymentRef = $claimType === ExpenseClaim::TYPE_DIRECTOR_PERSONAL_PAYMENT
                ? ($data['director_payment_ref'] ?? null)
                : null;

            $computed = $this->computeItems($claimType, $claimDate, $data['items'], $directorFundSource);

            $prefix = $claimType === ExpenseClaim::TYPE_DIRECTOR_PERSONAL_PAYMENT ? 'PPD' : 'EXP';
            $claim = ExpenseClaim::create([
                'claim_number' => $this->nextNumber($prefix, $bs['year'], ExpenseClaim::class, 'claim_number'),
                'claim_type' => $claimType,
                'employee_id' => $employee?->id,
                'user_id' => $data['user_id'] ?? $employee?->user_id,
                'claimant_name' => $claimantName,
                'claimant_pan' => $claimantPan,
                'claim_date' => $claimDate,
                'bs_date' => $bs['formatted'],
                'vat_period' => $bs['vat_period'],
                'title' => $data['title'],
                'director_fund_source' => $directorFundSource,
                'director_payment_ref' => $directorPaymentRef,
                'taxable_amount_npr' => $computed['taxable_amount_npr'],
                'exempt_amount_npr' => $computed['exempt_amount_npr'],
                'input_vat_total_npr' => $computed['input_vat_total_npr'],
                'claimable_vat_amount_npr' => $computed['claimable_vat_amount_npr'],
                'non_claimable_vat_amount_npr' => $computed['non_claimable_vat_amount_npr'],
                'tds_amount_npr' => $computed['tds_amount_npr'],
                'gross_amount_npr' => $computed['gross_amount_npr'],
                'net_reimbursable_npr' => $computed['net_reimbursable_npr'],
                'settled_amount_npr' => '0.0000',
                'status' => ExpenseClaim::STATUS_DRAFT,
                'has_ird_warnings' => $computed['has_ird_warnings'],
                'ird_compliance_summary' => $computed['ird_compliance_summary'],
                'created_by' => Auth::id(),
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($computed['lines'] as $line) {
                ExpenseClaimItem::create([
                    'expense_claim_id' => $claim->id,
                    ...$line,
                ]);
            }

            $this->auditLogger->log('expense_claim.created', $claim, null, [
                'claim_number' => $claim->claim_number,
                'claim_type' => $claim->claim_type,
                'net_reimbursable_npr' => $claim->net_reimbursable_npr,
            ]);

            return $claim->load(['employee', 'items.expenseAccount', 'items.vendor', 'items.taxRate', 'items.tdsCategory']);
        });
    }

    public function approveClaim(ExpenseClaim $claim): ExpenseClaim
    {
        return DB::transaction(function () use ($claim) {
            $locked = ExpenseClaim::with(['items.expenseAccount', 'items.tdsCategory', 'items.vendor'])
                ->lockForUpdate()
                ->findOrFail($claim->id);

            if ($locked->status !== ExpenseClaim::STATUS_DRAFT) {
                throw new LogicException("Claim {$locked->claim_number} is already {$locked->status}.");
            }

            if ($this->hasVatReturnImpact($locked)) {
                $this->assertVatPeriodUnlocked($locked->vat_period);
            }

            $settings = CompanySetting::current() ?? throw new LogicException('Company settings missing.');
            $payableCode = $locked->claim_type === ExpenseClaim::TYPE_DIRECTOR_PERSONAL_PAYMENT ? '2350' : '2340';
            $payableAccount = Account::where('code', $payableCode)->first()
                ?? throw new LogicException("Account {$payableCode} is missing. Add it to the chart of accounts.");

            $inputVatAccountId = $settings->input_vat_account_id
                ?? throw new LogicException('Input VAT account is not configured.');
            $tdsPayableAccountId = $settings->tds_payable_account_id
                ?? throw new LogicException('TDS Payable account is not configured.');

            $jeLines = [];

            foreach ($locked->items as $item) {
                if ($item->is_personal_expense) {
                    throw new LogicException(
                        "Line '{$item->description}' is marked as a personal/domestic expense and cannot be approved as a Pvt. Ltd. business claim under ITA 2058 Sec 21(1)(a) & Companies Act 2063 Sec 101."
                    );
                }

                $expenseDebit = Money::add((string) $item->subtotal_npr, (string) $item->non_claimable_vat_npr, 2);
                $suffix = Money::gt((string) $item->non_claimable_vat_npr, '0') ? ' (incl. non-claimable VAT)' : '';
                if (! $item->is_tax_deductible) {
                    $suffix .= ' [Sec 21 Non-Deductible Add-Back]';
                }

                $jeLines[] = [
                    'account_id' => $item->expense_account_id,
                    'vendor_id' => $item->vendor_id,
                    'description' => "{$item->description} — {$item->vendor_name}{$suffix}",
                    'debit_npr' => $expenseDebit,
                    'credit_npr' => '0',
                ];
            }

            if (Money::gt((string) $locked->claimable_vat_amount_npr, '0')) {
                $jeLines[] = [
                    'account_id' => $inputVatAccountId,
                    'description' => "Claimable Input VAT on {$locked->claim_number}",
                    'debit_npr' => $locked->claimable_vat_amount_npr,
                    'credit_npr' => '0',
                ];
            }

            $payableLabel = $locked->claim_type === ExpenseClaim::TYPE_DIRECTOR_PERSONAL_PAYMENT
                ? "Due to Director ({$locked->claimant_name}) — {$locked->claim_number}"
                : "Expense Reimbursement Payable ({$locked->claimant_name}) — {$locked->claim_number}";

            $jeLines[] = [
                'account_id' => $payableAccount->id,
                'description' => $payableLabel,
                'debit_npr' => '0',
                'credit_npr' => $locked->net_reimbursable_npr,
            ];

            if (Money::gt((string) $locked->tds_amount_npr, '0')) {
                $jeLines[] = [
                    'account_id' => $tdsPayableAccountId,
                    'description' => "Vendor TDS Payable on {$locked->claim_number}",
                    'debit_npr' => '0',
                    'credit_npr' => $locked->tds_amount_npr,
                ];
            }

            $je = $this->journalService->createAndPost(
                entryDate: $locked->claim_date->toDateString(),
                description: "{$payableLabel}: {$locked->title}",
                lines: $jeLines,
                sourceType: ExpenseClaim::class,
                sourceId: $locked->id,
            );

            foreach ($locked->items as $item) {
                if (Money::gt((string) $item->tds_amount_npr, '0')) {
                    TdsEntry::create([
                        'direction' => 'payable',
                        'party_type' => $item->vendor_id ? Vendor::class : ExpenseClaimItem::class,
                        'party_id' => $item->vendor_id ?? $item->id,
                        'source_type' => ExpenseClaim::class,
                        'source_id' => $locked->id,
                        'tds_category_id' => $item->tds_category_id,
                        'tds_rate_snapshot' => $item->tds_rate_snapshot,
                        'taxable_base_npr' => $item->subtotal_npr,
                        'tds_amount_npr' => $item->tds_amount_npr,
                        'transaction_date' => $item->expense_date->toDateString(),
                        'bs_date' => $item->bs_date,
                        'bs_period' => $locked->vat_period,
                        'status' => 'pending',
                    ]);
                }
            }

            $locked->update([
                'status' => ExpenseClaim::STATUS_APPROVED,
                'journal_entry_id' => $je->id,
                'approved_at' => now(),
                'approved_by' => Auth::id(),
            ]);

            $this->auditLogger->log('expense_claim.approved', $locked, null, [
                'claim_number' => $locked->claim_number,
                'journal_entry_id' => $je->id,
            ]);

            return $locked->fresh([
                'employee',
                'items.expenseAccount',
                'items.vendor',
                'items.taxRate',
                'items.tdsCategory',
                'settlements.bankAccount',
                'journalEntry',
                'attachments',
            ]);
        });
    }

    public function reverseClaim(ExpenseClaim $claim, string $reversalDate, string $reason): ExpenseClaim
    {
        return DB::transaction(function () use ($claim, $reversalDate, $reason) {
            $locked = ExpenseClaim::with(['journalEntry', 'items'])->lockForUpdate()->findOrFail($claim->id);

            if ($locked->status !== ExpenseClaim::STATUS_APPROVED) {
                throw new LogicException('Only approved unpaid claims can be reversed.');
            }
            if (Money::gt((string) $locked->settled_amount_npr, '0')) {
                throw new LogicException('Cannot reverse a claim that already has settlements posted. Reverse settlements first.');
            }

            if ($this->hasVatReturnImpact($locked)) {
                $this->assertVatPeriodUnlocked($locked->vat_period);
            }

            if ($locked->journalEntry) {
                $this->journalService->reverseEntry($locked->journalEntry, $reversalDate, $reason);
            }

            $locked->update(['status' => ExpenseClaim::STATUS_REVERSED]);

            TdsEntry::where('source_type', ExpenseClaim::class)
                ->where('source_id', $locked->id)
                ->update(['status' => 'reversed']);

            $this->auditLogger->log('expense_claim.reversed', $locked, null, ['reason' => $reason]);

            return $locked->fresh(['employee', 'items', 'journalEntry']);
        });
    }

    /**
     * Settle an approved employee reimbursement or Due-to-Director balance from a company bank/cash account.
     *
     * @param  array<string, mixed>  $data
     * @return array{settlement: ExpenseClaimSettlement, compliance_warning: ?string}
     */
    public function settleClaim(ExpenseClaim $claim, array $data): array
    {
        return DB::transaction(function () use ($claim, $data) {
            $locked = ExpenseClaim::lockForUpdate()->findOrFail($claim->id);

            if (! in_array($locked->status, [ExpenseClaim::STATUS_APPROVED, ExpenseClaim::STATUS_PARTIAL], true)) {
                throw new LogicException("Claim {$locked->claim_number} is {$locked->status} and cannot be settled.");
            }

            $bank = BankAccount::findOrFail($data['bank_account_id']);
            if ($bank->currency_code !== 'NPR') {
                throw new InvalidArgumentException('Reimbursements and Director Personal Payment settlements must be paid from an NPR bank or cash account.');
            }

            $amount = Money::round((string) $data['amount_npr'], 2);
            if (Money::lte($amount, '0')) {
                throw new InvalidArgumentException('Settlement amount must be greater than zero.');
            }

            $outstanding = Money::sub((string) $locked->net_reimbursable_npr, (string) $locked->settled_amount_npr, 2);
            if (Money::gt($amount, $outstanding)) {
                throw new InvalidArgumentException("Settlement amount ({$amount}) exceeds remaining payable ({$outstanding}).");
            }

            $paymentMethod = (string) ($data['payment_method'] ?? ($bank->is_cash ? 'cash' : 'bank_transfer'));
            $isCashSettlement = $bank->is_cash || $paymentMethod === 'cash';

            $complianceWarning = null;
            $cashPaymentLimit = IncomeTaxRules::cashPaymentLimitOn((string) $data['settlement_date']);
            if ($isCashSettlement && Money::gt($amount, $cashPaymentLimit)) {
                $complianceWarning = 'IRD Sec 21(2) Warning: Cash settlements above NPR '.number_format((float) $cashPaymentLimit).' lack a formal banking trail and create audit risk. Use Bank Transfer, Cheque, or ConnectIPS.';
            } elseif ($locked->claim_type === ExpenseClaim::TYPE_DIRECTOR_PERSONAL_PAYMENT && $isCashSettlement) {
                $complianceWarning = 'IRD Audit Advisory: Repayments to a Director (Due to Director) should ideally use a verifiable banking channel (Cheque / Bank Transfer / ConnectIPS) for clean source-of-funds tracing.';
            }

            $payableCode = $locked->claim_type === ExpenseClaim::TYPE_DIRECTOR_PERSONAL_PAYMENT ? '2350' : '2340';
            $payableAccount = Account::where('code', $payableCode)->first()
                ?? throw new LogicException("Control account {$payableCode} is missing.");

            $date = (string) $data['settlement_date'];
            $bs = BikramSambatCalendar::adToBs($date);

            $prefix = $locked->claim_type === ExpenseClaim::TYPE_DIRECTOR_PERSONAL_PAYMENT ? 'DSET' : 'REIMB';
            $settlementNumber = $this->nextNumber($prefix, $bs['year'], ExpenseClaimSettlement::class, 'settlement_number');

            $settlement = ExpenseClaimSettlement::create([
                'settlement_number' => $settlementNumber,
                'expense_claim_id' => $locked->id,
                'bank_account_id' => $bank->id,
                'settlement_date' => $date,
                'bs_date' => $bs['formatted'],
                'vat_period' => $bs['vat_period'],
                'payment_method' => $paymentMethod,
                'reference_no' => $data['reference_no'] ?? null,
                'amount_npr' => Money::normalize($amount, 4),
                'status' => ExpenseClaimSettlement::STATUS_POSTED,
                'created_by' => Auth::id(),
                'notes' => $data['notes'] ?? null,
            ]);

            $desc = $locked->claim_type === ExpenseClaim::TYPE_DIRECTOR_PERSONAL_PAYMENT
                ? "Due to Director settlement {$settlementNumber} ({$locked->claimant_name} — {$locked->claim_number})"
                : "Reimbursement settlement {$settlementNumber} ({$locked->claimant_name} — {$locked->claim_number})";

            $je = $this->journalService->createAndPost(
                entryDate: $date,
                description: $desc,
                lines: [
                    [
                        'account_id' => $payableAccount->id,
                        'description' => $desc,
                        'debit_npr' => $amount,
                        'credit_npr' => '0',
                    ],
                    [
                        'account_id' => $bank->coa_account_id,
                        'description' => "Disbursement via {$bank->account_name}",
                        'debit_npr' => '0',
                        'credit_npr' => $amount,
                    ],
                ],
                sourceType: ExpenseClaimSettlement::class,
                sourceId: $settlement->id,
            );

            $settlement->update(['journal_entry_id' => $je->id]);

            $newSettled = Money::add((string) $locked->settled_amount_npr, $amount, 2);
            $newStatus = Money::gte($newSettled, (string) $locked->net_reimbursable_npr)
                ? ExpenseClaim::STATUS_SETTLED
                : ExpenseClaim::STATUS_PARTIAL;

            $locked->update([
                'settled_amount_npr' => Money::normalize($newSettled, 4),
                'status' => $newStatus,
            ]);

            $this->auditLogger->log('expense_claim.settled', $settlement, null, [
                'claim_number' => $locked->claim_number,
                'amount_npr' => $amount,
            ]);

            return [
                'settlement' => $settlement->fresh(['bankAccount', 'journalEntry', 'expenseClaim']),
                'compliance_warning' => $complianceWarning,
            ];
        });
    }

    public function reverseSettlement(ExpenseClaimSettlement $settlement, string $reversalDate, string $reason): ExpenseClaimSettlement
    {
        return DB::transaction(function () use ($settlement, $reversalDate, $reason) {
            $locked = ExpenseClaimSettlement::with(['expenseClaim', 'journalEntry'])
                ->lockForUpdate()
                ->findOrFail($settlement->id);

            if ($locked->status !== ExpenseClaimSettlement::STATUS_POSTED) {
                throw new LogicException("Settlement {$locked->settlement_number} is already reversed.");
            }

            if ($locked->journalEntry) {
                $this->journalService->reverseEntry($locked->journalEntry, $reversalDate, $reason);
            }

            $locked->update(['status' => ExpenseClaimSettlement::STATUS_REVERSED]);

            $claim = ExpenseClaim::lockForUpdate()->findOrFail($locked->expense_claim_id);
            $newSettled = Money::sub((string) $claim->settled_amount_npr, (string) $locked->amount_npr, 2);
            if (Money::lt($newSettled, '0')) {
                $newSettled = '0.00';
            }

            $claim->update([
                'settled_amount_npr' => Money::normalize($newSettled, 4),
                'status' => Money::gt($newSettled, '0')
                    ? ExpenseClaim::STATUS_PARTIAL
                    : ExpenseClaim::STATUS_APPROVED,
            ]);

            $this->auditLogger->log('expense_claim.settlement_reversed', $locked, null, ['reason' => $reason]);

            return $locked->fresh(['bankAccount', 'journalEntry', 'expenseClaim']);
        });
    }

    /**
     * Compute IRD-compliant VAT, TDS, deductibility flags, and claim totals for all line items.
     *
     * @param  array<int, array<string, mixed>>  $rawItems
     * @return array<string, mixed>
     */
    private function computeItems(
        string $claimType,
        string $claimDate,
        array $rawItems,
        ?string $directorFundSource,
    ): array {
        $taxableTotal = '0.00';
        $exemptTotal = '0.00';
        $inputVatTotal = '0.00';
        $claimableVatTotal = '0.00';
        $nonClaimableVatTotal = '0.00';
        $tdsTotal = '0.00';
        $grossTotal = '0.00';
        $netReimbursableTotal = '0.00';

        $lines = [];
        $allWarnings = [];
        $nonDeductibleTotal = '0.00';

        foreach ($rawItems as $row) {
            $expenseAccount = Account::findOrFail($row['expense_account_id']);
            if ($expenseAccount->sub_type === 'header' || ! in_array($expenseAccount->type, [Account::TYPE_EXPENSE, Account::TYPE_ASSET], true)) {
                throw new InvalidArgumentException("Account {$expenseAccount->code} ({$expenseAccount->name}) must be a postable expense or asset account.");
            }

            $isPersonal = (bool) ($row['is_personal_expense'] ?? false);
            if ($isPersonal) {
                $message = $claimType === ExpenseClaim::TYPE_DIRECTOR_PERSONAL_PAYMENT
                    ? 'Personal or domestic expenses cannot be recorded as Pvt. Ltd. company expenses under ITA 2058 Sec 21(1)(a) & Companies Act 2063 Sec 101. Use Director Remuneration or Dividend instead.'
                    : 'Personal or domestic expenses cannot be claimed as tax-free employee reimbursements under ITA 2058 Sec 8. Process taxable benefits via Payroll.';
                throw new InvalidArgumentException($message);
            }

            $expenseDate = (string) ($row['expense_date'] ?? $claimDate);
            $itemBs = BikramSambatCalendar::adToBs($expenseDate);

            $vendor = ! empty($row['vendor_id']) ? Vendor::findOrFail($row['vendor_id']) : null;
            $vendorName = trim((string) ($row['vendor_name'] ?? $vendor?->name ?? ''));
            if ($vendorName === '') {
                throw new InvalidArgumentException('Vendor / Payee name is required for every expense line.');
            }
            $vendorPan = trim((string) ($row['vendor_pan'] ?? $vendor?->pan_number ?? '')) ?: null;

            $invoiceType = (string) ($row['invoice_type'] ?? ExpenseClaimItem::INVOICE_PAN_BILL);
            $buyerPanMatches = array_key_exists('buyer_pan_matches_company', $row)
                ? (bool) $row['buyer_pan_matches_company']
                : true;
            $paymentMethod = (string) ($row['payment_method_by_claimant'] ?? 'bank_transfer');
            $cashException = ! empty($row['cash_exception_reason']) ? (string) $row['cash_exception_reason'] : null;

            $subtotal = Money::round((string) $row['subtotal_npr'], 2);
            if (Money::lte($subtotal, '0')) {
                throw new InvalidArgumentException('Expense subtotal must be greater than zero.');
            }

            $taxRate = ! empty($row['tax_rate_id']) ? TaxRate::findOrFail($row['tax_rate_id']) : null;
            $ratePercent = $taxRate ? (string) $taxRate->rate : '0.0000';
            $isVatTax = $taxRate && $taxRate->tax_type === 'vat_standard' && Money::gt($ratePercent, '0');

            if (in_array($invoiceType, [ExpenseClaimItem::INVOICE_PAN_BILL, ExpenseClaimItem::INVOICE_NO_BILL], true) && $isVatTax) {
                throw new InvalidArgumentException('13% VAT can only be applied on a Full Tax Invoice or Abbreviated Tax Invoice, not a PAN Bill or No-Bill voucher.');
            }

            $vatAmount = $isVatTax ? Money::percent($subtotal, $ratePercent, 2) : '0.00';

            $lineFlags = [];
            $isTaxDeductible = true;

            // VAT Act Sec 17 & Rules 17-18: Only Full Tax Invoice in Company's PAN/name allows Input VAT Credit
            $claimability = (string) ($row['vat_claimability'] ?? ($invoiceType === ExpenseClaimItem::INVOICE_FULL_TAX ? 'full' : 'none'));
            $ratio = $claimability === 'full' ? '1.0000' : ($claimability === 'partial' ? Money::normalize($row['claimable_ratio'] ?? 0, 4) : '0.0000');

            if ($invoiceType === ExpenseClaimItem::INVOICE_ABBREVIATED_TAX) {
                $claimability = 'none';
                $ratio = '0.0000';
                if (Money::gt($vatAmount, '0')) {
                    $lineFlags[] = [
                        'code' => 'ABBREVIATED_NO_ITC',
                        'severity' => 'info',
                        'message' => 'VAT Rules 2053 Rule 18: Input VAT on Abbreviated Tax Invoices is non-claimable and capitalized into expense.',
                    ];
                }
            } elseif ($invoiceType === ExpenseClaimItem::INVOICE_FULL_TAX && ! $buyerPanMatches) {
                $claimability = 'none';
                $ratio = '0.0000';
                $lineFlags[] = [
                    'code' => 'BUYER_PAN_MISMATCH',
                    'severity' => 'warning',
                    'message' => 'VAT Act Sec 17: Tax Invoice does not bear Company PAN/name — Input VAT credit disallowed and capitalized into expense.',
                ];
            } elseif ($invoiceType !== ExpenseClaimItem::INVOICE_FULL_TAX) {
                $claimability = 'none';
                $ratio = '0.0000';
            }

            if ($claimability === 'partial' && (Money::lte($ratio, '0', 4) || Money::gte($ratio, '1', 4))) {
                throw new InvalidArgumentException("Enter the claimable share of the VAT of {$vendorName}: more than 0% and less than 100%.");
            }

            $claimableVat = '0.00';
            $nonClaimableVat = $vatAmount;
            if (Money::gt($vatAmount, '0')) {
                if ($claimability === 'full') {
                    $claimableVat = $vatAmount;
                    $nonClaimableVat = '0.00';
                } elseif ($claimability === 'partial') {
                    $claimableVat = Money::round(bcmul($vatAmount, $ratio, 4), 2);
                    $nonClaimableVat = Money::sub($vatAmount, $claimableVat, 2);
                }
            }

            $grossAmount = Money::add($subtotal, $vatAmount, 2);

            if ($invoiceType === ExpenseClaimItem::INVOICE_ABBREVIATED_TAX && Money::gt($grossAmount, self::ABBREVIATED_INVOICE_LIMIT_NPR)) {
                $lineFlags[] = [
                    'code' => 'ABBREVIATED_OVER_10000',
                    'severity' => 'warning',
                    'message' => 'VAT Rules 2053 Rule 18: Abbreviated Tax Invoices are legally capped at NPR 10,000; obtain a Full Tax Invoice.',
                ];
            }

            // ITA 2058 Sec 21(1)(d2): Expenses > NPR 2,000 require Seller PAN (except exempt natural-person primary produce)
            if (Money::gt($grossAmount, self::PAN_INVOICE_LIMIT_NPR) && $vendorPan === null) {
                $isTaxDeductible = false;
                $lineFlags[] = [
                    'code' => 'MISSING_PAN_OVER_2000',
                    'severity' => 'error',
                    'message' => 'ITA 2058 Sec 21(1)(d2): Expense exceeds NPR 2,000 without Seller PAN — disallowed for income tax deduction.',
                ];
            }

            // ITA 2058 Sec 21(2): Cash payments above the limit of the fiscal year disallowed unless statutory exception applies
            $cashPaymentLimit = IncomeTaxRules::cashPaymentLimitOn($expenseDate);
            $cashPaymentLimitLabel = 'NPR '.number_format((float) $cashPaymentLimit);
            if ($paymentMethod === 'cash' && Money::gt($grossAmount, $cashPaymentLimit) && $cashException === null) {
                $isTaxDeductible = false;
                $lineFlags[] = [
                    'code' => 'CASH_OVER_25000',
                    'severity' => 'error',
                    'message' => "ITA 2058 Sec 21(2): Cash payment exceeds {$cashPaymentLimitLabel} without a banking channel or statutory exception — disallowed for tax deduction.",
                ];
            }

            if ($claimType === ExpenseClaim::TYPE_DIRECTOR_PERSONAL_PAYMENT && $directorFundSource === 'personal_cash' && Money::gt($grossAmount, $cashPaymentLimit)) {
                $lineFlags[] = [
                    'code' => 'DIRECTOR_CASH_SOURCE',
                    'severity' => 'warning',
                    'message' => "IRD Audit Risk: Director cash injection > {$cashPaymentLimitLabel} requires documented source-of-funds proof to avoid unexplained credit scrutiny.",
                ];
            }

            // Vendor TDS under ITA 2058 Sec 88 / 89
            $tdsCategory = ! empty($row['tds_category_id'])
                ? TdsCategory::findOrFail($row['tds_category_id'])
                : ($vendor?->default_tds_category_id ? TdsCategory::find($vendor->default_tds_category_id) : null);

            $tdsRate = '0.0000';
            $tdsAmount = '0.00';
            if ($tdsCategory && Money::gte($subtotal, (string) $tdsCategory->threshold_amount)) {
                $tdsRate = (string) $tdsCategory->rate;
                $tdsAmount = Money::percent($subtotal, $tdsRate, 2);

                if ($vendorPan === null) {
                    $lineFlags[] = [
                        'code' => 'TDS_VENDOR_PAN_MISSING',
                        'severity' => 'warning',
                        'message' => 'e-TDS Warning: Vendor PAN is needed to file e-TDS under the actual service provider.',
                    ];
                }
            }

            $netReimbursable = Money::sub($grossAmount, $tdsAmount, 2);

            if ($isVatTax) {
                $taxableTotal = Money::add($taxableTotal, $subtotal, 2);
            } else {
                $exemptTotal = Money::add($exemptTotal, $subtotal, 2);
            }

            $inputVatTotal = Money::add($inputVatTotal, $vatAmount, 2);
            $claimableVatTotal = Money::add($claimableVatTotal, $claimableVat, 2);
            $nonClaimableVatTotal = Money::add($nonClaimableVatTotal, $nonClaimableVat, 2);
            $tdsTotal = Money::add($tdsTotal, $tdsAmount, 2);
            $grossTotal = Money::add($grossTotal, $grossAmount, 2);
            $netReimbursableTotal = Money::add($netReimbursableTotal, $netReimbursable, 2);

            if (! $isTaxDeductible) {
                $nonDeductibleTotal = Money::add($nonDeductibleTotal, Money::add($subtotal, $nonClaimableVat, 2), 2);
            }

            foreach ($lineFlags as $flag) {
                $allWarnings[] = $flag;
            }

            $lines[] = [
                'expense_date' => $expenseDate,
                'bs_date' => $itemBs['formatted'],
                'vat_period' => $itemBs['vat_period'],
                'expense_account_id' => $expenseAccount->id,
                'vendor_id' => $vendor?->id,
                'vendor_name' => $vendorName,
                'vendor_pan' => $vendorPan,
                'vendor_invoice_no' => $row['vendor_invoice_no'] ?? null,
                'invoice_type' => $invoiceType,
                'buyer_pan_matches_company' => $buyerPanMatches,
                'payment_method_by_claimant' => $paymentMethod,
                'cash_exception_reason' => $cashException,
                'is_personal_expense' => false,
                'description' => $row['description'],
                'subtotal_npr' => Money::normalize($subtotal, 4),
                'tax_rate_id' => $taxRate?->id,
                'tax_rate_snapshot' => Money::normalize($ratePercent, 4),
                'vat_amount_npr' => Money::normalize($vatAmount, 4),
                'vat_claimability' => $claimability,
                'claimable_ratio_snapshot' => Money::normalize($ratio, 4),
                'claimable_vat_npr' => Money::normalize($claimableVat, 4),
                'non_claimable_vat_npr' => Money::normalize($nonClaimableVat, 4),
                'tds_category_id' => $tdsCategory?->id,
                'tds_rate_snapshot' => Money::normalize($tdsRate, 4),
                'tds_amount_npr' => Money::normalize($tdsAmount, 4),
                'gross_amount_npr' => Money::normalize($grossAmount, 4),
                'net_reimbursable_npr' => Money::normalize($netReimbursable, 4),
                'is_tax_deductible' => $isTaxDeductible,
                'ird_flags' => $lineFlags,
            ];
        }

        $hasWarnings = collect($allWarnings)->contains(fn (array $w) => in_array($w['severity'], ['warning', 'error'], true));

        return [
            'taxable_amount_npr' => Money::normalize($taxableTotal, 4),
            'exempt_amount_npr' => Money::normalize($exemptTotal, 4),
            'input_vat_total_npr' => Money::normalize($inputVatTotal, 4),
            'claimable_vat_amount_npr' => Money::normalize($claimableVatTotal, 4),
            'non_claimable_vat_amount_npr' => Money::normalize($nonClaimableVatTotal, 4),
            'tds_amount_npr' => Money::normalize($tdsTotal, 4),
            'gross_amount_npr' => Money::normalize($grossTotal, 4),
            'net_reimbursable_npr' => Money::normalize($netReimbursableTotal, 4),
            'has_ird_warnings' => $hasWarnings,
            'ird_compliance_summary' => [
                'non_deductible_add_back_npr' => $nonDeductibleTotal,
                'warning_count' => count($allWarnings),
                'flags' => array_values(array_unique(array_column($allWarnings, 'code'))),
            ],
            'lines' => $lines,
        ];
    }

    private function hasVatReturnImpact(ExpenseClaim $claim): bool
    {
        if (Money::gt((string) $claim->input_vat_total_npr, '0')) {
            return true;
        }

        return $claim->items->contains(
            fn (ExpenseClaimItem $item): bool => $item->invoice_type === ExpenseClaimItem::INVOICE_FULL_TAX
                || Money::gt((string) $item->vat_amount_npr, '0')
        );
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
