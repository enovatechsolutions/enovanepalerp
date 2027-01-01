<?php

namespace App\Models;

use App\Support\SalaryTaxSplit;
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
     * @return array{sst_tax_npr: string, sst_payment_npr: string, remuneration_tax_npr: string, remuneration_payment_npr: string}
     */
    public function salaryTaxSplit(): array
    {
        return SalaryTaxSplit::byRevenueHead($this->income_tax_tds_npr, $this->gross_salary_npr, $this->tax_calculation_snapshot ?? []);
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
