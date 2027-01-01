<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\FindsCompany;
use App\Services\AuditLogger;
use App\Support\CompanyContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class DeactivateCompanyCommand extends Command
{
    use FindsCompany;

    protected $signature = 'company:deactivate {company : Id or exact name of the company}';

    protected $description = 'Close a company for everybody. Its records stay, and it can be activated again.';

    public function handle(CompanyContext $context, AuditLogger $auditLogger): int
    {
        $company = $this->findCompany();

        if ($company === null) {
            return self::FAILURE;
        }

        if ($company->is_active) {
            DB::transaction(function () use ($company, $context, $auditLogger): void {
                $company->update(['is_active' => false]);
                $context->run($company, fn () => $auditLogger->log('company.deactivated', $company, ['is_active' => true], ['is_active' => false]));
            });
        }

        $this->info("\"{$company->name}\" is deactivated. Nobody can open it, and its shared bills and invitations do not work.");

        return self::SUCCESS;
    }
}
