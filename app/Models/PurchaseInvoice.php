<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use LogicException;

class PurchaseInvoice extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_POSTED = 'posted';

    public const STATUS_REVERSED = 'reversed';

    public const PAYMENT_UNPAID = 'unpaid';

    public const PAYMENT_PARTIAL = 'partially_paid';

    public const PAYMENT_PAID = 'paid';

    protected $fillable = [
        'bill_number',
        'vendor_invoice_number',
        'vendor_id',
        'bill_date',
        'bs_date',
        'vat_period',
        'due_date',
        'purchase_type',
        'is_reverse_charge',
        'customs_declaration_no',
        'currency_code',
        'exchange_rate',
        'taxable_amount',
        'exempt_amount',
        'input_vat_total',
        'claimable_vat_amount',
        'non_claimable_vat_amount',
        'reverse_charge_vat_amount',
        'tds_category_id',
        'tds_rate_snapshot',
        'tds_amount',
        'grand_total',
        'net_payable_amount',
        'base_taxable_amount',
        'base_exempt_amount',
        'base_input_vat_total',
        'base_claimable_vat_amount',
        'base_non_claimable_vat_amount',
        'base_reverse_charge_vat_amount',
        'base_tds_amount',
        'base_grand_total',
        'base_net_payable_amount',
        'paid_amount',
        'debited_amount',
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
            'bill_date' => 'date:Y-m-d',
            'due_date' => 'date:Y-m-d',
            'is_reverse_charge' => 'boolean',
            'exchange_rate' => 'decimal:8',
            'taxable_amount' => 'decimal:4',
            'exempt_amount' => 'decimal:4',
            'input_vat_total' => 'decimal:4',
            'claimable_vat_amount' => 'decimal:4',
            'non_claimable_vat_amount' => 'decimal:4',
            'reverse_charge_vat_amount' => 'decimal:4',
            'tds_rate_snapshot' => 'decimal:4',
            'tds_amount' => 'decimal:4',
            'grand_total' => 'decimal:4',
            'net_payable_amount' => 'decimal:4',
            'base_taxable_amount' => 'decimal:4',
            'base_exempt_amount' => 'decimal:4',
            'base_input_vat_total' => 'decimal:4',
            'base_claimable_vat_amount' => 'decimal:4',
            'base_non_claimable_vat_amount' => 'decimal:4',
            'base_reverse_charge_vat_amount' => 'decimal:4',
            'base_tds_amount' => 'decimal:4',
            'base_grand_total' => 'decimal:4',
            'base_net_payable_amount' => 'decimal:4',
            'paid_amount' => 'decimal:4',
            'debited_amount' => 'decimal:4',
            'posted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $bill) {
            if ($bill->getOriginal('status') !== self::STATUS_DRAFT) {
                $allowed = ['status', 'payment_status', 'paid_amount', 'debited_amount', 'updated_at'];
                $disallowed = array_diff(array_keys($bill->getDirty()), $allowed);
                if (! empty($disallowed)) {
                    throw new LogicException('Posted purchase bills cannot be modified directly. Issue a Debit Note or reversal.');
                }
            }
        });

        static::deleting(function (self $bill) {
            if ($bill->status !== self::STATUS_DRAFT) {
                throw new LogicException('Posted purchase bills cannot be deleted.');
            }
        });
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseInvoiceItem::class);
    }

    public function debitNotes(): HasMany
    {
        return $this->hasMany(DebitNote::class);
    }

    public function tdsCategory(): BelongsTo
    {
        return $this->belongsTo(TdsCategory::class);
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
