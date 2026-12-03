<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class ExpenseClaim extends Model
{
    public const TYPE_EMPLOYEE_REIMBURSEMENT = 'employee_reimbursement';

    public const TYPE_DIRECTOR_PERSONAL_PAYMENT = 'director_personal_payment';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_PARTIAL = 'partially_settled';

    public const STATUS_SETTLED = 'settled';

    public const STATUS_REVERSED = 'reversed';

    protected $fillable = [
        'claim_number',
        'claim_type',
        'employee_id',
        'user_id',
        'claimant_name',
        'claimant_pan',
        'claim_date',
        'bs_date',
        'vat_period',
        'title',
        'director_fund_source',
        'director_payment_ref',
        'taxable_amount_npr',
        'exempt_amount_npr',
        'input_vat_total_npr',
        'claimable_vat_amount_npr',
        'non_claimable_vat_amount_npr',
        'tds_amount_npr',
        'gross_amount_npr',
        'net_reimbursable_npr',
        'settled_amount_npr',
        'status',
        'has_ird_warnings',
        'ird_compliance_summary',
        'journal_entry_id',
        'approved_at',
        'approved_by',
        'created_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'claim_date' => 'date:Y-m-d',
            'taxable_amount_npr' => 'decimal:4',
            'exempt_amount_npr' => 'decimal:4',
            'input_vat_total_npr' => 'decimal:4',
            'claimable_vat_amount_npr' => 'decimal:4',
            'non_claimable_vat_amount_npr' => 'decimal:4',
            'tds_amount_npr' => 'decimal:4',
            'gross_amount_npr' => 'decimal:4',
            'net_reimbursable_npr' => 'decimal:4',
            'settled_amount_npr' => 'decimal:4',
            'has_ird_warnings' => 'boolean',
            'ird_compliance_summary' => 'array',
            'approved_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(ExpenseClaimItem::class);
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(ExpenseClaimSettlement::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
