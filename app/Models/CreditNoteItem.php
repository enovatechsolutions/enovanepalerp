<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CreditNoteItem extends Model
{
    protected $fillable = [
        'credit_note_id',
        'item_id',
        'description',
        'quantity',
        'unit_price',
        'tax_rate_id',
        'tax_name_snapshot',
        'tax_rate_snapshot',
        'tax_type_snapshot',
        'line_subtotal',
        'tax_amount',
        'line_total',
        'base_line_subtotal',
        'base_tax_amount',
        'base_line_total',
        'revenue_account_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'unit_price' => 'decimal:4',
            'tax_rate_snapshot' => 'decimal:4',
            'line_subtotal' => 'decimal:4',
            'tax_amount' => 'decimal:4',
            'line_total' => 'decimal:4',
            'base_line_subtotal' => 'decimal:4',
            'base_tax_amount' => 'decimal:4',
            'base_line_total' => 'decimal:4',
        ];
    }

    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(CreditNote::class);
    }

    public function revenueAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'revenue_account_id');
    }
}
