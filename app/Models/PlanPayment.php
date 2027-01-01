<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A deposit slip that a company sent for its plan. The amount is the price on the day it was sent.
 */
class PlanPayment extends Model
{
    use HasUlids;

    public const PERIOD_MONTHLY = 'monthly';

    public const PERIOD_YEARLY = 'yearly';

    public const STATUS_WAITING = 'waiting';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REFUSED = 'refused';

    protected $fillable = [
        'company_id',
        'period',
        'amount',
        'status',
        'slip_path',
        'refusal_reason',
        'paid_until',
        'submitted_by',
        'decided_by',
        'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_until' => 'immutable_date:Y-m-d',
            'decided_at' => 'datetime',
        ];
    }

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * What both sides see. The slip itself is read through its own address.
     *
     * @return array{id: string, period: string, amount: string, status: string, refusal_reason: ?string, paid_until: ?string, created_at: string}
     */
    public function details(): array
    {
        return [
            'id' => $this->ulid,
            ...$this->only(['period', 'amount', 'status', 'refusal_reason']),
            'paid_until' => $this->paid_until?->toDateString(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
