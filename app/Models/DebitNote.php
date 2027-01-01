<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class DebitNote extends Model
{
    protected $fillable = [
        'debit_note_number',
        'purchase_invoice_id',
        'vendor_id',
        'note_date',
        'bs_date',
        'vat_period',
        'reason',
        'currency_code',
        'exchange_rate',
        'taxable_amount',
        'exempt_amount',
        'vat_amount',
        'claimable_vat_amount',
        'non_claimable_vat_amount',
        'grand_total',
        'base_taxable_amount',
        'base_claimable_vat_amount',
        'base_non_claimable_vat_amount',
        'base_grand_total',
        'status',
        'journal_entry_id',
        'posted_at',
        'posted_by',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'note_date' => 'date:Y-m-d',
            'exchange_rate' => 'decimal:8',
            'taxable_amount' => 'decimal:4',
            'exempt_amount' => 'decimal:4',
            'vat_amount' => 'decimal:4',
            'claimable_vat_amount' => 'decimal:4',
            'non_claimable_vat_amount' => 'decimal:4',
            'grand_total' => 'decimal:4',
            'base_taxable_amount' => 'decimal:4',
            'base_claimable_vat_amount' => 'decimal:4',
            'base_non_claimable_vat_amount' => 'decimal:4',
            'base_grand_total' => 'decimal:4',
            'posted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (self $note) {
            if ($note->status !== 'draft') {
                throw new LogicException('Posted debit notes cannot be deleted.');
            }
        });
    }

    public function purchaseInvoice(): BelongsTo
    {
        return $this->belongsTo(PurchaseInvoice::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(DebitNoteItem::class);
    }

    /**
     * Value of the note in NPR that carried no VAT, which purchase bills report as exempt.
     */
    public function baseExemptAmount(): string
    {
        return Money::sum($this->items->where('tax_type_snapshot', '!=', TaxRate::TYPE_VAT_STANDARD)->pluck('base_line_subtotal')->all(), 2);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
