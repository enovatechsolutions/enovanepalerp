<?php

namespace App\Models;

use App\Support\Money;
use App\Support\SalaryTaxSplit;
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
        'benefits_tax_npr',
        'tax_calculation_snapshot',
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
            'benefits_tax_npr' => 'decimal:4',
            'tax_calculation_snapshot' => 'array',
            'final_payable_amount_npr' => 'decimal:4',
        ];
    }

    /**
     * Benefits as taxable income: what was promised, plus the tax on it when the employer bears that tax.
     */
    public function grossBenefitsNpr(): string
    {
        return Money::sum([
            $this->festival_allowance_due_npr,
            $this->leave_encashment_npr,
            $this->other_statutory_dues_npr,
            ($this->tax_calculation_snapshot['employer_bears_tax'] ?? false) ? $this->benefits_tax_npr : '0',
        ], 2);
    }

    /**
     * @return array{sst_tax_npr: string, sst_payment_npr: string, remuneration_tax_npr: string, remuneration_payment_npr: string}
     */
    public function salaryTaxSplit(): array
    {
        return SalaryTaxSplit::byRevenueHead($this->benefits_tax_npr, $this->grossBenefitsNpr(), $this->tax_calculation_snapshot ?? []);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(EmploymentContract::class, 'employment_contract_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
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
