<?php

namespace App\Console\Commands;

use App\Models\CompanyPlan;
use App\Services\CloudPlan;
use App\Services\CloudPlanMailer;
use App\Support\NepalDay;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class SendPlanRemindersCommand extends Command
{
    /** How many days before the last day an email is sent. */
    private const DAYS_BEFORE = [1, 7];

    protected $signature = 'cloud:send-reminders';

    protected $description = 'Tell the administrators of a company on a cloud server that its plan ends in 7 days, and again in 1 day.';

    public function handle(CloudPlan $cloudPlan, CloudPlanMailer $mailer): int
    {
        if (! $cloudPlan->isOn()) {
            return self::SUCCESS;
        }

        $plans = CompanyPlan::query()
            ->with('company')
            ->where('status', CompanyPlan::STATUS_APPROVED)
            ->whereBetween('ends_on', [NepalDay::today()->toDateString(), NepalDay::today()->addDays(max(self::DAYS_BEFORE))->toDateString()])
            ->whereHas('company', fn (Builder $query) => $query->where('is_active', true))
            ->orderBy('id')
            ->get();

        $exitCode = self::SUCCESS;

        foreach ($plans as $plan) {
            $daysBefore = $this->dueReminder($plan);

            if ($daysBefore === null) {
                continue;
            }

            $wasSent = $mailer->planEnds($plan->company, $plan);
            $this->line("{$plan->company->name} ({$plan->company->ulid}): ".($wasSent ? 'sent' : 'not sent'));

            if ($wasSent) {
                $plan->update(['reminded_days_before' => $daysBefore]);
            } else {
                $exitCode = self::FAILURE;
            }
        }

        return $exitCode;
    }

    /**
     * The reminder that should have gone out by now. A day on which the cron job did not run is made
     * up for on the next one.
     */
    private function dueReminder(CompanyPlan $plan): ?int
    {
        $due = collect(self::DAYS_BEFORE)->first(fn (int $days): bool => $plan->daysLeft() <= $days);

        return $plan->reminded_days_before === null || $plan->reminded_days_before > $due ? $due : null;
    }
}
