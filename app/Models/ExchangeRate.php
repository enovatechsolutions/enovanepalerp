<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExchangeRate extends Model
{
    protected $fillable = [
        'from_currency',
        'to_currency',
        'rate',
        'effective_date',
        'source',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'rate' => 'decimal:8',
            'effective_date' => 'date:Y-m-d',
        ];
    }

    public static function resolveRate(string $fromCurrency, string $date, string $toCurrency = 'NPR'): string
    {
        if (strtoupper($fromCurrency) === strtoupper($toCurrency)) {
            return '1.00000000';
        }

        $record = self::query()
            ->where('from_currency', strtoupper($fromCurrency))
            ->where('to_currency', strtoupper($toCurrency))
            ->where('effective_date', '<=', $date)
            ->orderByDesc('effective_date')
            ->first();

        return $record ? (string) $record->rate : '1.00000000';
    }
}
