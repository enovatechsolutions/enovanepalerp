<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExpenseClaimSettlement extends Model
{
    public const STATUS_POSTED = 'posted';

    public const STATUS_REVERSED = 'reversed';

    protected $fillable = [
        'settlement_number',
        'expense_claim_id',
        'bank_account_id',
        'settlement_date',
        'bs_date',
        'vat_period',
        'payment_method',
        'reference_no',
        'amount_npr',
        'status',
        'journal_entry_id',
        'created_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'settlement_date' => 'date:Y-m-d',
            'amount_npr' => 'decimal:4',
        ];
    }

    public function expenseClaim(): BelongsTo
    {
        return $this->belongsTo(ExpenseClaim::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
