<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use LogicException;

class JournalEntry extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_POSTED = 'posted';

    public const STATUS_REVERSED = 'reversed';

    public const PAYROLL_SOURCES = [
        PayrollRun::class,
        PayrollPayment::class,
        PayrollStatutoryDeposit::class,
        FinalSettlement::class,
    ];

    protected $fillable = [
        'entry_number',
        'entry_date',
        'bs_date',
        'vat_period',
        'fiscal_year_id',
        'fiscal_period_id',
        'source_type',
        'source_id',
        'description',
        'status',
        'total_debit_npr',
        'total_credit_npr',
        'created_by',
        'posted_at',
        'posted_by',
        'reverses_entry_id',
        'reversed_by_entry_id',
    ];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date:Y-m-d',
            'total_debit_npr' => 'decimal:4',
            'total_credit_npr' => 'decimal:4',
            'posted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $entry) {
            $originalStatus = $entry->getOriginal('status');
            if ($originalStatus !== self::STATUS_DRAFT) {
                $dirty = array_keys($entry->getDirty());
                $allowedOnPosted = ['status', 'reversed_by_entry_id', 'updated_at'];
                $disallowed = array_diff($dirty, $allowedOnPosted);

                if (! empty($disallowed) || ($originalStatus === self::STATUS_REVERSED && in_array('status', $dirty, true))) {
                    throw new LogicException('Posted or reversed journal entries are immutable. Use a reversal entry instead.');
                }
            }
        });

        static::deleting(function (self $entry) {
            if ($entry->status !== self::STATUS_DRAFT) {
                throw new LogicException('Posted or reversed journal entries cannot be deleted.');
            }
        });
    }

    public function belongsToPayroll(): bool
    {
        return in_array($this->source_type, self::PAYROLL_SOURCES, true);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalEntryLine::class)->orderBy('line_number');
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function fiscalPeriod(): BelongsTo
    {
        return $this->belongsTo(FiscalPeriod::class);
    }

    public function reversesEntry(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_entry_id');
    }

    public function reversedByEntry(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversed_by_entry_id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }
}
