<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\FinancialReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinancialReportController extends Controller
{
    public function __construct(private readonly FinancialReportService $reportService) {}

    public function trialBalance(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
        ]);

        return response()->json([
            'data' => $this->reportService->trialBalance($validated['from_date'] ?? null, $validated['to_date'] ?? null),
        ]);
    }

    public function profitAndLoss(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date'],
        ]);

        return response()->json([
            'data' => $this->reportService->profitAndLoss($validated['from_date'], $validated['to_date']),
        ]);
    }

    public function balanceSheet(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'as_of_date' => ['required', 'date'],
        ]);

        return response()->json([
            'data' => $this->reportService->balanceSheet($validated['as_of_date']),
        ]);
    }

    public function cashFlow(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date'],
        ]);

        return response()->json([
            'data' => $this->reportService->cashFlowStatement($validated['from_date'], $validated['to_date']),
        ]);
    }
}
