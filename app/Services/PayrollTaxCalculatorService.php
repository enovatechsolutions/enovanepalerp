<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeTaxDeclaration;
use App\Models\EmploymentContract;
use App\Models\FinalSettlement;
use App\Models\FiscalPeriod;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\PayrollStatutoryConfig;
use App\Models\PayrollTaxSlab;
use App\Support\IncomeTaxRules;
use App\Support\Money;
use LogicException;

class PayrollTaxCalculatorService
{
    /**
     * Calculate this month's share of the Nepal employment income tax for the fiscal year using
     * FY-configured slabs (never hardcoded), accounting for other-employer income, SSF 1% SST
     * waiver, retirement/insurance deductions, and female tax rebate.
     *
     * Income for the year is what has been paid so far, plus this month, plus the regular pay of
     * the months still to come. The tax on it, less tax already withheld, is spread over the months
     * left, so one-off pay such as festival allowance or overtime is counted once and any change in
     * pay corrects itself by the last month.
     *
     * @param  string  $monthlyGrossNpr  everything paid this month
     * @param  string  $regularMonthlyGrossNpr  the part of it that repeats in the coming months
     * @return array{
     *     monthly_tax_npr: string,
     *     annualized_enova_income_npr: string,
     *     other_employer_income_npr: string,
     *     annualized_taxable_income_npr: string,
     *     snapshot: array<string, mixed>
     * }
     */
    public function calculateMonthlyTax(
        Employee $employee,
        EmploymentContract $contract,
        FiscalPeriod $period,
        string $monthlyGrossNpr,
        string $regularMonthlyGrossNpr,
        string $monthlyEmployeeSsfOrPfNpr = '0.00',
        ?EmployeeTaxDeclaration $declaration = null,
    ): array {
        $basis = $this->taxBasis($employee, $contract, $period, $monthlyEmployeeSsfOrPfNpr, $declaration);

        return $this->taxForMonth($basis, $monthlyGrossNpr, $regularMonthlyGrossNpr);
    }

    /**
     * Solve for the exact gross monthly salary needed when the employer bears
     * employee salary tax (Nepal Income Tax Act gross-up rule).
     *
     * @param  string  $targetNetNpr  net pay promised for this month
     * @param  string  $regularTargetNetNpr  the part of it that repeats in the coming months
     * @return array{
     *     gross_salary_npr: string,
     *     monthly_tax_npr: string,
     *     annualized_enova_income_npr: string,
     *     other_employer_income_npr: string,
     *     annualized_taxable_income_npr: string,
     *     snapshot: array<string, mixed>
     * }
     */
    public function grossUpForTargetNet(
        Employee $employee,
        EmploymentContract $contract,
        FiscalPeriod $period,
        string $targetNetNpr,
        string $regularTargetNetNpr,
        string $monthlyEmployeeSsfOrPfNpr = '0.00',
        ?EmployeeTaxDeclaration $declaration = null,
    ): array {
        $basis = $this->taxBasis($employee, $contract, $period, $monthlyEmployeeSsfOrPfNpr, $declaration);

        return $this->grossUp($basis, $targetNetNpr, $regularTargetNetNpr);
    }

    /**
     * Calculate the tax on benefits paid when employment ends. They are employment income of the
     * year (ITA Sec 8(2)), so they are taxed on top of this year's payroll, with no pay to come.
     *
     * @param  string  $employedUntil  last day of employment
     * @param  string  $regularMonthlyGrossNpr  monthly pay, used for contract months without approved payroll
     * @return array{
     *     gross_salary_npr: string,
     *     monthly_tax_npr: string,
     *     annualized_enova_income_npr: string,
     *     other_employer_income_npr: string,
     *     annualized_taxable_income_npr: string,
     *     snapshot: array<string, mixed>
     * }
     */
    public function calculateSettlementTax(
        Employee $employee,
        EmploymentContract $contract,
        FiscalPeriod $period,
        string $employedUntil,
        string $benefitsNpr,
        string $regularMonthlyGrossNpr,
        string $monthlyEmployeeSsfOrPfNpr = '0.00',
        ?EmployeeTaxDeclaration $declaration = null,
    ): array {
        $basis = $this->taxBasis($employee, $contract, $period, $monthlyEmployeeSsfOrPfNpr, $declaration, $employedUntil);
        $basis['retirement_this_month_npr'] = '0.00';

        if ($contract->employer_bears_tax) {
            return $this->grossUp($basis, $benefitsNpr, Money::add($regularMonthlyGrossNpr, $monthlyEmployeeSsfOrPfNpr, 2));
        }

        return ['gross_salary_npr' => $benefitsNpr, ...$this->taxForMonth($basis, $benefitsNpr, $regularMonthlyGrossNpr)];
    }

    /**
     * @param  array<string, mixed>  $basis
     * @return array<string, mixed>
     */
    private function grossUp(array $basis, string $targetNetNpr, string $regularTargetNetNpr): array
    {
        $targetNet = Money::round($targetNetNpr, 2);

        [$finalGross, $finalCalc] = $this->solveGross($basis, Money::round($regularTargetNetNpr, 2));
        if (! Money::eq($targetNet, $regularTargetNetNpr)) {
            [$finalGross, $finalCalc] = $this->solveGross($basis, $targetNet, $finalGross);
        }

        $finalCalc['snapshot']['employer_bears_tax'] = true;
        $finalCalc['snapshot']['target_net_npr'] = $targetNet;
        $finalCalc['snapshot']['grossed_up_salary_npr'] = $finalGross;

        return [
            'gross_salary_npr' => $finalGross,
            'monthly_tax_npr' => $finalCalc['monthly_tax_npr'],
            'annualized_enova_income_npr' => $finalCalc['annualized_enova_income_npr'],
            'other_employer_income_npr' => $finalCalc['other_employer_income_npr'],
            'annualized_taxable_income_npr' => $finalCalc['annualized_taxable_income_npr'],
            'snapshot' => $finalCalc['snapshot'],
        ];
    }

    /**
     * Find the gross pay whose net equals the target.
     *
     * @param  array<string, mixed>  $basis
     * @param  ?string  $regularMonthlyGrossNpr  gross pay of the coming months; the solved gross repeats when null
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function solveGross(array $basis, string $targetNet, ?string $regularMonthlyGrossNpr = null): array
    {
        $empRet = $basis['retirement_this_month_npr'];
        $low = max(0, (int) Money::mul(Money::add($targetNet, $empRet, 2), '100', 0));
        $high = max(100, $low * 2 + 10000);

        $computeNet = function (int $grossPaisa) use ($basis, $empRet, $regularMonthlyGrossNpr): array {
            $gross = Money::div((string) $grossPaisa, '100', 2);
            $calc = $this->taxForMonth($basis, $gross, $regularMonthlyGrossNpr ?? $gross);
            $net = Money::sub(Money::sub($gross, $empRet, 2), $calc['monthly_tax_npr'], 2);

            return [$gross, $calc, (int) Money::mul($net, '100', 0)];
        };

        $targetNetPaisa = (int) Money::mul($targetNet, '100', 0);

        // Ensure upper bound covers target net even at max marginal bracket
        while ($high < 500000000) {
            [, , $highNetPaisa] = $computeNet($high);
            if ($highNetPaisa >= $targetNetPaisa) {
                break;
            }
            $high *= 2;
        }

        while ($low < $high) {
            $mid = intdiv($low + $high, 2);
            [, , $midNetPaisa] = $computeNet($mid);
            if ($midNetPaisa < $targetNetPaisa) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }

        $best = null;
        for ($candidate = max(0, $low - 2); $candidate <= $low + 2; $candidate++) {
            [$gross, $calc, $netPaisa] = $computeNet($candidate);
            if ($netPaisa === $targetNetPaisa) {
                $best = [$gross, $calc];
                break;
            }
            if ($best === null && $netPaisa >= $targetNetPaisa) {
                $best = [$gross, $calc];
            }
        }

        if ($best === null) {
            [$gross, $calc] = $computeNet($low);
            $best = [$gross, $calc];
        }

        return $best;
    }

    /**
     * Collect everything about the employee's fiscal year that does not depend on this month's gross pay.
     *
     * @return array<string, mixed>
     */
    private function taxBasis(
        Employee $employee,
        EmploymentContract $contract,
        FiscalPeriod $period,
        string $monthlyEmployeeSsfOrPfNpr,
        ?EmployeeTaxDeclaration $declaration,
        ?string $employedUntil = null,
    ): array {
        $fiscalYear = $period->fiscalYear;
        $slabs = PayrollTaxSlab::where('fiscal_year_id', $fiscalYear->id)
            ->where('is_active', true)
            ->orderBy('slab_order')
            ->get();

        if ($slabs->isEmpty()) {
            throw new LogicException("No active payroll tax slabs are set up for FY {$fiscalYear->code}. Add the slabs of that year before you run payroll.");
        }

        $config = PayrollStatutoryConfig::where('fiscal_year_id', $fiscalYear->id)
            ->where('is_active', true)
            ->first();

        $otherIncome = $declaration ? Money::round($declaration->other_employer_annual_income_npr, 2) : '0.00';

        // Female tax rebate applies only when earning solely from employment (no other business/mixed assumption)
        $claimFemaleRebate = $declaration
            ? $declaration->claim_female_rebate
            : ($employee->gender === 'female' && Money::isZero($otherIncome));

        if ($claimFemaleRebate && $config === null) {
            throw new LogicException("No active tax rebate rate is set up for FY {$fiscalYear->code}, so the salary tax of {$employee->full_name} cannot be calculated.");
        }

        return [
            'fiscal_year' => $fiscalYear->code,
            'slabs' => $slabs,
            'ssf_exempt_from_sst' => $contract->apply_ssf || $employee->ssf_registration_status === 'enrolled_enova' || $employee->ssf_enrolled_other_employer,
            'rebate_percent' => $claimFemaleRebate ? (string) $config->female_tax_rebate_percent : '0',
            'other_income_npr' => $otherIncome,
            'declared_retirement_npr' => $declaration ? Money::round($declaration->approved_retirement_deduction_npr, 2) : '0.00',
            'life_insurance_npr' => $declaration ? Money::round($declaration->life_insurance_deduction_npr, 2) : '0.00',
            'monthly_retirement_npr' => Money::round($monthlyEmployeeSsfOrPfNpr, 2),
            'retirement_this_month_npr' => Money::round($monthlyEmployeeSsfOrPfNpr, 2),
            ...$this->yearToDate($employee, $contract, $period, $employedUntil ?? $contract->end_date?->toDateString()),
        ];
    }

    /**
     * Approved payroll and final settlements of the fiscal year so far, and how many months of the
     * contract they leave open.
     *
     * Months before this one that have no approved payroll (the company started using payroll
     * part-way through the year, or the run is still a draft) are counted as unrecorded.
     *
     * @return array{
     *     ytd_gross_npr: string,
     *     ytd_retirement_npr: string,
     *     ytd_tax_npr: string,
     *     ytd_sst_npr: string,
     *     employed_months: int,
     *     unrecorded_months: int,
     *     remaining_months: int
     * }
     */
    private function yearToDate(Employee $employee, EmploymentContract $contract, FiscalPeriod $period, ?string $employedUntil): array
    {
        $items = PayrollItem::with('payrollRun:id,fiscal_period_id')
            ->where('employee_id', $employee->id)
            ->whereHas('payrollRun', fn ($q) => $q->where('fiscal_year_id', $period->fiscal_year_id)->whereIn('status', [
                PayrollRun::STATUS_APPROVED,
                PayrollRun::STATUS_PARTIALLY_PAID,
                PayrollRun::STATUS_PAID,
            ]))
            ->get();
        $recordedPeriodIds = $items->pluck('payrollRun.fiscal_period_id')->unique()->reject(fn (int $id) => $id === $period->id);

        $settlements = FinalSettlement::where('employee_id', $employee->id)
            ->whereBetween('settlement_date', [$period->fiscalYear->start_date->toDateString(), $period->fiscalYear->end_date->toDateString()])
            ->get();

        $openPeriods = FiscalPeriod::where('fiscal_year_id', $period->fiscal_year_id)
            ->where('end_date', '>=', $contract->start_date->toDateString())
            ->when($employedUntil, fn ($q) => $q->where('start_date', '<=', $employedUntil))
            ->whereKeyNot($period->id)
            ->whereKeyNot($recordedPeriodIds->all())
            ->get();

        $isEmployedThisMonth = $employedUntil === null || $period->start_date->toDateString() <= $employedUntil;

        return [
            'ytd_gross_npr' => Money::sum([
                ...$items->pluck('gross_salary_npr'),
                ...$settlements->map(fn (FinalSettlement $settlement) => $settlement->grossBenefitsNpr()),
            ], 2),
            'ytd_retirement_npr' => Money::sum($items->flatMap(fn (PayrollItem $item) => [$item->employee_ssf_npr, $item->employee_pf_npr])->all(), 2),
            'ytd_tax_npr' => Money::sum([...$items->pluck('income_tax_tds_npr'), ...$settlements->pluck('benefits_tax_npr')], 2),
            'ytd_sst_npr' => Money::sum(
                collect([...$items, ...$settlements])->map(fn (PayrollItem|FinalSettlement $paid) => $paid->salaryTaxSplit()['sst_tax_npr'])->all(),
                2
            ),
            'employed_months' => $recordedPeriodIds->count() + $openPeriods->count() + ($isEmployedThisMonth ? 1 : 0),
            'unrecorded_months' => $openPeriods->where('start_date', '<', $period->start_date)->count(),
            'remaining_months' => $openPeriods->where('start_date', '>', $period->start_date)->count() + 1,
        ];
    }

    /**
     * @param  array<string, mixed>  $basis
     * @return array{
     *     monthly_tax_npr: string,
     *     annualized_enova_income_npr: string,
     *     other_employer_income_npr: string,
     *     annualized_taxable_income_npr: string,
     *     snapshot: array<string, mixed>
     * }
     */
    private function taxForMonth(array $basis, string $monthlyGrossNpr, string $regularMonthlyGrossNpr): array
    {
        $unrecordedMonths = $basis['unrecorded_months'];
        $remainingMonths = $basis['remaining_months'];
        $assumedMonths = $unrecordedMonths + $remainingMonths - 1;

        $annualGross = Money::sum([
            $basis['ytd_gross_npr'],
            $monthlyGrossNpr,
            Money::mul($regularMonthlyGrossNpr, (string) $assumedMonths, 4),
        ], 2);
        $annualRetirement = Money::sum([
            $basis['ytd_retirement_npr'],
            $basis['retirement_this_month_npr'],
            Money::mul($basis['monthly_retirement_npr'], (string) $assumedMonths, 4),
        ], 2);
        $annual = $this->annualTax($basis, $annualGross, $annualRetirement);

        $taxCovered = $basis['ytd_tax_npr'];
        $sstCovered = $basis['ytd_sst_npr'];
        if ($unrecordedMonths > 0) {
            // Tax on the regular pay of unrecorded months is taken as withheld outside this payroll
            $monthsInYear = $basis['employed_months'];
            $regularYear = $this->annualTax(
                $basis,
                Money::round(Money::mul($regularMonthlyGrossNpr, (string) $monthsInYear, 4), 2),
                Money::round(Money::mul($basis['monthly_retirement_npr'], (string) $monthsInYear, 4), 2),
            );
            $unrecordedShare = fn (string $tax): string => Money::div(Money::mul($tax, (string) $unrecordedMonths, 4), (string) $monthsInYear, 4);
            $taxCovered = Money::add($taxCovered, $unrecordedShare($regularYear['tax_npr']), 4);
            $sstCovered = Money::add($sstCovered, $unrecordedShare($regularYear['sst_npr']), 4);
        }

        // Tax can only be withheld from what is being paid
        $monthlyTax = $this->lowest([
            $this->spreadOverRemainingMonths($annual['tax_npr'], $taxCovered, $remainingMonths),
            Money::sub($monthlyGrossNpr, $basis['retirement_this_month_npr'], 2),
        ]);
        $monthlySst = $this->spreadOverRemainingMonths($annual['sst_npr'], $sstCovered, $remainingMonths);
        if (Money::gt($monthlySst, $monthlyTax)) {
            $monthlySst = $monthlyTax;
        }

        return [
            'monthly_tax_npr' => $monthlyTax,
            'annualized_enova_income_npr' => $annualGross,
            'other_employer_income_npr' => $basis['other_income_npr'],
            'annualized_taxable_income_npr' => $annual['taxable_income_npr'],
            'snapshot' => [
                'fiscal_year' => $basis['fiscal_year'],
                'ssf_sst_waiver_applied' => $basis['ssf_exempt_from_sst'],
                'year_to_date_gross_npr' => $basis['ytd_gross_npr'],
                'year_to_date_tax_npr' => $basis['ytd_tax_npr'],
                'unrecorded_months' => $unrecordedMonths,
                'remaining_months' => $remainingMonths,
                'annual_enova_gross_npr' => $annualGross,
                'other_employer_income_npr' => $basis['other_income_npr'],
                'retirement_deduction_npr' => $annual['retirement_deduction_npr'],
                'insurance_deduction_npr' => $annual['insurance_deduction_npr'],
                'allowable_deductions_npr' => Money::add($annual['retirement_deduction_npr'], $annual['insurance_deduction_npr'], 2),
                'combined_taxable_income_npr' => $annual['taxable_income_npr'],
                'combined_annual_tax_npr' => $annual['combined_tax_npr'],
                'other_employer_baseline_tax_npr' => $annual['other_employer_tax_npr'],
                'female_rebate_npr' => $annual['rebate_npr'],
                'enova_annual_tax_npr' => $annual['tax_npr'],
                'monthly_tax_npr' => $monthlyTax,
                'monthly_sst_npr' => $monthlySst,
                'slab_breakdown' => $annual['breakdown'],
            ],
        ];
    }

    private function spreadOverRemainingMonths(string $annualTax, string $taxCovered, int $remainingMonths): string
    {
        $due = Money::sub($annualTax, $taxCovered, 4);

        return Money::gt($due, '0', 4)
            ? Money::round(Money::div($due, (string) $remainingMonths, 4), 2)
            : '0.00';
    }

    /**
     * Tax for a whole year of pay from this employer, on top of the income declared from other employers.
     *
     * @param  array<string, mixed>  $basis
     * @return array<string, mixed>
     */
    private function annualTax(array $basis, string $annualGross, string $annualRetirement): array
    {
        $otherIncome = $basis['other_income_npr'];
        $combinedGross = Money::add($annualGross, $otherIncome, 2);

        // Retirement fund deduction: lowest of actual contributions, one third of income, and the fixed limit
        $retirementDeduction = $this->lowest([
            Money::add($annualRetirement, $basis['declared_retirement_npr'], 2),
            Money::round(Money::div($combinedGross, '3', 4), 2),
            IncomeTaxRules::RETIREMENT_DEDUCTION_CAP_NPR,
        ]);
        $insuranceDeduction = $this->lowest([$basis['life_insurance_npr'], IncomeTaxRules::LIFE_INSURANCE_DEDUCTION_CAP_NPR]);

        $taxableIncome = Money::sub($combinedGross, Money::add($retirementDeduction, $insuranceDeduction, 2), 2);
        if (Money::lt($taxableIncome, '0')) {
            $taxableIncome = '0.00';
        }

        $combined = $this->evaluateSlabs($taxableIncome, $basis['slabs'], $basis['ssf_exempt_from_sst']);
        $otherOnly = $this->evaluateSlabs($otherIncome, $basis['slabs'], $basis['ssf_exempt_from_sst']);

        $tax = Money::sub($combined['total_tax'], $otherOnly['total_tax'], 2);
        $sst = Money::sub($combined['sst_tax'], $otherOnly['sst_tax'], 2);
        $tax = Money::lt($tax, '0') ? '0.00' : $tax;
        $sst = Money::lt($sst, '0') ? '0.00' : $sst;

        $rebate = Money::percent($tax, $basis['rebate_percent'], 2);

        return [
            'taxable_income_npr' => $taxableIncome,
            'retirement_deduction_npr' => $retirementDeduction,
            'insurance_deduction_npr' => $insuranceDeduction,
            'combined_tax_npr' => $combined['total_tax'],
            'other_employer_tax_npr' => $otherOnly['total_tax'],
            'rebate_npr' => $rebate,
            'tax_npr' => Money::sub($tax, $rebate, 2),
            'sst_npr' => Money::sub($sst, Money::percent($sst, $basis['rebate_percent'], 2), 2),
            'breakdown' => $combined['breakdown'],
        ];
    }

    /**
     * @param  non-empty-array<int, string>  $amounts
     */
    private function lowest(array $amounts): string
    {
        return array_reduce($amounts, fn (?string $lowest, string $amount) => $lowest === null || Money::lt($amount, $lowest) ? $amount : $lowest);
    }

    /**
     * @param  iterable<PayrollTaxSlab>  $slabs
     * @return array{total_tax: string, sst_tax: string, breakdown: array<int, array<string, mixed>>}
     */
    private function evaluateSlabs(string $taxableIncome, iterable $slabs, bool $ssfExemptFromSst): array
    {
        $totalTax = '0.00';
        $sstTax = '0.00';
        $breakdown = [];

        foreach ($slabs as $slab) {
            $min = Money::round($slab->min_amount, 2);
            $max = $slab->max_amount !== null ? Money::round($slab->max_amount, 2) : null;

            if (Money::lte($taxableIncome, $min)) {
                continue;
            }

            $upper = $max !== null && Money::lt($max, $taxableIncome) ? $max : $taxableIncome;
            $slice = Money::sub($upper, $min, 2);
            if (Money::lte($slice, '0')) {
                continue;
            }

            $effectiveRate = ($slab->is_sst_slab && $ssfExemptFromSst)
                ? '0.0000'
                : (string) $slab->rate_percent;

            $slabTax = Money::percent($slice, $effectiveRate, 2);
            $totalTax = Money::add($totalTax, $slabTax, 2);
            if ($slab->is_sst_slab) {
                $sstTax = Money::add($sstTax, $slabTax, 2);
            }

            $breakdown[] = [
                'slab' => $slab->slab_name,
                'is_sst_slab' => (bool) $slab->is_sst_slab,
                'taxable_slice_npr' => $slice,
                'rate_percent' => Money::round($effectiveRate, 2),
                'tax_npr' => $slabTax,
            ];
        }

        return [
            'total_tax' => $totalTax,
            'sst_tax' => $sstTax,
            'breakdown' => $breakdown,
        ];
    }
}
