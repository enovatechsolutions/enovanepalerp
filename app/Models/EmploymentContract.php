<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class EmploymentContract extends Model
{
    protected $fillable = [
        'contract_number',
        'employee_id',
        'employment_type',
        'employment_basis',
        'job_title',
        'department',
        'responsibilities',
        'start_date',
        'start_bs_date',
        'end_date',
        'end_bs_date',
        'working_hours_per_week',
        'working_days_per_week',
        'payment_frequency',
        'monthly_gross_salary',
        'basic_salary',
        'allowance_amount',
        'hourly_rate',
        'total_contract_value',
        'apply_ssf',
        'apply_pf_gratuity',
        'festival_allowance_eligible',
        'employer_bears_tax',
        'salary_expense_account_id',
        'terms_summary',
        'status',
        'approved_by',
        'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'working_hours_per_week' => 'decimal:2',
            'working_days_per_week' => 'integer',
            'monthly_gross_salary' => 'decimal:4',
            'basic_salary' => 'decimal:4',
            'allowance_amount' => 'decimal:4',
            'hourly_rate' => 'decimal:4',
            'total_contract_value' => 'decimal:4',
            'apply_ssf' => 'boolean',
            'apply_pf_gratuity' => 'boolean',
            'festival_allowance_eligible' => 'boolean',
            'employer_bears_tax' => 'boolean',
            'approved_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function salaryExpenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'salary_expense_account_id');
    }

    public function attendanceLogs(): HasMany
    {
        return $this->hasMany(AttendanceLog::class);
    }

    public function payrollItems(): HasMany
    {
        return $this->hasMany(PayrollItem::class);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
