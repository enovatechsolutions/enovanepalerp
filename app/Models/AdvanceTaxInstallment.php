<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class AdvanceTaxInstallment extends Model
{
    protected $fillable = [
        'fiscal_year_id',
        'installment_number',
        'installment_label',
        'due_bs_period',
        'due_date',
        'estimated_annual_profit_npr',
        'tax_rate_percent',
        'estimated_annual_tax_npr',
        'cumulative_target_percent',
        'cumulative_target_amount_npr',
        'paid_amount_npr',
        'payment_date',
        'voucher_no',
        'bank_account_id',
        'journal_entry_id',
        'status',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'installment_number' => 'integer',
            'due_date' => 'date:Y-m-d',
            'estimated_annual_profit_npr' => 'decimal:4',
            'tax_rate_percent' => 'decimal:4',
            'estimated_annual_tax_npr' => 'decimal:4',
            'cumulative_target_percent' => 'decimal:4',
            'cumulative_target_amount_npr' => 'decimal:4',
            'paid_amount_npr' => 'decimal:4',
            'payment_date' => 'date:Y-m-d',
        ];
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
