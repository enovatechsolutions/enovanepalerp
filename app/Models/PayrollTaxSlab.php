<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollTaxSlab extends Model
{
    protected $fillable = [
        'fiscal_year_id',
        'slab_order',
        'slab_name',
        'min_amount',
        'max_amount',
        'rate_percent',
        'is_sst_slab',
        'effective_from',
        'effective_to',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'slab_order' => 'integer',
            'min_amount' => 'decimal:4',
            'max_amount' => 'decimal:4',
            'rate_percent' => 'decimal:4',
            'is_sst_slab' => 'boolean',
            'effective_from' => 'date:Y-m-d',
            'effective_to' => 'date:Y-m-d',
            'is_active' => 'boolean',
        ];
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }
}
