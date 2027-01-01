<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\FindsCompany;
use App\Services\AuditLogger;
use App\Support\CompanyContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ActivateCompanyCommand extends Command
{
    use FindsCompany;

    protected $signature = 'company:activate {company : Id or exact name of the company}';

    protected $description = 'Let the people of a deactivated company open it again.';

    public function handle(CompanyContext $context, AuditLogger $auditLogger): int
    {
        $company = $this->findCompany();

        if ($company === null) {
            return self::FAILURE;
        }

        if (! $company->is_active) {
            DB::transaction(function () use ($company, $context, $auditLogger): void {
                $company->update(['is_active' => true]);
                $context->run($company, fn () => $auditLogger->log('company.activated', $company, ['is_active' => false], ['is_active' => true]));
            });
        }

        $this->info("\"{$company->name}\" is active. Its people can open it.");

        return self::SUCCESS;
    }
}
