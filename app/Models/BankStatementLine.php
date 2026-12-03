<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankStatementLine extends Model
{
    public const STATUS_UNMATCHED = 'unmatched';

    public const STATUS_MATCHED = 'matched';

    public const STATUS_ADJUSTED = 'adjusted';

    public const STATUS_IGNORED = 'ignored';

    protected $fillable = [
        'bank_statement_id',
        'line_number',
        'transaction_date',
        'bs_date',
        'reference_no',
        'description',
        'debit_amount',
        'credit_amount',
        'running_balance',
        'match_status',
        'matched_journal_line_id',
        'matched_at',
        'matched_by',
        'explanation',
    ];

    protected function casts(): array
    {
        return [
            'transaction_date' => 'date:Y-m-d',
            'debit_amount' => 'decimal:4',
            'credit_amount' => 'decimal:4',
            'running_balance' => 'decimal:4',
            'matched_at' => 'datetime',
        ];
    }

    public function bankStatement(): BelongsTo
    {
        return $this->belongsTo(BankStatement::class);
    }

    public function matchedJournalLine(): BelongsTo
    {
        return $this->belongsTo(JournalEntryLine::class, 'matched_journal_line_id');
    }
}
