<?php

namespace App\Models;

use App\Support\NepalDay;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a company of the cloud service may do, and until when. A company without one is not limited.
 */
class CompanyPlan extends Model
{
    public const STATUS_WAITING = 'waiting';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REFUSED = 'refused';

    /** An approved plan up to and including its last day. */
    public const STATE_OPEN = 'open';

    /** An approved plan after its last day: the books can be read, but not changed. */
    public const STATE_ENDED = 'ended';

    protected $fillable = [
        'company_id',
        'status',
        'ends_on',
        'refusal_reason',
        'reminded_days_before',
        'terms_accepted_by',
        'terms_accepted_at',
    ];

    protected function casts(): array
    {
        return [
            'ends_on' => 'immutable_date:Y-m-d',
            'terms_accepted_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return self::STATUS_WAITING|self::STATUS_REFUSED|self::STATE_OPEN|self::STATE_ENDED
     */
    public function state(): string
    {
        return match (true) {
            $this->status !== self::STATUS_APPROVED => $this->status,
            $this->ends_on !== null && $this->daysLeft() < 0 => self::STATE_ENDED,
            default => self::STATE_OPEN,
        };
    }

    /**
     * 0 on the last day, negative after it. Null without an end date.
     */
    public function daysLeft(): ?int
    {
        return $this->ends_on === null ? null : NepalDay::daysUntil($this->ends_on);
    }
}
