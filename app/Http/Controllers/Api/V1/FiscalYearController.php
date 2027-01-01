<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\FiscalPeriod;
use App\Models\FiscalYear;
use App\Services\AuditLogger;
use App\Services\FiscalYearService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FiscalYearController extends Controller
{
    public function __construct(
        private readonly FiscalYearService $fiscalYearService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(): JsonResponse
    {
        $years = FiscalYear::with('periods')->orderByDesc('start_bs_year')->get();

        return response()->json(['data' => $years]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'start_bs_year' => ['required', 'integer', 'between:'.FiscalYearService::FIRST_START_YEAR.','.FiscalYearService::LAST_START_YEAR],
            'activate' => ['boolean'],
        ]);

        $code = sprintf('%04d/%02d', $validated['start_bs_year'], ($validated['start_bs_year'] + 1) % 100);
        if (FiscalYear::where('code', $code)->exists()) {
            return response()->json(['message' => "Fiscal year {$code} already exists."], 422);
        }

        $fy = $this->fiscalYearService->createFiscalYear(
            (int) $validated['start_bs_year'],
            (bool) ($validated['activate'] ?? false),
        );

        return response()->json(['data' => $fy], 201);
    }

    public function activate(FiscalYear $fiscalYear): JsonResponse
    {
        if ($fiscalYear->is_closed) {
            return response()->json(['message' => 'Cannot activate a closed fiscal year.'], 422);
        }

        $fy = $this->fiscalYearService->activate($fiscalYear);

        return response()->json(['data' => $fy]);
    }

    public function togglePeriodLock(Request $request, FiscalPeriod $fiscalPeriod): JsonResponse
    {
        $validated = $request->validate([
            'is_closed' => ['sometimes', 'boolean'],
            'is_vat_locked' => ['sometimes', 'boolean'],
        ]);

        $old = $fiscalPeriod->only(['is_closed', 'is_vat_locked']);
        $fiscalPeriod->update($validated);
        $this->auditLogger->log('fiscal_period.lock_updated', $fiscalPeriod, $old, $fiscalPeriod->only(['is_closed', 'is_vat_locked']));

        return response()->json(['data' => $fiscalPeriod->fresh()]);
    }
}
