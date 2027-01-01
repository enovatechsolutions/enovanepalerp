<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class CreditNote extends Model
{
    protected $fillable = [
        'credit_note_number',
        'sales_invoice_id',
        'client_id',
        'note_date',
        'bs_date',
        'vat_period',
        'reason',
        'currency_code',
        'exchange_rate',
        'taxable_amount',
        'zero_rated_amount',
        'exempt_amount',
        'vat_amount',
        'grand_total',
        'base_taxable_amount',
        'base_vat_amount',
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
            'zero_rated_amount' => 'decimal:4',
            'exempt_amount' => 'decimal:4',
            'vat_amount' => 'decimal:4',
            'grand_total' => 'decimal:4',
            'base_taxable_amount' => 'decimal:4',
            'base_vat_amount' => 'decimal:4',
            'base_grand_total' => 'decimal:4',
            'posted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (self $note) {
            if ($note->status !== 'draft') {
                throw new LogicException('Posted credit notes cannot be deleted.');
            }
        });
    }

    public function salesInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(CreditNoteItem::class);
    }

    /**
     * Zero-rated value of the note in NPR. Only the document currency amount is stored on the note itself.
     */
    public function baseZeroRatedAmount(): string
    {
        return Money::sum($this->items->where('tax_type_snapshot', TaxRate::TYPE_VAT_ZERO)->pluck('base_line_subtotal')->all(), 2);
    }

    /**
     * Exempt value of the note in NPR. Only the document currency amount is stored on the note itself.
     */
    public function baseExemptAmount(): string
    {
        return Money::sum($this->items->where('tax_type_snapshot', TaxRate::TYPE_VAT_EXEMPT)->pluck('base_line_subtotal')->all(), 2);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
