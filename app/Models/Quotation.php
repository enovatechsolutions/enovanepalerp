<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Quotation extends Model
{
    protected $fillable = [
        'quotation_number',
        'client_id',
        'quotation_date',
        'bs_date',
        'valid_until',
        'supply_type',
        'currency_code',
        'exchange_rate',
        'subtotal',
        'discount_total',
        'vat_amount',
        'grand_total',
        'base_grand_total',
        'status',
        'converted_invoice_id',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'quotation_date' => 'date:Y-m-d',
            'valid_until' => 'date:Y-m-d',
            'exchange_rate' => 'decimal:8',
            'subtotal' => 'decimal:4',
            'discount_total' => 'decimal:4',
            'vat_amount' => 'decimal:4',
            'grand_total' => 'decimal:4',
            'base_grand_total' => 'decimal:4',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(QuotationItem::class);
    }
}
