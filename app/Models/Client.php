<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Client extends Model
{
    public const TYPE_DOMESTIC_B2B = 'domestic_b2b';

    public const TYPE_DOMESTIC_B2C = 'domestic_b2c';

    public const TYPE_FOREIGN_EXPORT = 'foreign_export';

    protected $fillable = [
        'code',
        'name',
        'client_type',
        'pan_number',
        'vat_number',
        'email',
        'phone',
        'contact_person',
        'address',
        'city',
        'country',
        'currency_code',
        'payment_terms_days',
        'ar_account_id',
        'is_active',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'payment_terms_days' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function arAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'ar_account_id');
    }
}
