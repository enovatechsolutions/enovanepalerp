<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuotationItem extends Model
{
    protected $fillable = [
        'quotation_id',
        'item_id',
        'description',
        'quantity',
        'unit',
        'unit_price',
        'discount_amount',
        'tax_rate_id',
        'tax_rate_snapshot',
        'tax_type_snapshot',
        'line_subtotal',
        'tax_amount',
        'line_total',
        'revenue_account_id',
    ];

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }
}
