<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollStatutoryConfig extends Model
{
    protected $fillable = [
        'fiscal_year_id',
        'code',
        'ssf_employee_rate',
        'ssf_employer_rate',
        'pf_employee_rate',
        'pf_employer_rate',
        'gratuity_rate',
        'festival_allowance_months',
        'overtime_multiplier',
        'female_tax_rebate_percent',
        'part_time_hours_threshold_weekly',
        'min_monthly_basic_npr',
        'min_monthly_allowance_npr',
        'min_hourly_part_time_npr',
        'effective_from',
        'effective_to',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'ssf_employee_rate' => 'decimal:4',
            'ssf_employer_rate' => 'decimal:4',
            'pf_employee_rate' => 'decimal:4',
            'pf_employer_rate' => 'decimal:4',
            'gratuity_rate' => 'decimal:4',
            'festival_allowance_months' => 'decimal:4',
            'overtime_multiplier' => 'decimal:4',
            'female_tax_rebate_percent' => 'decimal:4',
            'part_time_hours_threshold_weekly' => 'decimal:2',
            'min_monthly_basic_npr' => 'decimal:4',
            'min_monthly_allowance_npr' => 'decimal:4',
            'min_hourly_part_time_npr' => 'decimal:4',
            'effective_from' => 'date:Y-m-d',
            'effective_to' => 'date:Y-m-d',
            'is_active' => 'boolean',
        ];
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }
}
