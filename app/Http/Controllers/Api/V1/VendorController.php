<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Vendor;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class VendorController extends Controller
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    public function index(Request $request): JsonResponse
    {
        $query = Vendor::with('defaultTdsCategory:id,code,name,rate')->orderBy('name');

        if ($request->filled('search')) {
            $term = $request->string('search')->toString();
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhere('code', 'like', "%{$term}%")
                    ->orWhere('pan_number', 'like', "%{$term}%");
            });
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:30', 'unique:vendors,code'],
            'name' => ['required', 'string', 'max:200'],
            'vendor_type' => ['required', 'in:local_vat,local_pan,non_resident,government'],
            'is_vat_registered' => ['boolean'],
            'is_non_resident' => ['boolean'],
            'pan_number' => ['nullable', 'regex:/^\d{9}$/'],
            'vat_number' => ['nullable', 'regex:/^\d{9}$/'],
            'default_tds_category_id' => ['nullable', 'integer', 'exists:tds_categories,id'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:40'],
            'contact_person' => ['nullable', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'country' => ['required', 'string', 'max:100'],
            'currency_code' => ['required', 'string', 'size:3', 'exists:currencies,code'],
            'payment_terms_days' => ['integer', 'min:0', 'max:365'],
            'ap_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'is_active' => ['boolean'],
            'notes' => ['nullable', 'string'],
        ]);

        if (empty($validated['code'])) {
            $next = (Vendor::max('id') ?? 0) + 1;
            $validated['code'] = sprintf('VN-%04d', $next);
        }

        $vendor = Vendor::create($validated);
        $this->auditLogger->log('vendor.created', $vendor, null, $vendor->toArray());

        return response()->json(['data' => $vendor->load('defaultTdsCategory:id,code,name,rate')], 201);
    }

    public function show(Vendor $vendor): JsonResponse
    {
        return response()->json(['data' => $vendor->load(['defaultTdsCategory', 'apAccount'])]);
    }

    public function update(Request $request, Vendor $vendor): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:30', Rule::unique('vendors', 'code')->ignore($vendor->id)],
            'name' => ['sometimes', 'required', 'string', 'max:200'],
            'vendor_type' => ['sometimes', 'required', 'in:local_vat,local_pan,non_resident,government'],
            'is_vat_registered' => ['boolean'],
            'is_non_resident' => ['boolean'],
            'pan_number' => ['nullable', 'regex:/^\d{9}$/'],
            'vat_number' => ['nullable', 'regex:/^\d{9}$/'],
            'default_tds_category_id' => ['nullable', 'integer', 'exists:tds_categories,id'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:40'],
            'contact_person' => ['nullable', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'country' => ['sometimes', 'required', 'string', 'max:100'],
            'currency_code' => ['sometimes', 'required', 'string', 'size:3', 'exists:currencies,code'],
            'payment_terms_days' => ['integer', 'min:0', 'max:365'],
            'ap_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'is_active' => ['boolean'],
            'notes' => ['nullable', 'string'],
        ]);

        $old = $vendor->toArray();
        $vendor->update($validated);
        $this->auditLogger->log('vendor.updated', $vendor, $old, $vendor->fresh()->toArray());

        return response()->json(['data' => $vendor->fresh('defaultTdsCategory:id,code,name,rate')]);
    }
}
