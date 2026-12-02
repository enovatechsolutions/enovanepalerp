<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\TdsCategory;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TdsCategoryController extends Controller
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    public function index(Request $request): JsonResponse
    {
        $query = TdsCategory::with('fiscalYear:id,code')->orderBy('code');

        if ($request->filled('effective_date')) {
            $query->effectiveOn($request->string('effective_date')->toString());
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40', 'unique:tds_categories,code'],
            'name' => ['required', 'string', 'max:150'],
            'section_ref' => ['required', 'string', 'max:40'],
            'rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'threshold_amount' => ['nullable', 'numeric', 'min:0'],
            'applies_to' => ['required', 'in:vendor,client,both'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'fiscal_year_id' => ['nullable', 'integer', 'exists:fiscal_years,id'],
            'is_active' => ['boolean'],
            'description' => ['nullable', 'string'],
        ]);

        $tds = TdsCategory::create([
            ...$validated,
            'threshold_amount' => $validated['threshold_amount'] ?? 0,
        ]);
        $this->auditLogger->log('tds_category.created', $tds, null, $tds->toArray());

        return response()->json(['data' => $tds->load('fiscalYear:id,code')], 201);
    }

    public function update(Request $request, TdsCategory $tdsCategory): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:40', Rule::unique('tds_categories', 'code')->ignore($tdsCategory->id)],
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'section_ref' => ['sometimes', 'required', 'string', 'max:40'],
            'rate' => ['sometimes', 'required', 'numeric', 'min:0', 'max:100'],
            'threshold_amount' => ['nullable', 'numeric', 'min:0'],
            'applies_to' => ['sometimes', 'required', 'in:vendor,client,both'],
            'effective_from' => ['sometimes', 'required', 'date'],
            'effective_to' => ['nullable', 'date'],
            'fiscal_year_id' => ['nullable', 'integer', 'exists:fiscal_years,id'],
            'is_active' => ['boolean'],
            'description' => ['nullable', 'string'],
        ]);

        $old = $tdsCategory->toArray();
        $tdsCategory->update($validated);
        $this->auditLogger->log('tds_category.updated', $tdsCategory, $old, $tdsCategory->fresh()->toArray());

        return response()->json(['data' => $tdsCategory->fresh('fiscalYear:id,code')]);
    }
}
