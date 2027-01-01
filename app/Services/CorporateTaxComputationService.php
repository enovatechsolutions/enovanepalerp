<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AdvanceTaxInstallment;
use App\Models\CorporateTaxComputation;
use App\Models\CreditNote;
use App\Models\ExpenseClaim;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Payment;
use App\Models\SalesInvoice;
use App\Models\TdsEntry;
use App\Support\BikramSambatCalendar;
use App\Support\IncomeTaxRules;
use App\Support\Money;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;

class CorporateTaxComputationService
{
    public function __construct(
        private readonly FinancialReportService $reportService,
        private readonly FixedAssetService $fixedAssetService,
        private readonly JournalPostingService $journalService,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Compute the full Nepal ITA 2058 Form D-03 Corporate Income Tax Computation & supporting schedules.
     *
     * @param  array<string, mixed>|null  $overrides
     * @return array<string, mixed>
     */
    public function compute(int $fiscalYearId, ?array $overrides = null): array
    {
        $fy = FiscalYear::findOrFail($fiscalYearId);
        $saved = CorporateTaxComputation::with('provisionJournalEntry:id,entry_number')
            ->where('fiscal_year_id', $fy->id)
            ->first();

        $from = $fy->start_date->toDateString();
        $to = $fy->end_date->toDateString();

        $corpRate = (string) ($overrides['corporate_tax_rate_percent'] ?? $saved?->corporate_tax_rate_percent ?? '25.0000');
        $itConcession = (string) ($overrides['it_export_concession_percent'] ?? $saved?->it_export_concession_percent ?? '0');
        $acceleratedDep = (bool) ($overrides['accelerated_depreciation_eligible'] ?? $saved?->accelerated_depreciation_eligible ?? false);
        $broughtForwardLoss = Money::round((string) ($overrides['brought_forward_loss_npr'] ?? $saved?->brought_forward_loss_npr ?? '0'), 2);
        $otherDisallowed = Money::round((string) ($overrides['other_disallowed_expenses_npr'] ?? $saved?->other_disallowed_expenses_npr ?? '0'), 2);
        $taxExemptIncome = Money::round((string) ($overrides['tax_exempt_income_npr'] ?? $saved?->tax_exempt_income_npr ?? '0'), 2);

        // 1. Accounting P&L (excluding any posted Income Tax Expense 5300 to obtain Profit Before Tax)
        $pnl = $this->reportService->profitAndLoss($from, $to);
        $glTaxExpense5300 = $this->glNetForCode('5300', $from, $to);
        $glAccDep5200 = $this->glNetExpenseForCode('5200', $from, $to);
        $glRepairs5210 = $this->glNetExpenseForCode('5210', $from, $to);
        $glDonations5230 = $this->glNetExpenseForCode('5230', $from, $to);
        $glPollutionRd5240 = $this->glNetExpenseForCode('5240', $from, $to);

        $accountingNetProfitBeforeTax = Money::add((string) $pnl['net_profit_npr'], $glTaxExpense5300, 2);

        // 2. Automated Sec 21 Non-Deductible Expense Detection
        $claims = ExpenseClaim::whereIn('status', [
            ExpenseClaim::STATUS_APPROVED,
            ExpenseClaim::STATUS_PARTIAL,
            ExpenseClaim::STATUS_SETTLED,
        ])->whereBetween('claim_date', [$from, $to])->get();

        $claimNonDeductibleAddBack = '0.00';
        foreach ($claims as $claim) {
            $summary = is_array($claim->ird_compliance_summary) ? $claim->ird_compliance_summary : [];
            $claimNonDeductibleAddBack = Money::add(
                $claimNonDeductibleAddBack,
                (string) ($summary['non_deductible_add_back_npr'] ?? '0.00'),
                2
            );
        }

        $cashPaymentLimit = IncomeTaxRules::cashPaymentLimit($fy->start_bs_year);
        $cashVendorOverLimit = Payment::with('bankAccount:id,is_cash')
            ->where('direction', Payment::DIRECTION_DISBURSEMENT)
            ->where('status', 'posted')
            ->whereBetween('payment_date', [$from, $to])
            ->get()
            ->filter(fn (Payment $p) => ($p->payment_method === 'cash' || ($p->bankAccount && $p->bankAccount->is_cash))
                && Money::gt((string) $p->base_net_cash_npr, $cashPaymentLimit))
            ->values();
        $cashVendorOverLimitTotal = Money::sum($cashVendorOverLimit->pluck('base_net_cash_npr')->all(), 2);

        $pollutionExpense = Money::round((string) ($overrides['pollution_control_expense_npr'] ?? $saved?->pollution_control_expense_npr ?? $glPollutionRd5240), 2);
        $rdExpense = Money::round((string) ($overrides['rd_expense_npr'] ?? $saved?->rd_expense_npr ?? '0'), 2);
        $donationActual = Money::round((string) ($overrides['donation_amount_npr'] ?? $saved?->donation_amount_npr ?? $glDonations5230), 2);

        // 3. Schedule 2 Pool Depreciation & Sec 16 (7%) Repairs
        $schedule2 = $this->fixedAssetService->computeSchedule2TaxDepreciation($fy->id, $acceleratedDep);
        $taxDepreciation = $schedule2['totals']['total_tax_depreciation_npr'];
        $allowableRepairs = $schedule2['totals']['total_allowable_repair_npr'];
        $balancingChargeIncome = $schedule2['totals']['total_balancing_charge_income_npr'];

        // Total Sec 21 Add-Backs (add back book depreciation, repairs/donations/pollution already expensed in P&L before applying statutory caps, plus Sec 21 disallowances)
        $totalAddBacks = Money::sum([
            $glAccDep5200,
            $glRepairs5210,
            $glDonations5230,
            $glPollutionRd5240,
            $claimNonDeductibleAddBack,
            $cashVendorOverLimitTotal,
            $otherDisallowed,
            $balancingChargeIncome,
        ], 2);

        $totalStatutoryDeductionsBeforeCaps = Money::sum([
            $taxExemptIncome,
            $taxDepreciation,
            $allowableRepairs,
        ], 2);

        $assessableIncomeBeforeCaps = Money::sub(
            Money::add($accountingNetProfitBeforeTax, $totalAddBacks, 2),
            $totalStatutoryDeductionsBeforeCaps,
            2
        );

        // Sec 17 (Pollution) + Sec 18 (R&D): capped at 50% of Adjusted Taxable Income
        $combinedSec17_18 = Money::add($pollutionExpense, $rdExpense, 2);
        $sec17_18Cap = Money::gt($assessableIncomeBeforeCaps, '0')
            ? Money::percent($assessableIncomeBeforeCaps, '50.00', 2)
            : '0.00';
        $allowableSec17_18 = Money::gt($combinedSec17_18, $sec17_18Cap) ? $sec17_18Cap : $combinedSec17_18;
        $excessSec17_18ToPoolD = Money::sub($combinedSec17_18, $allowableSec17_18, 2);

        // Adjusted Taxable Income (ATI) before Sec 12 Donation
        $adjustedTaxableIncome = Money::sub($assessableIncomeBeforeCaps, $allowableSec17_18, 2);

        // Sec 12 Donation Cap: lowest of actual donation, the fixed limit of the fiscal year, or 5% of positive ATI
        $donationFixedCap = IncomeTaxRules::donationCap($fy->start_bs_year);
        $donation5PctAti = Money::gt($adjustedTaxableIncome, '0')
            ? Money::percent($adjustedTaxableIncome, '5.00', 2)
            : '0.00';
        $donationCap = Money::gt($donation5PctAti, $donationFixedCap) ? $donationFixedCap : $donation5PctAti;
        $allowableDonation = Money::gt($donationActual, $donationCap) ? $donationCap : $donationActual;

        $incomeAfterDonation = Money::sub($adjustedTaxableIncome, $allowableDonation, 2);

        // Sec 20 Brought-Forward Business Loss (up to 7 years)
        $lossOffsetApplied = '0.00';
        if (Money::gt($incomeAfterDonation, '0') && Money::gt($broughtForwardLoss, '0')) {
            $lossOffsetApplied = Money::gt($broughtForwardLoss, $incomeAfterDonation)
                ? $incomeAfterDonation
                : $broughtForwardLoss;
        }
        $lossCarriedForward = Money::sub($broughtForwardLoss, $lossOffsetApplied, 2);
        $netTaxableIncome = Money::sub($incomeAfterDonation, $lossOffsetApplied, 2);
        if (Money::lt($netTaxableIncome, '0')) {
            $lossCarriedForward = Money::add($lossCarriedForward, ltrim($netTaxableIncome, '-'), 2);
            $netTaxableIncome = '0.00';
        }

        // 4. Corporate Tax Rate & Sec 11 IT Export Concession Split
        $exportSalesNpr = Money::sub(
            Money::sum(
                SalesInvoice::where('status', SalesInvoice::STATUS_POSTED)
                    ->where('supply_type', 'export_zero_rated')
                    ->whereBetween('invoice_date', [$from, $to])
                    ->pluck('base_zero_rated_amount')
                    ->all(),
                2
            ),
            Money::sum(
                CreditNote::where('status', 'posted')
                    ->whereRelation('salesInvoice', 'supply_type', 'export_zero_rated')
                    ->whereBetween('note_date', [$from, $to])
                    ->pluck('base_grand_total')
                    ->all(),
                2
            ),
            2
        );
        $totalRevenue = (string) $pnl['total_revenue_npr'];
        $exportShareRatio = (Money::gt($totalRevenue, '0') && Money::gt($exportSalesNpr, '0'))
            ? min(1.0, (float) bcdiv($exportSalesNpr, $totalRevenue, 6))
            : 0.0;

        $exportTaxableIncome = Money::gt($netTaxableIncome, '0')
            ? Money::round(bcmul($netTaxableIncome, (string) $exportShareRatio, 6), 2)
            : '0.00';
        $domesticTaxableIncome = Money::sub($netTaxableIncome, $exportTaxableIncome, 2);

        $effectiveExportRate = bcdiv(
            bcmul($corpRate, bcsub('100', $itConcession, 4), 6),
            '100',
            4
        );

        $domesticTax = Money::gt($domesticTaxableIncome, '0')
            ? Money::percent($domesticTaxableIncome, $corpRate, 2)
            : '0.00';
        $exportTax = Money::gt($exportTaxableIncome, '0')
            ? Money::percent($exportTaxableIncome, $effectiveExportRate, 2)
            : '0.00';
        $totalTaxLiability = Money::add($domesticTax, $exportTax, 2);

        // 5. Tax Credits: Sec 94 Advance Tax (1250) + Verified TDS Receivable (1210)
        $advanceTaxPaid = Money::sum(
            AdvanceTaxInstallment::where('fiscal_year_id', $fy->id)
                ->where('status', 'paid')
                ->pluck('paid_amount_npr')
                ->all(),
            2
        );

        $tdsReceivableVerified = Money::sum(
            TdsEntry::where('direction', 'receivable')
                ->where('status', 'verified')
                ->whereBetween('transaction_date', [$from, $to])
                ->pluck('tds_amount_npr')
                ->all(),
            2
        );
        $tdsReceivablePending = Money::sum(
            TdsEntry::where('direction', 'receivable')
                ->where('status', 'pending')
                ->whereBetween('transaction_date', [$from, $to])
                ->pluck('tds_amount_npr')
                ->all(),
            2
        );

        $totalTaxCredits = Money::add($advanceTaxPaid, $tdsReceivableVerified, 2);
        $netTaxPayableOrRefund = Money::sub($totalTaxLiability, $totalTaxCredits, 2);
        $netTaxPayable = Money::gt($netTaxPayableOrRefund, '0') ? $netTaxPayableOrRefund : '0.00';
        $excessCreditRefundable = Money::lt($netTaxPayableOrRefund, '0') ? ltrim($netTaxPayableOrRefund, '-') : '0.00';

        // Section 96 D-03 statutory filing deadline (Ashwin end = 3 months from FY end)
        $endBsYear = $fy->start_bs_year + 1;
        $ashwinLastDay = BikramSambatCalendar::daysInMonth($endBsYear, 6);
        $d03DueAd = BikramSambatCalendar::bsToAd($endBsYear, 6, $ashwinLastDay);
        $d03DueBs = sprintf('%04d-06-%02d', $endBsYear, $ashwinLastDay);
        $poushLastDay = BikramSambatCalendar::daysInMonth($endBsYear, 9);
        $sec98ExtAd = BikramSambatCalendar::bsToAd($endBsYear, 9, $poushLastDay);
        $sec98ExtBs = sprintf('%04d-09-%02d', $endBsYear, $poushLastDay);

        return [
            'fiscal_year' => $fy,
            'saved_record' => $saved,
            'filing_deadlines' => [
                'form_type' => 'Form D-03 (Corporate Self-Assessment Return)',
                'sec96_due_bs' => $d03DueBs,
                'sec96_due_ad' => $d03DueAd,
                'sec98_extended_bs' => $sec98ExtBs,
                'sec98_extended_ad' => $sec98ExtAd,
            ],
            'statutory_limits' => [
                'sec12_donation_fixed_cap_npr' => $donationFixedCap,
                'sec21_cash_payment_limit_npr' => $cashPaymentLimit,
            ],
            'accounting_summary' => [
                'total_revenue_npr' => $totalRevenue,
                'export_revenue_npr' => $exportSalesNpr,
                'export_share_percent' => round($exportShareRatio * 100, 2),
                'total_expense_npr' => (string) $pnl['total_expense_npr'],
                'gl_income_tax_provision_5300_npr' => $glTaxExpense5300,
                'accounting_net_profit_before_tax_npr' => $accountingNetProfitBeforeTax,
            ],
            'add_backs' => [
                'accounting_depreciation_5200_npr' => $glAccDep5200,
                'gl_repairs_5210_added_back_npr' => $glRepairs5210,
                'gl_donations_5230_added_back_npr' => $glDonations5230,
                'gl_pollution_rd_5240_added_back_npr' => $glPollutionRd5240,
                'sec21_reimbursement_disallowed_npr' => $claimNonDeductibleAddBack,
                'sec21_cash_vendor_payments_over_25k_npr' => $cashVendorOverLimitTotal,
                'other_disallowed_expenses_npr' => $otherDisallowed,
                'balancing_charge_income_npr' => $balancingChargeIncome,
                'total_add_backs_npr' => $totalAddBacks,
            ],
            'deductions' => [
                'tax_exempt_income_npr' => $taxExemptIncome,
                'schedule2_tax_depreciation_npr' => $taxDepreciation,
                'sec16_allowable_repairs_npr' => $allowableRepairs,
                'sec16_excess_repair_capitalized_npr' => $schedule2['totals']['total_excess_repair_capitalized_npr'],
                'assessable_income_before_caps_npr' => $assessableIncomeBeforeCaps,
                'sec17_pollution_actual_npr' => $pollutionExpense,
                'sec18_rd_actual_npr' => $rdExpense,
                'sec17_18_actual_npr' => $combinedSec17_18,
                'sec17_18_50pct_cap_npr' => $sec17_18Cap,
                'sec17_18_allowable_npr' => $allowableSec17_18,
                'sec17_18_excess_to_pool_d_npr' => $excessSec17_18ToPoolD,
                'adjusted_taxable_income_npr' => $adjustedTaxableIncome,
                'sec12_donation_actual_npr' => $donationActual,
                'sec12_donation_cap_npr' => $donationCap,
                'sec12_donation_allowable_npr' => $allowableDonation,
                'sec20_brought_forward_loss_npr' => $broughtForwardLoss,
                'sec20_loss_offset_applied_npr' => $lossOffsetApplied,
                'sec20_loss_carried_forward_npr' => $lossCarriedForward,
            ],
            'tax_calculation' => [
                'net_taxable_income_npr' => $netTaxableIncome,
                'corporate_tax_rate_percent' => Money::round($corpRate, 2),
                'it_export_concession_percent' => Money::round($itConcession, 2),
                'it_export_concession_allowed_percent' => Money::round(IncomeTaxRules::itExportConcessionPercent($fy->start_bs_year), 2),
                'effective_export_tax_rate_percent' => Money::round($effectiveExportRate, 2),
                'domestic_taxable_income_npr' => $domesticTaxableIncome,
                'export_taxable_income_npr' => $exportTaxableIncome,
                'domestic_tax_npr' => $domesticTax,
                'export_tax_npr' => $exportTax,
                'total_tax_liability_npr' => $totalTaxLiability,
            ],
            'tax_credits' => [
                'sec94_advance_tax_paid_npr' => $advanceTaxPaid,
                'tds_receivable_verified_npr' => $tdsReceivableVerified,
                'tds_receivable_pending_npr' => $tdsReceivablePending,
                'total_tax_credits_npr' => $totalTaxCredits,
                'net_tax_payable_npr' => $netTaxPayable,
                'excess_credit_refundable_npr' => $excessCreditRefundable,
            ],
            'schedule_2_pools' => $schedule2['pools'],
            'cash_disbursements_over_25k' => $cashVendorOverLimit->map(fn (Payment $p) => [
                'payment_number' => $p->payment_number,
                'payment_date' => $p->payment_date->toDateString(),
                'bs_date' => $p->bs_date,
                'amount_npr' => Money::round((string) $p->base_net_cash_npr, 2),
            ])->values()->all(),
        ];
    }

    /**
     * Save D-03 computation parameters, optionally finalize, and optionally post the year-end tax provision journal.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveComputation(
        int $fiscalYearId,
        array $data,
        bool $finalize = false,
        bool $postProvisionJe = false,
        ?string $provisionDate = null,
    ): CorporateTaxComputation {
        return DB::transaction(function () use ($fiscalYearId, $data, $finalize, $postProvisionJe, $provisionDate) {
            $fy = FiscalYear::findOrFail($fiscalYearId);
            $existing = CorporateTaxComputation::lockForUpdate()->where('fiscal_year_id', $fy->id)->first();
            if ($existing?->provisionJournalEntry?->status === JournalEntry::STATUS_REVERSED) {
                $existing->reopen();
            }
            if ($existing && $existing->status === CorporateTaxComputation::STATUS_FINALIZED && $finalize) {
                throw new LogicException("D-03 Tax Computation for FY {$fy->code} is already finalized.");
            }
            if ($existing?->provision_journal_entry_id) {
                throw new LogicException("The tax of these figures is posted as {$existing->provisionJournalEntry->entry_number}. Reverse that entry on the Journals page before changing them.");
            }

            $snapshot = $this->compute($fy->id, $data);

            $record = CorporateTaxComputation::updateOrCreate(
                ['fiscal_year_id' => $fy->id],
                [
                    'corporate_tax_rate_percent' => $data['corporate_tax_rate_percent'] ?? '25.0000',
                    'it_export_concession_percent' => $data['it_export_concession_percent'] ?? '0',
                    'accelerated_depreciation_eligible' => (bool) ($data['accelerated_depreciation_eligible'] ?? false),
                    'brought_forward_loss_npr' => $data['brought_forward_loss_npr'] ?? '0',
                    'other_disallowed_expenses_npr' => $data['other_disallowed_expenses_npr'] ?? '0',
                    'tax_exempt_income_npr' => $data['tax_exempt_income_npr'] ?? '0',
                    'pollution_control_expense_npr' => $data['pollution_control_expense_npr'] ?? '0',
                    'rd_expense_npr' => $data['rd_expense_npr'] ?? '0',
                    'donation_amount_npr' => $data['donation_amount_npr'] ?? '0',
                    'computation_snapshot' => $snapshot,
                    'status' => $finalize ? CorporateTaxComputation::STATUS_FINALIZED : ($existing?->status ?? CorporateTaxComputation::STATUS_DRAFT),
                    'finalized_at' => $finalize ? now() : $existing?->finalized_at,
                    'finalized_by' => $finalize ? Auth::id() : $existing?->finalized_by,
                    'notes' => $data['notes'] ?? null,
                ]
            );

            if ($postProvisionJe && ! $record->provision_journal_entry_id) {
                $taxLiability = $snapshot['tax_calculation']['total_tax_liability_npr'];
                if (Money::gt($taxLiability, '0')) {
                    $taxExpAccId = Account::where('code', '5300')->value('id')
                        ?? throw new LogicException('Account 5300 (Income Tax Expense) is missing.');
                    $taxProvAccId = Account::where('code', '2410')->value('id')
                        ?? throw new LogicException('Account 2410 (Provision for Income Tax Payable) is missing.');

                    $jeDate = $provisionDate ?? $fy->end_date->toDateString();
                    $je = $this->journalService->createAndPost(
                        entryDate: $jeDate,
                        description: "Corporate Income Tax Provision (Form D-03) — FY {$fy->code}",
                        lines: [
                            [
                                'account_id' => $taxExpAccId,
                                'description' => "Current Income Tax Expense — FY {$fy->code}",
                                'debit_npr' => $taxLiability,
                                'credit_npr' => '0',
                            ],
                            [
                                'account_id' => $taxProvAccId,
                                'description' => "Provision for Income Tax Payable (D-03) — FY {$fy->code}",
                                'debit_npr' => '0',
                                'credit_npr' => $taxLiability,
                            ],
                        ],
                        sourceType: CorporateTaxComputation::class,
                        sourceId: $record->id,
                    );

                    $record->update(['provision_journal_entry_id' => $je->id]);
                }
            }

            $this->auditLogger->log($finalize ? 'tax_computation.finalized' : 'tax_computation.saved', $record, null, [
                'fiscal_year' => $fy->code,
                'total_tax_liability_npr' => $snapshot['tax_calculation']['total_tax_liability_npr'],
                'net_tax_payable_npr' => $snapshot['tax_credits']['net_tax_payable_npr'],
            ]);

            return $record->fresh(['fiscalYear', 'provisionJournalEntry:id,entry_number']);
        });
    }

    private function glNetExpenseForCode(string $accountCode, string $from, string $to): string
    {
        $net = $this->glNetForCode($accountCode, $from, $to);

        return Money::gt($net, '0') ? $net : '0.00';
    }

    /**
     * Debit less credit. Negative when an expense of an earlier year was reversed in this one.
     */
    private function glNetForCode(string $accountCode, string $from, string $to): string
    {
        $accountId = Account::where('code', $accountCode)->value('id');
        if (! $accountId) {
            return '0.00';
        }

        $row = JournalEntryLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entry_lines.account_id', $accountId)
            ->whereIn('journal_entries.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
            ->whereBetween('journal_entries.entry_date', [$from, $to])
            ->selectRaw('COALESCE(SUM(debit_npr), 0) as debits, COALESCE(SUM(credit_npr), 0) as credits')
            ->first();

        return Money::sub(
            Money::round((string) ($row->debits ?? '0'), 2),
            Money::round((string) ($row->credits ?? '0'), 2),
            2
        );
    }
}
