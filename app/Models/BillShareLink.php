<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tells which company a public bill link belongs to, before any company is selected.
 */
class BillShareLink extends Model
{
    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $primaryKey = 'token_hash';

    protected $keyType = 'string';

    protected $fillable = [
        'token_hash',
        'company_id',
    ];

    public static function hashToken(string $shareToken): string
    {
        return hash('sha256', $shareToken);
    }

    /**
     * Null for an unknown link and for a link of an inactive company, so callers cannot tell them apart.
     */
    public static function activeCompany(string $shareToken): ?Company
    {
        return Company::query()
            ->where('is_active', true)
            ->whereIn('id', self::query()->whereKey(self::hashToken($shareToken))->select('company_id'))
            ->first();
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
