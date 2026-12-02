<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ItemController extends Controller
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    public function index(): JsonResponse
    {
        $items = Item::with([
            'defaultSalesTaxRate:id,code,name,rate,tax_type',
            'defaultPurchaseTaxRate:id,code,name,rate,tax_type',
            'revenueAccount:id,code,name',
            'expenseAccount:id,code,name',
        ])->orderBy('name')->get();

        return response()->json(['data' => $items]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sku' => ['required', 'string', 'max:40', 'unique:items,sku'],
            'name' => ['required', 'string', 'max:200'],
            'item_type' => ['required', 'in:service,product'],
            'unit' => ['required', 'string', 'max:40'],
            'default_sale_price' => ['required', 'numeric', 'min:0'],
            'default_purchase_price' => ['required', 'numeric', 'min:0'],
            'default_sales_tax_rate_id' => ['nullable', 'integer', 'exists:tax_rates,id'],
            'default_purchase_tax_rate_id' => ['nullable', 'integer', 'exists:tax_rates,id'],
            'default_vat_claimability' => ['required', 'in:full,partial,none'],
            'default_claimable_ratio' => ['required', 'numeric', 'min:0', 'max:1'],
            'revenue_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'expense_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'is_active' => ['boolean'],
            'description' => ['nullable', 'string'],
        ]);

        $item = Item::create($validated);
        $this->auditLogger->log('item.created', $item, null, $item->toArray());

        return response()->json(['data' => $item], 201);
    }

    public function update(Request $request, Item $item): JsonResponse
    {
        $validated = $request->validate([
            'sku' => ['sometimes', 'required', 'string', 'max:40', Rule::unique('items', 'sku')->ignore($item->id)],
            'name' => ['sometimes', 'required', 'string', 'max:200'],
            'item_type' => ['sometimes', 'required', 'in:service,product'],
            'unit' => ['sometimes', 'required', 'string', 'max:40'],
            'default_sale_price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'default_purchase_price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'default_sales_tax_rate_id' => ['nullable', 'integer', 'exists:tax_rates,id'],
            'default_purchase_tax_rate_id' => ['nullable', 'integer', 'exists:tax_rates,id'],
            'default_vat_claimability' => ['sometimes', 'required', 'in:full,partial,none'],
            'default_claimable_ratio' => ['sometimes', 'required', 'numeric', 'min:0', 'max:1'],
            'revenue_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'expense_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'is_active' => ['boolean'],
            'description' => ['nullable', 'string'],
        ]);

        $old = $item->toArray();
        $item->update($validated);
        $this->auditLogger->log('item.updated', $item, $old, $item->fresh()->toArray());

        return response()->json(['data' => $item->fresh()]);
    }
}
