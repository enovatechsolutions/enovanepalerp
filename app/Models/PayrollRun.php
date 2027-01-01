<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class PayrollRun extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_PARTIALLY_PAID = 'partially_paid';

    public const STATUS_PAID = 'paid';

    public const STATUS_REVERSED = 'reversed';

    public const APPROVED_STATUSES = [self::STATUS_APPROVED, self::STATUS_PARTIALLY_PAID, self::STATUS_PAID];

    protected $fillable = [
        'payroll_number',
        'fiscal_year_id',
        'fiscal_period_id',
        'bs_period',
        'run_date',
        'bs_date',
        'status',
        'total_gross_npr',
        'total_employee_deductions_npr',
        'total_tax_deducted_npr',
        'total_employer_ssf_npr',
        'total_employer_pf_gratuity_npr',
        'total_net_payable_npr',
        'total_paid_npr',
        'journal_entry_id',
        'created_by',
        'approved_by',
        'approved_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'run_date' => 'date:Y-m-d',
            'total_gross_npr' => 'decimal:4',
            'total_employee_deductions_npr' => 'decimal:4',
            'total_tax_deducted_npr' => 'decimal:4',
            'total_employer_ssf_npr' => 'decimal:4',
            'total_employer_pf_gratuity_npr' => 'decimal:4',
            'total_net_payable_npr' => 'decimal:4',
            'total_paid_npr' => 'decimal:4',
            'approved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $run) {
            if ($run->getOriginal('status') !== self::STATUS_DRAFT) {
                $allowed = ['status', 'total_paid_npr', 'updated_at'];
                $disallowed = array_diff(array_keys($run->getDirty()), $allowed);
                if (! empty($disallowed)) {
                    throw new LogicException('Approved payroll runs cannot be edited directly. Use a reversal entry instead.');
                }
            }
        });

        static::deleting(function (self $run) {
            if ($run->status !== self::STATUS_DRAFT) {
                throw new LogicException('Approved payroll runs cannot be deleted.');
            }
        });
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function fiscalPeriod(): BelongsTo
    {
        return $this->belongsTo(FiscalPeriod::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PayrollItem::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
