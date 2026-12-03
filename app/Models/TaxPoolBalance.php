<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaxPoolBalance extends Model
{
    protected $fillable = [
        'fiscal_year_id',
        'tax_pool',
        'opening_wdv_npr',
        'unabsorbed_prior_additions_npr',
        'repair_expense_npr',
    ];

    protected function casts(): array
    {
        return [
            'opening_wdv_npr' => 'decimal:4',
            'unabsorbed_prior_additions_npr' => 'decimal:4',
            'repair_expense_npr' => 'decimal:4',
        ];
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }
}
