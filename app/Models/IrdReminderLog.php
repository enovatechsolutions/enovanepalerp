<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IrdReminderLog extends Model
{
    public const TYPE_MONTHLY_25TH = 'monthly_25th';

    public const TYPE_MANUAL_TEST = 'manual_test';

    public const STATUS_SENT = 'sent';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'reminder_type',
        'bs_period',
        'bs_trigger_date',
        'bs_day',
        'sent_date',
        'recipient_emails',
        'summary_snapshot',
        'status',
        'error_message',
        'triggered_by',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'bs_day' => 'integer',
            'sent_date' => 'date:Y-m-d',
            'recipient_emails' => 'array',
            'summary_snapshot' => 'array',
            'sent_at' => 'datetime',
        ];
    }

    public function triggerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }
}
