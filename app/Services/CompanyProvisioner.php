<?php

namespace App\Services;

use App\Models\Company;
use App\Support\CompanyContext;
use Closure;
use Database\Seeders\CompanyDefaultsSeeder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Creates companies that can post their first invoice at once: with roles, accounts, tax rates and
 * the current fiscal year. It is the only place where a company begins.
 */
class CompanyProvisioner
{
    /** For every form in which somebody describes a new company. */
    public const PROFILE_RULES = [
        'company_name' => ['required', 'string', 'max:200'],
        'legal_name' => ['nullable', 'string', 'max:200'],
        'pan_number' => ['nullable', 'regex:/^\d{9}$/'],
        'city' => ['required', 'string', 'max:100'],
        'province' => ['required', 'string', 'max:100'],
    ];

    public function __construct(
        private readonly CompanyContext $context,
        private readonly CompanyDefaultsSeeder $defaults,
    ) {}

    /**
     * All rows are written in one transaction, so a failure leaves nothing behind. The callback runs
     * in it too, with the new company selected; use it for the first administrator and send mail only
     * after this call. A caller that locks the row of a login must do so in its own transaction
     * around this call, because the audit log written here refers to that row.
     *
     * @param  array{company_name: string, legal_name?: ?string, pan_number?: ?string, city?: ?string, province?: ?string, from_year?: ?int}  $profile  from_year is the BS year in which the first fiscal year starts, by default the current one
     * @param  (Closure(Company): void)|null  $afterDefaults
     */
    public function create(array $profile, ?Closure $afterDefaults = null): Company
    {
        $startYears = $this->fiscalStartYears($profile['from_year'] ?? null);
        $settings = [
            'company_name' => $profile['company_name'],
            'legal_name' => $profile['legal_name'] ?? $profile['company_name'],
            ...array_filter([
                'pan_number' => $profile['pan_number'] ?? null,
                'city' => $profile['city'] ?? null,
                'province' => $profile['province'] ?? null,
            ]),
        ];

        return DB::transaction(function () use ($settings, $startYears, $afterDefaults): Company {
            $company = Company::create(['name' => $settings['company_name']]);

            $this->context->run($company, function () use ($company, $settings, $startYears, $afterDefaults): void {
                $this->defaults->run($settings, $startYears);

                if ($afterDefaults !== null) {
                    $afterDefaults($company);
                }
            });

            return $company;
        });
    }

    /**
     * @return non-empty-list<int>
     */
    private function fiscalStartYears(?int $firstYear): array
    {
        $currentYear = FiscalYearService::currentStartYear();
        $firstYear ??= $currentYear;

        if ($firstYear < FiscalYearService::FIRST_START_YEAR || $firstYear > $currentYear) {
            throw new InvalidArgumentException(sprintf('The first fiscal year must start between %d and %d (BS).', FiscalYearService::FIRST_START_YEAR, $currentYear));
        }

        return range($firstYear, $currentYear);
    }
}
