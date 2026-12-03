<?php

namespace App\Services;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\FiscalPeriod;
use App\Models\FiscalYear;
use App\Models\FixedAsset;
use App\Models\FixedAssetDepreciationEntry;
use App\Models\TaxPoolBalance;
use App\Support\BikramSambatCalendar;
use App\Support\Money;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class FixedAssetService
{
    /**
     * ITA 2058 Schedule 2 pool definitions.
     *
     * @var array<string, array{label: string, rate_percent: string, method: string}>
     */
    public const POOLS = [
        'A' => ['label' => 'Pool A — Buildings & Permanent Structures', 'rate_percent' => '5.0000', 'method' => 'diminishing_balance'],
        'B' => ['label' => 'Pool B — Computers, Furniture & Office Equipment', 'rate_percent' => '25.0000', 'method' => 'diminishing_balance'],
        'C' => ['label' => 'Pool C — Automobiles, Buses & Mini-Buses', 'rate_percent' => '20.0000', 'method' => 'diminishing_balance'],
        'D' => ['label' => 'Pool D — Construction, Plant, Machinery & Other', 'rate_percent' => '15.0000', 'method' => 'diminishing_balance'],
        'E' => ['label' => 'Pool E — Intangible Assets & Software Licenses', 'rate_percent' => '0.0000', 'method' => 'straight_line'],
    ];

    public const REPAIR_CAP_PERCENT = '7.00';

    public function __construct(
        private readonly JournalPostingService $journalService,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Register a fixed asset and compute its ITA 2058 Schedule 2 BS absorption fraction (3/3, 2/3, 1/3).
     *
     * @param  array<string, mixed>  $data
     */
    public function registerAsset(array $data): FixedAsset
    {
        return DB::transaction(function () use ($data) {
            $pool = strtoupper((string) $data['tax_pool']);
            if (! array_key_exists($pool, self::POOLS)) {
                throw new InvalidArgumentException("Invalid ITA 2058 tax pool: {$pool}. Must be A, B, C, D, or E.");
            }

            $assetAccount = Account::findOrFail($data['asset_account_id']);
            if ($assetAccount->type !== Account::TYPE_ASSET || $assetAccount->sub_type === 'header') {
                throw new InvalidArgumentException('Asset account must be a postable Asset COA account.');
            }

            $accumDepAccount = ! empty($data['accumulated_dep_account_id'])
                ? Account::findOrFail($data['accumulated_dep_account_id'])
                : Account::where('code', '1590')->first();

            $acqDate = (string) $data['acquisition_date'];
            $bs = BikramSambatCalendar::adToBs($acqDate);

            $period = FiscalPeriod::with('fiscalYear')
                ->where('start_date', '<=', $acqDate)
                ->where('end_date', '>=', $acqDate)
                ->first();

            $fy = $period?->fiscalYear
                ?? FiscalYear::where('start_date', '<=', $acqDate)->where('end_date', '>=', $acqDate)->first()
                ?? throw new InvalidArgumentException("No fiscal year configured covering acquisition date {$acqDate}.");

            $absorptionThirds = self::absorptionThirdsForBsMonth((int) $bs['month']);
            $cost = Money::round((string) $data['cost_npr'], 2);
            if (Money::lte($cost, '0')) {
                throw new InvalidArgumentException('Asset cost must be greater than zero.');
            }

            $salvage = Money::round((string) ($data['salvage_value_npr'] ?? '0'), 2);
            if (Money::gte($salvage, $cost)) {
                throw new InvalidArgumentException('Salvage value must be less than asset cost.');
            }

            $usefulLife = (string) ($data['useful_life_years'] ?? '5.00');
            if ((float) $usefulLife <= 0) {
                throw new InvalidArgumentException('Useful life (years) must be positive.');
            }

            $asset = FixedAsset::create([
                'asset_code' => $this->nextAssetCode($bs['year']),
                'name' => (string) $data['name'],
                'tax_pool' => $pool,
                'asset_account_id' => $assetAccount->id,
                'accumulated_dep_account_id' => $accumDepAccount?->id,
                'vendor_id' => $data['vendor_id'] ?? null,
                'purchase_invoice_id' => $data['purchase_invoice_id'] ?? null,
                'acquisition_date' => $acqDate,
                'bs_date' => $bs['formatted'],
                'vat_period' => $bs['vat_period'],
                'fiscal_year_id' => $fy->id,
                'cost_npr' => Money::normalize($cost, 4),
                'salvage_value_npr' => Money::normalize($salvage, 4),
                'useful_life_years' => $usefulLife,
                'absorption_thirds' => $absorptionThirds,
                'accumulated_accounting_dep_npr' => '0.0000',
                'status' => FixedAsset::STATUS_ACTIVE,
                'notes' => $data['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            if (! empty($data['post_acquisition_je'])) {
                $bank = BankAccount::findOrFail($data['bank_account_id']);
                $this->journalService->createAndPost(
                    entryDate: $acqDate,
                    description: "Fixed Asset Acquisition {$asset->asset_code}: {$asset->name} (Pool {$pool})",
                    lines: [
                        [
                            'account_id' => $assetAccount->id,
                            'vendor_id' => $asset->vendor_id,
                            'description' => "Capitalize {$asset->asset_code} — {$asset->name}",
                            'debit_npr' => $cost,
                            'credit_npr' => '0',
                        ],
                        [
                            'account_id' => $bank->coa_account_id,
                            'vendor_id' => $asset->vendor_id,
                            'description' => "Asset payment via {$bank->account_name}",
                            'debit_npr' => '0',
                            'credit_npr' => $cost,
                        ],
                    ],
                    sourceType: FixedAsset::class,
                    sourceId: $asset->id,
                );
            }

            $this->auditLogger->log('fixed_asset.registered', $asset, null, [
                'asset_code' => $asset->asset_code,
                'tax_pool' => $pool,
                'cost_npr' => $cost,
                'absorption_thirds' => $absorptionThirds,
            ]);

            return $asset->load(['assetAccount:id,code,name', 'accumulatedDepAccount:id,code,name', 'vendor:id,name', 'fiscalYear:id,code']);
        });
    }

    /**
     * Dispose a fixed asset, recording proceeds for ITA Schedule 2 pool deduction and optional accounting JE.
     *
     * @param  array<string, mixed>  $data
     */
    public function disposeAsset(FixedAsset $asset, array $data): FixedAsset
    {
        return DB::transaction(function () use ($asset, $data) {
            $locked = FixedAsset::lockForUpdate()->findOrFail($asset->id);
            if ($locked->status === FixedAsset::STATUS_DISPOSED) {
                throw new LogicException("Asset {$locked->asset_code} is already disposed.");
            }

            $disposalDate = (string) $data['disposal_date'];
            $bs = BikramSambatCalendar::adToBs($disposalDate);
            $fy = FiscalYear::where('start_date', '<=', $disposalDate)
                ->where('end_date', '>=', $disposalDate)
                ->first()
                ?? throw new InvalidArgumentException("No fiscal year covers disposal date {$disposalDate}.");

            $proceeds = Money::round((string) ($data['disposal_proceeds_npr'] ?? '0'), 2);
            if (Money::lt($proceeds, '0')) {
                throw new InvalidArgumentException('Disposal proceeds cannot be negative.');
            }

            if (! empty($data['post_disposal_je'])) {
                $bank = ! empty($data['bank_account_id']) ? BankAccount::findOrFail($data['bank_account_id']) : null;
                if (Money::gt($proceeds, '0') && ! $bank) {
                    throw new InvalidArgumentException('Bank / Cash account is required when posting disposal proceeds > 0.');
                }

                $accumDep = Money::round((string) $locked->accumulated_accounting_dep_npr, 2);
                $cost = Money::round((string) $locked->cost_npr, 2);
                $bookNbv = Money::sub($cost, $accumDep, 2);
                $gainOrLoss = Money::sub($proceeds, $bookNbv, 2); // positive = gain, negative = loss

                $gainLossAccId = Account::where('code', '5220')->value('id')
                    ?? throw new LogicException('Account 5220 (Gain/Loss on Disposal of Fixed Assets) is missing.');
                $accumDepAccId = $locked->accumulated_dep_account_id
                    ?? Account::where('code', '1590')->value('id')
                    ?? throw new LogicException('Accumulated Depreciation account 1590 is missing.');

                $lines = [];
                if (Money::gt($proceeds, '0') && $bank) {
                    $lines[] = [
                        'account_id' => $bank->coa_account_id,
                        'description' => "Disposal proceeds — {$locked->asset_code}",
                        'debit_npr' => $proceeds,
                        'credit_npr' => '0',
                    ];
                }
                if (Money::gt($accumDep, '0')) {
                    $lines[] = [
                        'account_id' => $accumDepAccId,
                        'description' => "Clear accumulated dep — {$locked->asset_code}",
                        'debit_npr' => $accumDep,
                        'credit_npr' => '0',
                    ];
                }
                if (Money::lt($gainOrLoss, '0')) {
                    $lines[] = [
                        'account_id' => $gainLossAccId,
                        'description' => "Loss on disposal — {$locked->asset_code}",
                        'debit_npr' => ltrim($gainOrLoss, '-'),
                        'credit_npr' => '0',
                    ];
                }
                $lines[] = [
                    'account_id' => $locked->asset_account_id,
                    'description' => "Derecognize cost — {$locked->asset_code}",
                    'debit_npr' => '0',
                    'credit_npr' => $cost,
                ];
                if (Money::gt($gainOrLoss, '0')) {
                    $lines[] = [
                        'account_id' => $gainLossAccId,
                        'description' => "Gain on disposal — {$locked->asset_code}",
                        'debit_npr' => '0',
                        'credit_npr' => $gainOrLoss,
                    ];
                }

                $this->journalService->createAndPost(
                    entryDate: $disposalDate,
                    description: "Asset Disposal {$locked->asset_code}: {$locked->name}",
                    lines: $lines,
                    sourceType: FixedAsset::class,
                    sourceId: $locked->id,
                );
            }

            $locked->update([
                'disposal_date' => $disposalDate,
                'disposal_bs_date' => $bs['formatted'],
                'disposal_fiscal_year_id' => $fy->id,
                'disposal_proceeds_npr' => Money::normalize($proceeds, 4),
                'status' => FixedAsset::STATUS_DISPOSED,
            ]);

            $this->auditLogger->log('fixed_asset.disposed', $locked, null, [
                'asset_code' => $locked->asset_code,
                'disposal_date' => $disposalDate,
                'proceeds_npr' => $proceeds,
            ]);

            return $locked->fresh(['assetAccount:id,code,name', 'accumulatedDepAccount:id,code,name']);
        });
    }

    /**
     * Save opening WDV / unabsorbed prior additions / pool repair expense override for a fiscal year pool.
     *
     * @param  array<string, mixed>  $data
     */
    public function upsertPoolBalance(int $fiscalYearId, string $pool, array $data): TaxPoolBalance
    {
        $pool = strtoupper($pool);
        if (! array_key_exists($pool, self::POOLS)) {
            throw new InvalidArgumentException("Invalid tax pool {$pool}.");
        }
        FiscalYear::findOrFail($fiscalYearId);

        return TaxPoolBalance::updateOrCreate(
            ['fiscal_year_id' => $fiscalYearId, 'tax_pool' => $pool],
            [
                'opening_wdv_npr' => Money::normalize((string) ($data['opening_wdv_npr'] ?? '0'), 4),
                'unabsorbed_prior_additions_npr' => Money::normalize((string) ($data['unabsorbed_prior_additions_npr'] ?? '0'), 4),
                'repair_expense_npr' => Money::normalize((string) ($data['repair_expense_npr'] ?? '0'), 4),
            ]
        );
    }

    /**
     * Post annual/period Straight-Line Accounting Depreciation (Dr 5200 / Cr 1590).
     */
    public function postAccountingDepreciation(
        int $fiscalYearId,
        string $entryDate,
        ?int $fiscalPeriodId = null,
        ?string $notes = null,
        string $fractionOfYear = '1.0000',
    ): FixedAssetDepreciationEntry {
        return DB::transaction(function () use ($fiscalYearId, $entryDate, $fiscalPeriodId, $notes, $fractionOfYear) {
            $fy = FiscalYear::findOrFail($fiscalYearId);
            $bs = BikramSambatCalendar::adToBs($entryDate);

            $depExpenseAccId = Account::where('code', '5200')->value('id')
                ?? throw new LogicException('Account 5200 (Depreciation Expense) is missing.');
            $defaultAccumId = Account::where('code', '1590')->value('id')
                ?? throw new LogicException('Account 1590 (Accumulated Depreciation) is missing.');

            $assets = FixedAsset::where('status', FixedAsset::STATUS_ACTIVE)
                ->where('acquisition_date', '<=', $entryDate)
                ->lockForUpdate()
                ->get();

            $byAccumAccount = [];
            $totalDep = '0.00';

            foreach ($assets as $asset) {
                $depreciableCost = Money::sub((string) $asset->cost_npr, (string) $asset->salvage_value_npr, 2);
                $remainingNbv = Money::sub($depreciableCost, (string) $asset->accumulated_accounting_dep_npr, 2);
                if (Money::lte($remainingNbv, '0')) {
                    continue;
                }

                $annualDep = bcdiv($depreciableCost, (string) $asset->useful_life_years, 4);
                $charge = Money::round(bcmul($annualDep, $fractionOfYear, 4), 2);
                if (Money::gt($charge, $remainingNbv)) {
                    $charge = $remainingNbv;
                }
                if (Money::lte($charge, '0')) {
                    continue;
                }

                $asset->update([
                    'accumulated_accounting_dep_npr' => Money::normalize(
                        Money::add((string) $asset->accumulated_accounting_dep_npr, $charge, 2),
                        4
                    ),
                ]);

                $accumAccId = $asset->accumulated_dep_account_id ?? $defaultAccumId;
                $byAccumAccount[$accumAccId] = Money::add($byAccumAccount[$accumAccId] ?? '0.00', $charge, 2);
                $totalDep = Money::add($totalDep, $charge, 2);
            }

            if (Money::lte($totalDep, '0')) {
                throw new LogicException('No active depreciable fixed assets have remaining depreciable value.');
            }

            $jeLines = [
                [
                    'account_id' => $depExpenseAccId,
                    'description' => "Accounting Depreciation — FY {$fy->code} ({$bs['formatted']})",
                    'debit_npr' => $totalDep,
                    'credit_npr' => '0',
                ],
            ];

            foreach ($byAccumAccount as $accumAccId => $amt) {
                $jeLines[] = [
                    'account_id' => $accumAccId,
                    'description' => "Accumulated Depreciation — FY {$fy->code}",
                    'debit_npr' => '0',
                    'credit_npr' => $amt,
                ];
            }

            $je = $this->journalService->createAndPost(
                entryDate: $entryDate,
                description: "Fixed Asset Accounting Depreciation ({$fy->code})",
                lines: $jeLines,
                sourceType: FixedAsset::class,
                sourceId: $fy->id,
            );

            $record = FixedAssetDepreciationEntry::create([
                'fiscal_year_id' => $fy->id,
                'fiscal_period_id' => $fiscalPeriodId,
                'entry_date' => $entryDate,
                'bs_date' => $bs['formatted'],
                'total_accounting_dep_npr' => Money::normalize($totalDep, 4),
                'journal_entry_id' => $je->id,
                'status' => 'posted',
                'notes' => $notes,
                'created_by' => Auth::id(),
            ]);

            $this->auditLogger->log('fixed_asset.depreciation_posted', $record, null, [
                'fiscal_year' => $fy->code,
                'total_accounting_dep_npr' => $totalDep,
                'journal_entry_id' => $je->id,
            ]);

            return $record->load('journalEntry:id,entry_number');
        });
    }

    /**
     * Compute the official ITA 2058 Schedule 2 Tax Depreciation & Section 16 (7%) Repair Schedule for a Fiscal Year.
     *
     * @return array<string, mixed>
     */
    public function computeSchedule2TaxDepreciation(int $fiscalYearId, bool $acceleratedOneThird = false): array
    {
        $fy = FiscalYear::findOrFail($fiscalYearId);
        $priorFy = FiscalYear::where('end_date', '<', $fy->start_date)
            ->orderByDesc('end_date')
            ->first();

        $priorSchedule = $priorFy
            ? $this->computeSchedule2TaxDepreciation($priorFy->id, $acceleratedOneThird)
            : null;
        $priorPoolsByCode = $priorSchedule
            ? collect($priorSchedule['pools'])->keyBy('pool')
            : collect();

        $savedConfigs = TaxPoolBalance::where('fiscal_year_id', $fy->id)->get()->keyBy('tax_pool');
        $fyAssets = FixedAsset::where('fiscal_year_id', $fy->id)->get();
        $fyDisposals = FixedAsset::where('disposal_fiscal_year_id', $fy->id)->get();

        $pools = [];
        $totalTaxDep = '0.00';
        $totalAllowableRepair = '0.00';
        $totalExcessRepairCap = '0.00';
        $totalBalancingIncome = '0.00';

        foreach (self::POOLS as $poolCode => $meta) {
            $cfg = $savedConfigs->get($poolCode);
            $priorPool = $priorPoolsByCode->get($poolCode);

            $hasExplicitOpening = $cfg && (
                Money::gt((string) $cfg->opening_wdv_npr, '0')
                || Money::gt((string) $cfg->unabsorbed_prior_additions_npr, '0')
            );

            $openingWdv = $hasExplicitOpening
                ? Money::round((string) $cfg->opening_wdv_npr, 2)
                : ($priorPool ? $priorPool['closing_wdv_npr'] : '0.00');

            $priorUnabsorbed = $hasExplicitOpening
                ? Money::round((string) $cfg->unabsorbed_prior_additions_npr, 2)
                : ($priorPool ? Money::add($priorPool['unabsorbed_additions_npr'], $priorPool['excess_repair_capitalized_npr'], 2) : '0.00');

            $effectiveOpeningBase = Money::add($openingWdv, $priorUnabsorbed, 2);

            $poolAdditions = $fyAssets->where('tax_pool', $poolCode);
            $totalAdditionsCost = '0.00';
            $absorbedAdditions = '0.00';
            $unabsorbedAdditions = '0.00';

            foreach ($poolAdditions as $asset) {
                $cost = Money::round((string) $asset->cost_npr, 2);
                $thirds = (int) $asset->absorption_thirds;
                $absorbed = $thirds === 3
                    ? $cost
                    : Money::round(bcdiv(bcmul($cost, (string) $thirds, 4), '3', 4), 2);
                $unabsorbed = Money::sub($cost, $absorbed, 2);

                $totalAdditionsCost = Money::add($totalAdditionsCost, $cost, 2);
                $absorbedAdditions = Money::add($absorbedAdditions, $absorbed, 2);
                $unabsorbedAdditions = Money::add($unabsorbedAdditions, $unabsorbed, 2);
            }

            $disposalProceeds = Money::sum(
                $fyDisposals->where('tax_pool', $poolCode)->pluck('disposal_proceeds_npr')->all(),
                2
            );

            $rawBase = Money::sub(Money::add($effectiveOpeningBase, $absorbedAdditions, 2), $disposalProceeds, 2);
            $balancingIncome = Money::lt($rawBase, '0') ? ltrim($rawBase, '-') : '0.00';
            $depBase = Money::gt($rawBase, '0') ? $rawBase : '0.00';

            // Check if all assets in this pool are disposed by FY end (terminal balancing allowance)
            $activeAssetsInPool = FixedAsset::where('tax_pool', $poolCode)
                ->where('acquisition_date', '<=', $fy->end_date->toDateString())
                ->where(function ($q) use ($fy) {
                    $q->where('status', FixedAsset::STATUS_ACTIVE)
                        ->orWhere('disposal_date', '>', $fy->end_date->toDateString());
                })
                ->count();

            $normalRate = $meta['rate_percent'];
            $effectiveRate = $normalRate;
            $taxDep = '0.00';
            $terminalAllowance = '0.00';

            if ($poolCode === 'E') {
                // Pool E: Straight-Line over useful life rounded down to nearest half-year, absorbed by BS timing
                $intangibleAssets = FixedAsset::where('tax_pool', 'E')
                    ->where('acquisition_date', '<=', $fy->end_date->toDateString())
                    ->where(function ($q) use ($fy) {
                        $q->where('status', FixedAsset::STATUS_ACTIVE)
                            ->orWhere('disposal_date', '>', $fy->end_date->toDateString());
                    })
                    ->get();

                $slmDep = '0.00';
                foreach ($intangibleAssets as $ia) {
                    $roundedLife = max(0.5, floor((float) $ia->useful_life_years * 2) / 2);
                    $annual = bcdiv((string) $ia->cost_npr, (string) $roundedLife, 4);
                    $inAcquisitionFy = $ia->fiscal_year_id === $fy->id;
                    $frac = $inAcquisitionFy ? ((string) $ia->absorption_thirds) : '3';
                    $lineDep = Money::round(bcdiv(bcmul($annual, $frac, 4), '3', 4), 2);
                    $slmDep = Money::add($slmDep, $lineDep, 2);
                }
                $taxDep = Money::gt($slmDep, $depBase) ? $depBase : $slmDep;
            } else {
                if ($acceleratedOneThird) {
                    $effectiveRate = bcdiv(bcmul($normalRate, '4', 6), '3', 4);
                }
                $taxDep = Money::gt($depBase, '0')
                    ? Money::percent($depBase, $effectiveRate, 2)
                    : '0.00';

                if ($activeAssetsInPool === 0 && Money::gt($depBase, '0')) {
                    $remainingAfterDep = Money::sub($depBase, $taxDep, 2);
                    $terminalAllowance = $remainingAfterDep;
                    $taxDep = $depBase;
                }
            }

            $closingWdv = Money::sub($depBase, $taxDep, 2);

            // Section 16: Repair & Maintenance capped at 7% of year-end depreciation base
            $actualRepair = $cfg ? Money::round((string) $cfg->repair_expense_npr, 2) : '0.00';
            $repairCap = Money::gt($depBase, '0')
                ? Money::percent($depBase, self::REPAIR_CAP_PERCENT, 2)
                : '0.00';
            $allowableRepair = Money::gt($actualRepair, $repairCap) ? $repairCap : $actualRepair;
            $excessRepairCap = Money::sub($actualRepair, $allowableRepair, 2);

            $nextOpeningBase = Money::sum([$closingWdv, $unabsorbedAdditions, $excessRepairCap], 2);

            $totalTaxDep = Money::add($totalTaxDep, $taxDep, 2);
            $totalAllowableRepair = Money::add($totalAllowableRepair, $allowableRepair, 2);
            $totalExcessRepairCap = Money::add($totalExcessRepairCap, $excessRepairCap, 2);
            $totalBalancingIncome = Money::add($totalBalancingIncome, $balancingIncome, 2);

            $pools[] = [
                'pool' => $poolCode,
                'label' => $meta['label'],
                'method' => $meta['method'],
                'normal_rate_percent' => Money::round($normalRate, 2),
                'effective_rate_percent' => Money::round($effectiveRate, 2),
                'opening_wdv_npr' => $openingWdv,
                'prior_unabsorbed_npr' => $priorUnabsorbed,
                'total_additions_npr' => $totalAdditionsCost,
                'absorbed_additions_npr' => $absorbedAdditions,
                'unabsorbed_additions_npr' => $unabsorbedAdditions,
                'disposal_proceeds_npr' => $disposalProceeds,
                'depreciation_base_npr' => $depBase,
                'balancing_charge_income_npr' => $balancingIncome,
                'terminal_balancing_allowance_npr' => $terminalAllowance,
                'tax_depreciation_npr' => $taxDep,
                'closing_wdv_npr' => $closingWdv,
                'repair_actual_npr' => $actualRepair,
                'repair_7_percent_limit_npr' => $repairCap,
                'allowable_repair_npr' => $allowableRepair,
                'excess_repair_capitalized_npr' => $excessRepairCap,
                'next_year_opening_base_npr' => $nextOpeningBase,
            ];
        }

        return [
            'fiscal_year' => $fy,
            'accelerated_one_third' => $acceleratedOneThird,
            'pools' => $pools,
            'totals' => [
                'total_tax_depreciation_npr' => $totalTaxDep,
                'total_allowable_repair_npr' => $totalAllowableRepair,
                'total_excess_repair_capitalized_npr' => $totalExcessRepairCap,
                'total_balancing_charge_income_npr' => $totalBalancingIncome,
            ],
        ];
    }

    public static function absorptionThirdsForBsMonth(int $bsMonth): int
    {
        // Shrawan (4) to Poush (9) -> 3/3; Magh (10) to Chaitra (12) -> 2/3; Baishakh (1) to Ashadh (3) -> 1/3
        if ($bsMonth >= 4 && $bsMonth <= 9) {
            return 3;
        }
        if ($bsMonth >= 10 && $bsMonth <= 12) {
            return 2;
        }

        return 1;
    }

    private function nextAssetCode(int $bsYear): string
    {
        $pattern = "FA-{$bsYear}-";
        $latest = FixedAsset::where('asset_code', 'like', $pattern.'%')->orderByDesc('id')->value('asset_code');
        $seq = 1;
        if ($latest && preg_match('/(\d+)$/', $latest, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        return sprintf('%s%05d', $pattern, $seq);
    }
}
