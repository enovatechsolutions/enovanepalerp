<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CompanySetting;
use App\Models\FiscalYear;
use App\Models\FixedAsset;
use App\Models\FixedAssetDepreciationEntry;
use App\Services\FixedAssetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;

class FixedAssetController extends Controller
{
    public function __construct(private readonly FixedAssetService $assetService) {}

    public function index(Request $request): JsonResponse
    {
        $fyId = $request->integer('fiscal_year_id')
            ?: CompanySetting::current()?->active_fiscal_year_id
            ?: FiscalYear::orderByDesc('id')->value('id');

        $assets = FixedAsset::with([
            'assetAccount:id,code,name',
            'accumulatedDepAccount:id,code,name',
            'vendor:id,name',
            'fiscalYear:id,code',
        ])->orderByDesc('acquisition_date')->orderByDesc('id')->get();

        $depEntries = FixedAssetDepreciationEntry::with(['journalEntry:id,entry_number', 'fiscalYear:id,code'])
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->get();

        $schedule2 = $fyId
            ? $this->assetService->computeSchedule2TaxDepreciation((int) $fyId, $request->boolean('accelerated'))
            : null;

        return response()->json([
            'data' => $assets,
            'depreciation_entries' => $depEntries,
            'schedule_2' => $schedule2,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'tax_pool' => ['required', 'in:A,B,C,D,E'],
            'asset_account_id' => ['required', 'integer', 'exists:accounts,id'],
            'accumulated_dep_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'vendor_id' => ['nullable', 'integer', 'exists:vendors,id'],
            'purchase_invoice_id' => ['nullable', 'integer', 'exists:purchase_invoices,id'],
            'acquisition_date' => ['required', 'date'],
            'cost_npr' => ['required', 'numeric', 'gt:0'],
            'salvage_value_npr' => ['nullable', 'numeric', 'min:0'],
            'useful_life_years' => ['required', 'numeric', 'gt:0'],
            'post_acquisition_je' => ['boolean'],
            'bank_account_id' => ['nullable', 'required_if:post_acquisition_je,true', 'integer', 'exists:bank_accounts,id'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            return response()->json(['data' => $this->assetService->registerAsset($validated)], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function dispose(Request $request, FixedAsset $fixedAsset): JsonResponse
    {
        $validated = $request->validate([
            'disposal_date' => ['required', 'date'],
            'disposal_proceeds_npr' => ['required', 'numeric', 'min:0'],
            'post_disposal_je' => ['boolean'],
            'bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
        ]);

        try {
            return response()->json(['data' => $this->assetService->disposeAsset($fixedAsset, $validated)]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function updatePoolBalance(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'fiscal_year_id' => ['required', 'integer', 'exists:fiscal_years,id'],
            'tax_pool' => ['required', 'in:A,B,C,D,E'],
            'opening_wdv_npr' => ['nullable', 'numeric', 'min:0'],
            'unabsorbed_prior_additions_npr' => ['nullable', 'numeric', 'min:0'],
            'repair_expense_npr' => ['nullable', 'numeric', 'min:0'],
        ]);

        try {
            $pool = $this->assetService->upsertPoolBalance(
                $validated['fiscal_year_id'],
                $validated['tax_pool'],
                $validated
            );

            return response()->json(['data' => $pool]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function postDepreciation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'fiscal_year_id' => ['required', 'integer', 'exists:fiscal_years,id'],
            'entry_date' => ['required', 'date'],
            'fiscal_period_id' => ['nullable', 'integer', 'exists:fiscal_periods,id'],
            'fraction_of_year' => ['nullable', 'numeric', 'gt:0', 'lte:1'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $entry = $this->assetService->postAccountingDepreciation(
                $validated['fiscal_year_id'],
                $validated['entry_date'],
                $validated['fiscal_period_id'] ?? null,
                $validated['notes'] ?? null,
                isset($validated['fraction_of_year']) ? (string) $validated['fraction_of_year'] : '1.0000'
            );

            return response()->json(['data' => $entry], 201);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function schedule2(Request $request): JsonResponse
    {
        $fyId = $request->integer('fiscal_year_id')
            ?: CompanySetting::current()?->active_fiscal_year_id
            ?: FiscalYear::orderByDesc('id')->value('id');

        if (! $fyId) {
            return response()->json(['message' => 'No fiscal year found.'], 422);
        }

        return response()->json([
            'data' => $this->assetService->computeSchedule2TaxDepreciation((int) $fyId, $request->boolean('accelerated')),
        ]);
    }
}
