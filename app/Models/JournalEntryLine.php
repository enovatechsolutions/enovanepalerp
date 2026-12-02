<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class JournalEntryLine extends Model
{
    protected $fillable = [
        'journal_entry_id',
        'line_number',
        'account_id',
        'client_id',
        'vendor_id',
        'description',
        'debit_npr',
        'credit_npr',
        'currency_code',
        'fx_debit',
        'fx_credit',
        'exchange_rate',
    ];

    protected function casts(): array
    {
        return [
            'line_number' => 'integer',
            'debit_npr' => 'decimal:4',
            'credit_npr' => 'decimal:4',
            'fx_debit' => 'decimal:4',
            'fx_credit' => 'decimal:4',
            'exchange_rate' => 'decimal:8',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $line) {
            if ($line->journalEntry && $line->journalEntry->status !== JournalEntry::STATUS_DRAFT) {
                throw new LogicException('Lines of a posted journal entry cannot be modified.');
            }
        });

        static::deleting(function (self $line) {
            if ($line->journalEntry && $line->journalEntry->status !== JournalEntry::STATUS_DRAFT) {
                throw new LogicException('Lines of a posted journal entry cannot be deleted.');
            }
        });
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }
}
