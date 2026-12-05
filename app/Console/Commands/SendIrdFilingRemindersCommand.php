<?php

namespace App\Console\Commands;

use App\Services\IrdReminderService;
use Illuminate\Console\Command;

class SendIrdFilingRemindersCommand extends Command
{
    protected $signature = 'ird:send-filing-reminders {--date= : Override AD date (YYYY-MM-DD) for testing} {--force : Send even if today is not a configured BS day or already sent}';

    protected $description = 'Send IRD VAT, e-TDS, and statutory filing email reminders on configured Bikram Sambat days (default 15th & 20th of due month).';

    public function handle(IrdReminderService $reminderService): int
    {
        $adDate = $this->option('date') ? (string) $this->option('date') : null;
        $force = (bool) $this->option('force');

        $result = $reminderService->processReminders($adDate, $force);

        $this->info("[{$result['action']}] {$result['reason']}");

        return $result['action'] === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
