<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use LogicException;

class SalesInvoice extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_POSTED = 'posted';

    public const STATUS_REVERSED = 'reversed';

    public const PAYMENT_UNPAID = 'unpaid';

    public const PAYMENT_PARTIAL = 'partially_paid';

    public const PAYMENT_PAID = 'paid';

    protected $fillable = [
        'invoice_number',
        'client_id',
        'quotation_id',
        'invoice_date',
        'bs_date',
        'vat_period',
        'due_date',
        'supply_type',
        'currency_code',
        'exchange_rate',
        'subtotal',
        'discount_total',
        'taxable_amount',
        'zero_rated_amount',
        'exempt_amount',
        'vat_amount',
        'grand_total',
        'base_taxable_amount',
        'base_zero_rated_amount',
        'base_exempt_amount',
        'base_vat_amount',
        'base_grand_total',
        'paid_amount',
        'credited_amount',
        'tds_withheld_amount',
        'status',
        'payment_status',
        'journal_entry_id',
        'posted_at',
        'posted_by',
        'created_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date:Y-m-d',
            'due_date' => 'date:Y-m-d',
            'exchange_rate' => 'decimal:8',
            'subtotal' => 'decimal:4',
            'discount_total' => 'decimal:4',
            'taxable_amount' => 'decimal:4',
            'zero_rated_amount' => 'decimal:4',
            'exempt_amount' => 'decimal:4',
            'vat_amount' => 'decimal:4',
            'grand_total' => 'decimal:4',
            'base_taxable_amount' => 'decimal:4',
            'base_zero_rated_amount' => 'decimal:4',
            'base_exempt_amount' => 'decimal:4',
            'base_vat_amount' => 'decimal:4',
            'base_grand_total' => 'decimal:4',
            'paid_amount' => 'decimal:4',
            'credited_amount' => 'decimal:4',
            'tds_withheld_amount' => 'decimal:4',
            'posted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $invoice) {
            if ($invoice->getOriginal('status') !== self::STATUS_DRAFT) {
                $allowed = ['status', 'payment_status', 'paid_amount', 'credited_amount', 'tds_withheld_amount', 'updated_at'];
                $disallowed = array_diff(array_keys($invoice->getDirty()), $allowed);
                if (! empty($disallowed)) {
                    throw new LogicException('Posted sales invoices cannot be modified directly. Issue a Credit Note or reversal.');
                }
            }
        });

        static::deleting(function (self $invoice) {
            if ($invoice->status !== self::STATUS_DRAFT) {
                throw new LogicException('Posted sales invoices cannot be deleted.');
            }
        });
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SalesInvoiceItem::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function creditNotes(): HasMany
    {
        return $this->hasMany(CreditNote::class);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
