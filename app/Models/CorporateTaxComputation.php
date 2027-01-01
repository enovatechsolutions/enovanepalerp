<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CorporateTaxComputation extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_FINALIZED = 'finalized';

    protected $fillable = [
        'fiscal_year_id',
        'corporate_tax_rate_percent',
        'it_export_concession_percent',
        'accelerated_depreciation_eligible',
        'brought_forward_loss_npr',
        'other_disallowed_expenses_npr',
        'tax_exempt_income_npr',
        'pollution_control_expense_npr',
        'rd_expense_npr',
        'donation_amount_npr',
        'computation_snapshot',
        'status',
        'provision_journal_entry_id',
        'finalized_at',
        'finalized_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'corporate_tax_rate_percent' => 'decimal:4',
            'it_export_concession_percent' => 'decimal:4',
            'accelerated_depreciation_eligible' => 'boolean',
            'brought_forward_loss_npr' => 'decimal:4',
            'other_disallowed_expenses_npr' => 'decimal:4',
            'tax_exempt_income_npr' => 'decimal:4',
            'pollution_control_expense_npr' => 'decimal:4',
            'rd_expense_npr' => 'decimal:4',
            'donation_amount_npr' => 'decimal:4',
            'computation_snapshot' => 'array',
            'finalized_at' => 'datetime',
        ];
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function provisionJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'provision_journal_entry_id');
    }

    /**
     * Without its posted provision the return is a draft again.
     */
    public function reopen(): void
    {
        $this->update([
            'provision_journal_entry_id' => null,
            'status' => self::STATUS_DRAFT,
            'finalized_at' => null,
            'finalized_by' => null,
        ]);
    }
}
