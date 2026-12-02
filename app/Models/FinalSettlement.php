<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinalSettlement extends Model
{
    protected $fillable = [
        'settlement_number',
        'employee_id',
        'employment_contract_id',
        'settlement_date',
        'bs_date',
        'total_salary_earned_npr',
        'total_salary_paid_npr',
        'outstanding_salary_npr',
        'total_tax_deducted_npr',
        'total_employee_ssf_npr',
        'total_employer_ssf_npr',
        'festival_allowance_due_npr',
        'leave_encashment_npr',
        'other_statutory_dues_npr',
        'final_payable_amount_npr',
        'final_payment_date',
        'bank_account_id',
        'journal_entry_id',
        'payment_journal_entry_id',
        'status',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'settlement_date' => 'date:Y-m-d',
            'final_payment_date' => 'date:Y-m-d',
            'total_salary_earned_npr' => 'decimal:4',
            'total_salary_paid_npr' => 'decimal:4',
            'outstanding_salary_npr' => 'decimal:4',
            'total_tax_deducted_npr' => 'decimal:4',
            'total_employee_ssf_npr' => 'decimal:4',
            'total_employer_ssf_npr' => 'decimal:4',
            'festival_allowance_due_npr' => 'decimal:4',
            'leave_encashment_npr' => 'decimal:4',
            'other_statutory_dues_npr' => 'decimal:4',
            'final_payable_amount_npr' => 'decimal:4',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(EmploymentContract::class, 'employment_contract_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function paymentJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'payment_journal_entry_id');
    }
}
