<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExpenseClaimItem extends Model
{
    public const INVOICE_FULL_TAX = 'full_tax_invoice';

    public const INVOICE_ABBREVIATED_TAX = 'abbreviated_tax_invoice';

    public const INVOICE_PAN_BILL = 'pan_bill';

    public const INVOICE_NO_BILL = 'no_bill';

    protected $fillable = [
        'expense_claim_id',
        'expense_date',
        'bs_date',
        'vat_period',
        'expense_account_id',
        'vendor_id',
        'vendor_name',
        'vendor_pan',
        'vendor_invoice_no',
        'invoice_type',
        'buyer_pan_matches_company',
        'payment_method_by_claimant',
        'cash_exception_reason',
        'is_personal_expense',
        'description',
        'subtotal_npr',
        'tax_rate_id',
        'tax_rate_snapshot',
        'vat_amount_npr',
        'vat_claimability',
        'claimable_ratio_snapshot',
        'claimable_vat_npr',
        'non_claimable_vat_npr',
        'tds_category_id',
        'tds_rate_snapshot',
        'tds_amount_npr',
        'gross_amount_npr',
        'net_reimbursable_npr',
        'is_tax_deductible',
        'ird_flags',
    ];

    protected function casts(): array
    {
        return [
            'expense_date' => 'date:Y-m-d',
            'buyer_pan_matches_company' => 'boolean',
            'is_personal_expense' => 'boolean',
            'subtotal_npr' => 'decimal:4',
            'tax_rate_snapshot' => 'decimal:4',
            'vat_amount_npr' => 'decimal:4',
            'claimable_ratio_snapshot' => 'decimal:4',
            'claimable_vat_npr' => 'decimal:4',
            'non_claimable_vat_npr' => 'decimal:4',
            'tds_rate_snapshot' => 'decimal:4',
            'tds_amount_npr' => 'decimal:4',
            'gross_amount_npr' => 'decimal:4',
            'net_reimbursable_npr' => 'decimal:4',
            'is_tax_deductible' => 'boolean',
            'ird_flags' => 'array',
        ];
    }

    public function expenseClaim(): BelongsTo
    {
        return $this->belongsTo(ExpenseClaim::class);
    }

    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'expense_account_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function taxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class);
    }

    public function tdsCategory(): BelongsTo
    {
        return $this->belongsTo(TdsCategory::class);
    }

    /**
     * Morph compatibility with TdsEntry::party so e-TDS registers resolve vendor details.
     */
    public function getNameAttribute(): string
    {
        return $this->vendor_name;
    }

    public function getPanNumberAttribute(): ?string
    {
        return $this->vendor_pan;
    }
}
