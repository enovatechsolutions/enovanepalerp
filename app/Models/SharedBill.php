<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class SharedBill extends Model
{
    protected $fillable = [
        'title',
        'reference_no',
        'bill_date',
        'bs_date',
        'bs_period',
        'client_id',
        'recipient_name',
        'recipient_email',
        'amount_npr',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'bill_date' => 'date:Y-m-d',
            'amount_npr' => 'decimal:4',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /**
     * Deleting a shared bill also deletes its attachments, so one file from someone else is enough to say no.
     */
    public function belongsOnlyTo(User $user): bool
    {
        return $this->created_by === $user->id
            && $this->attachments->every(fn (Attachment $attachment): bool => $attachment->uploaded_by === $user->id);
    }

    public function shares(): HasMany
    {
        return $this->hasMany(BillShare::class, 'shared_bill_id');
    }

    public function latestShare(): HasOne
    {
        return $this->hasOne(BillShare::class, 'shared_bill_id')->latestOfMany();
    }
}
