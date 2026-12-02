<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeTaxDeclaration;
use App\Models\EmploymentContract;
use App\Models\FiscalYear;
use App\Models\PayrollStatutoryConfig;
use App\Models\PayrollTaxSlab;
use App\Support\Money;
use LogicException;

class PayrollTaxCalculatorService
{
    /**
     * Calculate annualized Nepal employment income tax using FY-configured slabs
     * (never hardcoded), accounting for other-employer income, SSF 1% SST waiver,
     * retirement/insurance deductions, and female tax rebate.
     *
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
        FiscalYear $fiscalYear,
        string $monthlyGrossNpr,
        string $monthlyEmployeeSsfOrPfNpr = '0.00',
        ?EmployeeTaxDeclaration $declaration = null,
    ): array {
        $slabs = PayrollTaxSlab::where('fiscal_year_id', $fiscalYear->id)
            ->where('is_active', true)
            ->orderBy('slab_order')
            ->get();

        if ($slabs->isEmpty()) {
            throw new LogicException("No active payroll tax slabs configured for FY {$fiscalYear->code}.");
        }

        $config = PayrollStatutoryConfig::where('fiscal_year_id', $fiscalYear->id)
            ->where('is_active', true)
            ->first();

        $annualEnovaGross = Money::round(Money::mul($monthlyGrossNpr, '12', 4), 2);
        $annualEmployeeRetirement = Money::round(Money::mul($monthlyEmployeeSsfOrPfNpr, '12', 4), 2);
        $otherIncome = $declaration ? Money::round($declaration->other_employer_annual_income_npr, 2) : '0.00';
        $extraRetirement = $declaration ? Money::round($declaration->approved_retirement_deduction_npr, 2) : '0.00';
        $insuranceDeduction = $declaration ? Money::round($declaration->life_insurance_deduction_npr, 2) : '0.00';

        $totalDeductions = Money::sum([$annualEmployeeRetirement, $extraRetirement, $insuranceDeduction], 2);
        $combinedGross = Money::add($annualEnovaGross, $otherIncome, 2);
        $combinedTaxable = Money::sub($combinedGross, $totalDeductions, 2);
        if (Money::lt($combinedTaxable, '0')) {
            $combinedTaxable = '0.00';
        }

        $ssfExemptFromSst = $contract->apply_ssf || $employee->ssf_registration_status === 'enrolled_enova' || $employee->ssf_enrolled_other_employer;

        $combinedEval = $this->evaluateSlabs($combinedTaxable, $slabs, $ssfExemptFromSst);
        $otherOnlyEval = Money::gt($otherIncome, '0')
            ? $this->evaluateSlabs($otherIncome, $slabs, $ssfExemptFromSst)
            : ['total_tax' => '0.00', 'breakdown' => []];

        $enovaAnnualTax = Money::sub($combinedEval['total_tax'], $otherOnlyEval['total_tax'], 2);
        if (Money::lt($enovaAnnualTax, '0')) {
            $enovaAnnualTax = '0.00';
        }

        // Female tax rebate applies only when earning solely from employment (no other business/mixed assumption)
        $rebateApplied = '0.00';
        $claimFemaleRebate = $declaration
            ? $declaration->claim_female_rebate
            : ($employee->gender === 'female' && Money::isZero($otherIncome));

        if ($claimFemaleRebate && $config && Money::gt($config->female_tax_rebate_percent, '0')) {
            $rebateApplied = Money::percent($enovaAnnualTax, $config->female_tax_rebate_percent, 2);
            $enovaAnnualTax = Money::sub($enovaAnnualTax, $rebateApplied, 2);
        }

        $monthlyTax = Money::round(Money::div($enovaAnnualTax, '12', 4), 2);

        return [
            'monthly_tax_npr' => $monthlyTax,
            'annualized_enova_income_npr' => $annualEnovaGross,
            'other_employer_income_npr' => $otherIncome,
            'annualized_taxable_income_npr' => $combinedTaxable,
            'snapshot' => [
                'fiscal_year' => $fiscalYear->code,
                'ssf_sst_waiver_applied' => $ssfExemptFromSst,
                'annual_enova_gross_npr' => $annualEnovaGross,
                'other_employer_income_npr' => $otherIncome,
                'allowable_deductions_npr' => $totalDeductions,
                'combined_taxable_income_npr' => $combinedTaxable,
                'combined_annual_tax_npr' => $combinedEval['total_tax'],
                'other_employer_baseline_tax_npr' => $otherOnlyEval['total_tax'],
                'female_rebate_npr' => $rebateApplied,
                'enova_annual_tax_npr' => $enovaAnnualTax,
                'monthly_tax_npr' => $monthlyTax,
                'slab_breakdown' => $combinedEval['breakdown'],
            ],
        ];
    }

    /**
     * Solve for the exact gross monthly salary needed when the employer bears
     * employee salary tax (Nepal Income Tax Act gross-up rule).
     *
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
        FiscalYear $fiscalYear,
        string $targetNetNpr,
        string $monthlyEmployeeSsfOrPfNpr = '0.00',
        ?EmployeeTaxDeclaration $declaration = null,
    ): array {
        $targetNet = Money::round($targetNetNpr, 2);
        $empRet = Money::round($monthlyEmployeeSsfOrPfNpr, 2);
        $targetPlusRetPaisa = (int) Money::mul(Money::add($targetNet, $empRet, 2), '100', 0);

        $low = max(0, $targetPlusRetPaisa);
        $high = max(100, $low * 2 + 10000);

        $computeNet = function (int $grossPaisa) use ($employee, $contract, $fiscalYear, $empRet, $declaration): array {
            $gross = Money::div((string) $grossPaisa, '100', 2);
            $calc = $this->calculateMonthlyTax($employee, $contract, $fiscalYear, $gross, $empRet, $declaration);
            $net = Money::sub(Money::sub($gross, $empRet, 2), $calc['monthly_tax_npr'], 2);

            return [$gross, $calc, (int) Money::mul($net, '100', 0)];
        };

        // Ensure upper bound covers target net even at max marginal bracket
        while ($high < 500000000) {
            [, , $highNetPaisa] = $computeNet($high);
            if ($highNetPaisa >= $targetPlusRetPaisa - (int) Money::mul($empRet, '100', 0)) {
                break;
            }
            $high *= 2;
        }

        $targetNetPaisa = (int) Money::mul($targetNet, '100', 0);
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

        [$finalGross, $finalCalc] = $best ?? $computeNet($low);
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
     * @param  iterable<PayrollTaxSlab>  $slabs
     * @return array{total_tax: string, breakdown: array<int, array<string, string>>}
     */
    private function evaluateSlabs(string $taxableIncome, iterable $slabs, bool $ssfExemptFromSst): array
    {
        $totalTax = '0.00';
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

            $breakdown[] = [
                'slab' => $slab->slab_name,
                'taxable_slice_npr' => $slice,
                'rate_percent' => Money::round($effectiveRate, 2),
                'tax_npr' => $slabTax,
            ];
        }

        return [
            'total_tax' => $totalTax,
            'breakdown' => $breakdown,
        ];
    }
}
