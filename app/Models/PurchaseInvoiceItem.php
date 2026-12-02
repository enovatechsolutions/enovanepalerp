<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseInvoiceItem extends Model
{
    protected $fillable = [
        'purchase_invoice_id',
        'item_id',
        'description',
        'quantity',
        'unit',
        'unit_price',
        'tax_rate_id',
        'tax_name_snapshot',
        'tax_rate_snapshot',
        'tax_type_snapshot',
        'vat_claimability',
        'claimable_ratio_snapshot',
        'line_subtotal',
        'tax_amount',
        'claimable_vat_amount',
        'non_claimable_vat_amount',
        'line_total',
        'base_line_subtotal',
        'base_tax_amount',
        'base_claimable_vat_amount',
        'base_non_claimable_vat_amount',
        'base_line_total',
        'expense_account_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'unit_price' => 'decimal:4',
            'tax_rate_snapshot' => 'decimal:4',
            'claimable_ratio_snapshot' => 'decimal:4',
            'line_subtotal' => 'decimal:4',
            'tax_amount' => 'decimal:4',
            'claimable_vat_amount' => 'decimal:4',
            'non_claimable_vat_amount' => 'decimal:4',
            'line_total' => 'decimal:4',
            'base_line_subtotal' => 'decimal:4',
            'base_tax_amount' => 'decimal:4',
            'base_claimable_vat_amount' => 'decimal:4',
            'base_non_claimable_vat_amount' => 'decimal:4',
            'base_line_total' => 'decimal:4',
        ];
    }

    public function purchaseInvoice(): BelongsTo
    {
        return $this->belongsTo(PurchaseInvoice::class);
    }

    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'expense_account_id');
    }
}
