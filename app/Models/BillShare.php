<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillShare extends Model
{
    protected $fillable = [
        'attachment_id',
        'sales_invoice_id',
        'shared_bill_id',
        'client_id',
        'recipient_name',
        'recipient_email',
        'share_token',
        'password_hash',
        'require_email_otp',
        'otp_code_hash',
        'otp_expires_at',
        'expires_at',
        'revoked_at',
        'view_count',
        'download_count',
        'last_viewed_at',
        'last_viewed_ip',
        'shared_by',
    ];

    protected $hidden = [
        'password_hash',
        'otp_code_hash',
    ];

    protected function casts(): array
    {
        return [
            'require_email_otp' => 'boolean',
            'otp_expires_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_viewed_at' => 'datetime',
            'view_count' => 'integer',
            'download_count' => 'integer',
        ];
    }

    public function attachment(): BelongsTo
    {
        return $this->belongsTo(Attachment::class);
    }

    public function salesInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class);
    }

    public function sharedBill(): BelongsTo
    {
        return $this->belongsTo(SharedBill::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function sharer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shared_by');
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isActive(): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired();
    }

    public function effectiveStatus(): string
    {
        if ($this->isRevoked()) {
            return 'revoked';
        }

        if ($this->isExpired()) {
            return 'expired';
        }

        return 'active';
    }
}
