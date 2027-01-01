<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use LogicException;

class Payment extends Model
{
    public const DIRECTION_RECEIPT = 'receipt';

    public const DIRECTION_DISBURSEMENT = 'disbursement';

    public const STATUS_PENDING_CLEARANCE = 'pending_clearance';

    public const STATUS_POSTED = 'posted';

    public const STATUS_BOUNCED = 'bounced';

    public const STATUS_REVERSED = 'reversed';

    public const CHEQUE_PENDING = 'pending';

    public const CHEQUE_CLEARED = 'cleared';

    public const CHEQUE_BOUNCED = 'bounced';

    protected $fillable = [
        'payment_number',
        'direction',
        'client_id',
        'vendor_id',
        'bank_account_id',
        'payment_date',
        'bs_date',
        'vat_period',
        'payment_method',
        'reference_no',
        'cheque_number',
        'cheque_bank_name',
        'cheque_date',
        'cheque_bs_date',
        'cheque_received_date',
        'cheque_received_bs_date',
        'cheque_cleared_date',
        'cheque_cleared_bs_date',
        'cheque_status',
        'cheque_bounce_reason',
        'currency_code',
        'exchange_rate',
        'gross_settled_amount',
        'tds_amount',
        'net_cash_amount',
        'base_net_cash_npr',
        'base_tds_npr',
        'fx_gain_loss_npr',
        'status',
        'journal_entry_id',
        'created_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'payment_date' => 'date:Y-m-d',
            'cheque_date' => 'date:Y-m-d',
            'cheque_received_date' => 'date:Y-m-d',
            'cheque_cleared_date' => 'date:Y-m-d',
            'exchange_rate' => 'decimal:8',
            'gross_settled_amount' => 'decimal:4',
            'tds_amount' => 'decimal:4',
            'net_cash_amount' => 'decimal:4',
            'base_net_cash_npr' => 'decimal:4',
            'base_tds_npr' => 'decimal:4',
            'fx_gain_loss_npr' => 'decimal:4',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (self $payment): void {
            if ($payment->status !== 'draft') {
                throw new LogicException('Posted payments cannot be deleted; use reversal instead.');
            }
        });
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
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
