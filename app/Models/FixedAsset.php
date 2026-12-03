<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FixedAsset extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_DISPOSED = 'disposed';

    protected $fillable = [
        'asset_code',
        'name',
        'tax_pool',
        'asset_account_id',
        'accumulated_dep_account_id',
        'vendor_id',
        'purchase_invoice_id',
        'acquisition_date',
        'bs_date',
        'vat_period',
        'fiscal_year_id',
        'cost_npr',
        'salvage_value_npr',
        'useful_life_years',
        'absorption_thirds',
        'accumulated_accounting_dep_npr',
        'disposal_date',
        'disposal_bs_date',
        'disposal_fiscal_year_id',
        'disposal_proceeds_npr',
        'status',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'acquisition_date' => 'date:Y-m-d',
            'disposal_date' => 'date:Y-m-d',
            'cost_npr' => 'decimal:4',
            'salvage_value_npr' => 'decimal:4',
            'useful_life_years' => 'decimal:2',
            'absorption_thirds' => 'integer',
            'accumulated_accounting_dep_npr' => 'decimal:4',
            'disposal_proceeds_npr' => 'decimal:4',
        ];
    }

    public function assetAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'asset_account_id');
    }

    public function accumulatedDepAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'accumulated_dep_account_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function purchaseInvoice(): BelongsTo
    {
        return $this->belongsTo(PurchaseInvoice::class);
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }
}
