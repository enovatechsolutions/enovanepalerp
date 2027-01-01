<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class PayrollStatutoryDeposit extends Model
{
    protected $fillable = [
        'fiscal_year_id',
        'bs_period',
        'deposit_type',
        'amount_npr',
        'deposit_date',
        'bs_date',
        'bank_account_id',
        'voucher_or_etds_ref',
        'filing_reference',
        'journal_entry_id',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount_npr' => 'decimal:4',
            'deposit_date' => 'date:Y-m-d',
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
