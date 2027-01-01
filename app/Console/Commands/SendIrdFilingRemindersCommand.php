<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\CloudPlan;
use App\Services\IrdReminderService;
use App\Support\CompanyContext;
use Illuminate\Console\Command;
use Throwable;

class SendIrdFilingRemindersCommand extends Command
{
    protected $signature = 'ird:send-filing-reminders {--date= : Override AD date (YYYY-MM-DD) for testing} {--force : Send even if today is not a configured BS day or already sent}';

    protected $description = 'Send each active company its IRD VAT, e-TDS, and statutory filing email reminders on its configured Bikram Sambat days (default 15th & 20th of due month).';

    public function handle(IrdReminderService $reminderService, CompanyContext $context, CloudPlan $cloudPlan): int
    {
        $adDate = $this->option('date') ? (string) $this->option('date') : null;
        $force = (bool) $this->option('force');
        $exitCode = self::SUCCESS;

        foreach (Company::where('is_active', true)->orderBy('id')->get() as $company) {
            if (! $cloudPlan->isApproved($company)) {
                continue;
            }

            try {
                $result = $context->run($company, fn (): array => $reminderService->processReminders($adDate, $force));
            } catch (Throwable $exception) {
                report($exception);
                $result = ['action' => 'failed', 'reason' => $exception->getMessage()];
            }

            $this->line("{$company->name} ({$company->ulid}): [{$result['action']}] {$result['reason']}");

            if ($result['action'] === 'failed') {
                $exitCode = self::FAILURE;
            }
        }

        return $exitCode;
    }
}
