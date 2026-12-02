<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Vendor extends Model
{
    public const TYPE_LOCAL_VAT = 'local_vat';

    public const TYPE_LOCAL_PAN = 'local_pan';

    public const TYPE_NON_RESIDENT = 'non_resident';

    public const TYPE_GOVERNMENT = 'government';

    protected $fillable = [
        'code',
        'name',
        'vendor_type',
        'is_vat_registered',
        'is_non_resident',
        'pan_number',
        'vat_number',
        'default_tds_category_id',
        'email',
        'phone',
        'contact_person',
        'address',
        'city',
        'country',
        'currency_code',
        'payment_terms_days',
        'ap_account_id',
        'is_active',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'is_vat_registered' => 'boolean',
            'is_non_resident' => 'boolean',
            'payment_terms_days' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function defaultTdsCategory(): BelongsTo
    {
        return $this->belongsTo(TdsCategory::class, 'default_tds_category_id');
    }

    public function apAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'ap_account_id');
    }
}
