<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Employee extends Model
{
    protected $fillable = [
        'employee_code',
        'user_id',
        'full_name',
        'gender',
        'marital_status',
        'email',
        'phone',
        'permanent_address',
        'temporary_address',
        'national_id_number',
        'pan_number',
        'is_pan_registered',
        'is_vat_registered',
        'ssf_number',
        'ssf_registration_status',
        'ssf_enrolled_other_employer',
        'bank_name',
        'bank_account_number',
        'bank_branch',
        'emergency_contact_name',
        'emergency_contact_relation',
        'emergency_contact_phone',
        'employment_status',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'is_pan_registered' => 'boolean',
            'is_vat_registered' => 'boolean',
            'ssf_enrolled_other_employer' => 'boolean',
        ];
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(EmploymentContract::class)->orderByDesc('start_date');
    }

    public function taxDeclarations(): HasMany
    {
        return $this->hasMany(EmployeeTaxDeclaration::class);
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
