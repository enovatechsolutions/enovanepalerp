<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FiscalPeriod extends Model
{
    protected $fillable = [
        'fiscal_year_id',
        'sequence',
        'bs_year',
        'bs_month',
        'month_name',
        'period_code',
        'start_date',
        'end_date',
        'vat_due_date',
        'is_closed',
        'is_vat_locked',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'bs_year' => 'integer',
            'bs_month' => 'integer',
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'vat_due_date' => 'date:Y-m-d',
            'is_closed' => 'boolean',
            'is_vat_locked' => 'boolean',
        ];
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }
}
