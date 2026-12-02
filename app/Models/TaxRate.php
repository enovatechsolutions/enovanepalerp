<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaxRate extends Model
{
    public const TYPE_VAT_STANDARD = 'vat_standard';

    public const TYPE_VAT_ZERO = 'vat_zero';

    public const TYPE_VAT_EXEMPT = 'vat_exempt';

    protected $fillable = [
        'code',
        'name',
        'tax_type',
        'rate',
        'effective_from',
        'effective_to',
        'fiscal_year_id',
        'is_default_sales',
        'is_default_purchase',
        'is_active',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'rate' => 'decimal:4',
            'effective_from' => 'date:Y-m-d',
            'effective_to' => 'date:Y-m-d',
            'is_default_sales' => 'boolean',
            'is_default_purchase' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function scopeEffectiveOn(Builder $query, string $date): Builder
    {
        return $query->where('is_active', true)
            ->where('effective_from', '<=', $date)
            ->where(function (Builder $q) use ($date) {
                $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date);
            });
    }
}
