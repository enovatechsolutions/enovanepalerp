<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class TdsEntry extends Model
{
    protected $fillable = [
        'direction',
        'party_type',
        'party_id',
        'source_type',
        'source_id',
        'tds_category_id',
        'tds_rate_snapshot',
        'taxable_base_npr',
        'tds_amount_npr',
        'transaction_date',
        'bs_date',
        'bs_period',
        'status',
        'certificate_or_voucher_no',
        'settled_at',
        'settlement_journal_entry_id',
    ];

    protected function casts(): array
    {
        return [
            'tds_rate_snapshot' => 'decimal:4',
            'taxable_base_npr' => 'decimal:4',
            'tds_amount_npr' => 'decimal:4',
            'transaction_date' => 'date:Y-m-d',
            'settled_at' => 'datetime',
        ];
    }

    public function party(): MorphTo
    {
        return $this->morphTo();
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function tdsCategory(): BelongsTo
    {
        return $this->belongsTo(TdsCategory::class);
    }
}
