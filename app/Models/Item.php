<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Item extends Model
{
    protected $fillable = [
        'sku',
        'name',
        'item_type',
        'unit',
        'default_sale_price',
        'default_purchase_price',
        'default_sales_tax_rate_id',
        'default_purchase_tax_rate_id',
        'default_vat_claimability',
        'default_claimable_ratio',
        'revenue_account_id',
        'expense_account_id',
        'is_active',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'default_sale_price' => 'decimal:4',
            'default_purchase_price' => 'decimal:4',
            'default_claimable_ratio' => 'decimal:4',
            'is_active' => 'boolean',
        ];
    }

    public function defaultSalesTaxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class, 'default_sales_tax_rate_id');
    }

    public function defaultPurchaseTaxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class, 'default_purchase_tax_rate_id');
    }

    public function revenueAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'revenue_account_id');
    }

    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'expense_account_id');
    }
}
