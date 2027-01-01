<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\NepalVatReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LogicException;

class VatReportController extends Controller
{
    public function __construct(private readonly NepalVatReportService $vatService) {}

    public function schedule9(Request $request): JsonResponse
    {
        $validated = $request->validate(['vat_period' => ['required', 'regex:/^\d{4}-\d{2}$/']]);

        return response()->json(['data' => $this->vatService->schedule9SalesRegister($validated['vat_period'])]);
    }

    public function schedule8(Request $request): JsonResponse
    {
        $validated = $request->validate(['vat_period' => ['required', 'regex:/^\d{4}-\d{2}$/']]);

        return response()->json(['data' => $this->vatService->schedule8PurchaseRegister($validated['vat_period'])]);
    }

    public function schedule7And10(Request $request): JsonResponse
    {
        $validated = $request->validate(['vat_period' => ['required', 'regex:/^\d{4}-\d{2}$/']]);

        return response()->json(['data' => $this->vatService->schedule7And10($validated['vat_period'])]);
    }

    public function irdPortalSummary(Request $request): JsonResponse
    {
        $validated = $request->validate(['vat_period' => ['required', 'regex:/^\d{4}-\d{2}$/']]);

        return response()->json(['data' => $this->vatService->irdPortalFilingPack($validated['vat_period'])]);
    }

    public function finalizeSchedule10(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'vat_period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'ird_submission_no' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $vatReturn = $this->vatService->finalizeSchedule10(
                $validated['vat_period'],
                $validated['notes'] ?? null,
                $validated['ird_submission_no'] ?? null,
            );

            return response()->json(['data' => $vatReturn], 201);
        } catch (LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function settleSchedule10(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'vat_period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'payment_date' => ['required', 'date'],
            'bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'ird_submission_no' => ['nullable', 'string', 'max:80'],
            'payment_voucher_no' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $vatReturn = $this->vatService->settleVatReturn($validated['vat_period'], $validated);

            return response()->json(['data' => $vatReturn]);
        } catch (\InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function updateReference(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'vat_period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'ird_submission_no' => ['nullable', 'string', 'max:80'],
            'payment_voucher_no' => ['nullable', 'string', 'max:80'],
        ]);

        try {
            $vatReturn = $this->vatService->updateFilingReference($validated['vat_period'], $validated);

            return response()->json(['data' => $vatReturn]);
        } catch (LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
