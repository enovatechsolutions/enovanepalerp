<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class BankStatement extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_RECONCILED = 'reconciled';

    protected $fillable = [
        'statement_number',
        'bank_account_id',
        'fiscal_period_id',
        'from_date',
        'to_date',
        'from_bs_date',
        'to_bs_date',
        'opening_balance',
        'closing_balance',
        'status',
        'reconciled_at',
        'reconciled_by',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'from_date' => 'date:Y-m-d',
            'to_date' => 'date:Y-m-d',
            'opening_balance' => 'decimal:4',
            'closing_balance' => 'decimal:4',
            'reconciled_at' => 'datetime',
        ];
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function fiscalPeriod(): BelongsTo
    {
        return $this->belongsTo(FiscalPeriod::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BankStatementLine::class)->orderBy('line_number');
    }

    public function reconciler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reconciled_by');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
