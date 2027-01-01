<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Who runs the cloud service, what it costs and where companies pay. The table has exactly one row.
 */
class CloudSetting extends Model
{
    /** What the operator fills in, and what every customer may see. */
    public const DETAILS = [
        'operator_name',
        'contact_email',
        'monthly_price',
        'yearly_price',
        'bank_name',
        'bank_branch',
        'account_name',
        'account_number',
    ];

    protected $fillable = [
        ...self::DETAILS,
        'qr_path',
    ];

    protected function casts(): array
    {
        return [
            'monthly_price' => 'decimal:2',
            'yearly_price' => 'decimal:2',
        ];
    }

    public static function current(): self
    {
        return self::query()->sole();
    }

    /**
     * Null when the operator does not offer this period.
     */
    public function priceOf(string $period): ?string
    {
        return $period === PlanPayment::PERIOD_YEARLY ? $this->yearly_price : $this->monthly_price;
    }

    /**
     * @return array<string, mixed>
     */
    public function details(): array
    {
        return [...$this->only(self::DETAILS), 'has_qr' => $this->qr_path !== null];
    }
}
