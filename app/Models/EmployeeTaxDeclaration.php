<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeTaxDeclaration extends Model
{
    protected $fillable = [
        'employee_id',
        'fiscal_year_id',
        'other_employer_annual_income_npr',
        'other_employer_tax_deducted_npr',
        'approved_retirement_deduction_npr',
        'life_insurance_deduction_npr',
        'claim_female_rebate',
        'declaration_date',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'other_employer_annual_income_npr' => 'decimal:4',
            'other_employer_tax_deducted_npr' => 'decimal:4',
            'approved_retirement_deduction_npr' => 'decimal:4',
            'life_insurance_deduction_npr' => 'decimal:4',
            'claim_female_rebate' => 'boolean',
            'declaration_date' => 'date:Y-m-d',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }
}
