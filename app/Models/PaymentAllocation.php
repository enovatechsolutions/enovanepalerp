<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class PaymentAllocation extends Model
{
    protected $fillable = [
        'payment_id',
        'allocatable_type',
        'allocatable_id',
        'cash_allocated_amount',
        'tds_allocated_amount',
        'tds_category_id',
        'total_settled_amount',
        'base_settled_at_doc_rate_npr',
        'fx_gain_loss_npr',
    ];

    protected function casts(): array
    {
        return [
            'cash_allocated_amount' => 'decimal:4',
            'tds_allocated_amount' => 'decimal:4',
            'total_settled_amount' => 'decimal:4',
            'base_settled_at_doc_rate_npr' => 'decimal:4',
            'fx_gain_loss_npr' => 'decimal:4',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function allocatable(): MorphTo
    {
        return $this->morphTo();
    }
}
