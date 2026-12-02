<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class VatReturn extends Model
{
    protected $fillable = [
        'fiscal_year_id',
        'fiscal_period_id',
        'bs_period',
        'opening_credit_npr',
        'local_taxable_sales_npr',
        'export_sales_npr',
        'exempt_sales_npr',
        'output_vat_npr',
        'reverse_charge_output_vat_npr',
        'sales_adjustment_vat_npr',
        'taxable_purchases_npr',
        'import_purchases_npr',
        'exempt_purchases_npr',
        'claimable_input_vat_npr',
        'non_claimable_input_vat_npr',
        'purchase_adjustment_vat_npr',
        'net_vat_npr',
        'closing_credit_npr',
        'status',
        'finalized_by',
        'finalized_at',
        'snapshot_payload',
        'notes',
        'ird_submission_no',
        'payment_voucher_no',
        'payment_date',
        'bank_account_id',
        'settlement_journal_entry_id',
        'settlement_status',
    ];

    protected function casts(): array
    {
        return [
            'opening_credit_npr' => 'decimal:4',
            'local_taxable_sales_npr' => 'decimal:4',
            'export_sales_npr' => 'decimal:4',
            'exempt_sales_npr' => 'decimal:4',
            'output_vat_npr' => 'decimal:4',
            'reverse_charge_output_vat_npr' => 'decimal:4',
            'sales_adjustment_vat_npr' => 'decimal:4',
            'taxable_purchases_npr' => 'decimal:4',
            'import_purchases_npr' => 'decimal:4',
            'exempt_purchases_npr' => 'decimal:4',
            'claimable_input_vat_npr' => 'decimal:4',
            'non_claimable_input_vat_npr' => 'decimal:4',
            'purchase_adjustment_vat_npr' => 'decimal:4',
            'net_vat_npr' => 'decimal:4',
            'closing_credit_npr' => 'decimal:4',
            'finalized_at' => 'datetime',
            'payment_date' => 'date:Y-m-d',
            'snapshot_payload' => 'array',
        ];
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function fiscalPeriod(): BelongsTo
    {
        return $this->belongsTo(FiscalPeriod::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function settlementJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'settlement_journal_entry_id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
