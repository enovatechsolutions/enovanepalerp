<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\TaxRate;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TaxRateController extends Controller
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    public function index(Request $request): JsonResponse
    {
        $query = TaxRate::with('fiscalYear:id,code')->orderBy('code');

        if ($request->filled('effective_date')) {
            $query->effectiveOn($request->string('effective_date')->toString());
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40', 'unique:tax_rates,code'],
            'name' => ['required', 'string', 'max:120'],
            'tax_type' => ['required', 'in:vat_standard,vat_zero,vat_exempt'],
            'rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'fiscal_year_id' => ['nullable', 'integer', 'exists:fiscal_years,id'],
            'is_default_sales' => ['boolean'],
            'is_default_purchase' => ['boolean'],
            'is_active' => ['boolean'],
            'description' => ['nullable', 'string'],
        ]);

        $taxRate = TaxRate::create($validated);
        $this->auditLogger->log('tax_rate.created', $taxRate, null, $taxRate->toArray());

        return response()->json(['data' => $taxRate->load('fiscalYear:id,code')], 201);
    }

    public function update(Request $request, TaxRate $taxRate): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:40', Rule::unique('tax_rates', 'code')->ignore($taxRate->id)],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'tax_type' => ['sometimes', 'required', 'in:vat_standard,vat_zero,vat_exempt'],
            'rate' => ['sometimes', 'required', 'numeric', 'min:0', 'max:100'],
            'effective_from' => ['sometimes', 'required', 'date'],
            'effective_to' => ['nullable', 'date'],
            'fiscal_year_id' => ['nullable', 'integer', 'exists:fiscal_years,id'],
            'is_default_sales' => ['boolean'],
            'is_default_purchase' => ['boolean'],
            'is_active' => ['boolean'],
            'description' => ['nullable', 'string'],
        ]);

        $old = $taxRate->toArray();
        $taxRate->update($validated);
        $this->auditLogger->log('tax_rate.updated', $taxRate, $old, $taxRate->fresh()->toArray());

        return response()->json(['data' => $taxRate->fresh('fiscalYear:id,code')]);
    }
}
