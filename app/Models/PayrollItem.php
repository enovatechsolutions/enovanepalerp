<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayrollItem extends Model
{
    protected $fillable = [
        'payroll_run_id',
        'employee_id',
        'employment_contract_id',
        'days_worked',
        'regular_hours_worked',
        'overtime_hours_worked',
        'basic_salary_npr',
        'allowance_npr',
        'overtime_pay_npr',
        'festival_allowance_npr',
        'gross_salary_npr',
        'employee_ssf_npr',
        'employer_ssf_npr',
        'employee_pf_npr',
        'employer_pf_gratuity_npr',
        'other_deductions_npr',
        'employer_bears_tax',
        'target_net_npr',
        'annualized_taxable_income_npr',
        'other_employer_income_snapshot_npr',
        'tax_calculation_snapshot',
        'income_tax_tds_npr',
        'net_salary_payable_npr',
        'paid_amount_npr',
        'outstanding_amount_npr',
        'payment_status',
    ];

    protected function casts(): array
    {
        return [
            'days_worked' => 'integer',
            'regular_hours_worked' => 'decimal:2',
            'overtime_hours_worked' => 'decimal:2',
            'basic_salary_npr' => 'decimal:4',
            'allowance_npr' => 'decimal:4',
            'overtime_pay_npr' => 'decimal:4',
            'festival_allowance_npr' => 'decimal:4',
            'gross_salary_npr' => 'decimal:4',
            'employee_ssf_npr' => 'decimal:4',
            'employer_ssf_npr' => 'decimal:4',
            'employee_pf_npr' => 'decimal:4',
            'employer_pf_gratuity_npr' => 'decimal:4',
            'other_deductions_npr' => 'decimal:4',
            'employer_bears_tax' => 'boolean',
            'target_net_npr' => 'decimal:4',
            'annualized_taxable_income_npr' => 'decimal:4',
            'other_employer_income_snapshot_npr' => 'decimal:4',
            'tax_calculation_snapshot' => 'array',
            'income_tax_tds_npr' => 'decimal:4',
            'net_salary_payable_npr' => 'decimal:4',
            'paid_amount_npr' => 'decimal:4',
            'outstanding_amount_npr' => 'decimal:4',
        ];
    }

    /**
     * Split the withheld tax and the salary it was charged on between the 1% social security tax
     * (11211) and remuneration tax (11112), which are deposited under separate revenue heads.
     *
     * @return array{sst_tax_npr: string, sst_payment_npr: string, remuneration_tax_npr: string, remuneration_payment_npr: string}
     */
    public function salaryTaxSplit(): array
    {
        $snapshot = $this->tax_calculation_snapshot ?? [];
        $tax = Money::round($this->income_tax_tds_npr, 2);
        $gross = Money::round($this->gross_salary_npr, 2);
        $otherIncome = (string) ($snapshot['other_employer_income_npr'] ?? '0');
        $sstSlab = collect($snapshot['slab_breakdown'] ?? [])
            ->first(fn (array $slab) => $slab['is_sst_slab'] ?? Money::eq((string) $slab['rate_percent'], '1'));

        $sstIncome = '0.00';
        if ($sstSlab) {
            $sstIncome = Money::gt($sstSlab['taxable_slice_npr'], $otherIncome)
                ? Money::sub($sstSlab['taxable_slice_npr'], $otherIncome, 2)
                : '0.00';
        }

        $sstTax = $snapshot['monthly_sst_npr'] ?? null;
        if ($sstTax === null) {
            // Payroll calculated before the monthly split was stored: use the 1% slab's part of the year's tax
            $annualTax = Money::sub($snapshot['combined_annual_tax_npr'] ?? '0', $snapshot['other_employer_baseline_tax_npr'] ?? '0', 2);
            $sstTax = Money::gt($annualTax, '0')
                ? Money::round(Money::div(Money::mul($tax, Money::percent($sstIncome, '1', 2), 4), $annualTax, 4), 2)
                : '0.00';
        }

        $remunerationTax = Money::sub($tax, $sstTax, 2);
        $taxableIncome = Money::sub($snapshot['combined_taxable_income_npr'] ?? '0', $otherIncome, 2);
        $sstPayment = match (true) {
            Money::isZero($sstTax) => '0.00',
            Money::isZero($remunerationTax) || Money::lte($taxableIncome, '0') => $gross,
            default => Money::round(Money::div(Money::mul($gross, $sstIncome, 4), $taxableIncome, 4), 2),
        };

        return [
            'sst_tax_npr' => Money::round($sstTax, 2),
            'sst_payment_npr' => $sstPayment,
            'remuneration_tax_npr' => $remunerationTax,
            'remuneration_payment_npr' => Money::sub($gross, $sstPayment, 2),
        ];
    }

    public function payrollRun(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(EmploymentContract::class, 'employment_contract_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PayrollPayment::class);
    }
}
