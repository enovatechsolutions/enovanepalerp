<?php

namespace App\Services;

use App\Mail\IrdFilingReminderMail;
use App\Models\AdvanceTaxInstallment;
use App\Models\CompanySetting;
use App\Models\CorporateTaxComputation;
use App\Models\FiscalPeriod;
use App\Models\FiscalYear;
use App\Models\IrdReminderLog;
use App\Models\User;
use App\Support\BikramSambatCalendar;
use App\Support\CompanyContext;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Throwable;

class IrdReminderService
{
    public function __construct(
        private readonly NepalVatReportService $vatReportService,
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $context,
        private readonly CompanySender $sender,
    ) {}

    /**
     * Resolve deduplicated recipient emails from Admin/Accountant users and custom email list.
     * People keep their role when they leave the company, so the membership must be active too.
     *
     * @param  array<int, string>|null  $overrideEmails
     * @return array<int, string>
     */
    public function resolveRecipients(CompanySetting $settings, ?array $overrideEmails = null): array
    {
        if (! empty($overrideEmails)) {
            $cleaned = [];
            foreach ($overrideEmails as $email) {
                $trimmed = strtolower(trim((string) $email));
                if ($trimmed !== '' && filter_var($trimmed, FILTER_VALIDATE_EMAIL)) {
                    $cleaned[] = $trimmed;
                }
            }

            return array_values(array_unique($cleaned));
        }

        $emails = [];

        if ($settings->ird_reminder_notify_roles) {
            $roleUsers = User::where('is_active', true)
                ->whereHas('memberships', fn ($q) => $q->where('company_id', $this->context->id())->where('is_active', true))
                ->whereHas('roles', fn ($q) => $q->whereIn('slug', ['admin', 'accountant']))
                ->pluck('email')
                ->all();

            foreach ($roleUsers as $email) {
                $trimmed = strtolower(trim((string) $email));
                if ($trimmed !== '' && filter_var($trimmed, FILTER_VALIDATE_EMAIL)) {
                    $emails[] = $trimmed;
                }
            }
        }

        if (! empty($settings->ird_reminder_emails)) {
            $parts = preg_split('/[\s,;]+/', (string) $settings->ird_reminder_emails) ?: [];
            foreach ($parts as $part) {
                $trimmed = strtolower(trim($part));
                if ($trimmed !== '' && filter_var($trimmed, FILTER_VALIDATE_EMAIL)) {
                    $emails[] = $trimmed;
                }
            }
        }

        return array_values(array_unique($emails));
    }

    /**
     * Build the upcoming 25th-of-BS-month VAT, e-TDS, Advance Tax, and D-03 filing summary for a given AD date.
     *
     * @return array<string, mixed>
     */
    public function buildDueFilingSummary(?string $adDate = null): array
    {
        $adDate ??= CarbonImmutable::now('Asia/Kathmandu')->toDateString();
        $bs = BikramSambatCalendar::adToBs($adDate);
        $settings = CompanySetting::current();

        $dueYear = (int) $bs['year'];
        $dueMonth = (int) $bs['month'];
        [$returnYear, $returnMonth] = $this->previousBsMonth($dueYear, $dueMonth);
        $duePeriodCode = sprintf('%04d-%02d', $returnYear, $returnMonth);
        $returnMonthName = BikramSambatCalendar::monthName($returnMonth);
        $dueMonthName = BikramSambatCalendar::monthName($dueMonth);

        $dueDay = min(25, BikramSambatCalendar::daysInMonth($dueYear, $dueMonth));
        $dueDateBs = sprintf('%04d-%02d-%02d', $dueYear, $dueMonth, $dueDay);
        $dueDateAd = BikramSambatCalendar::bsToAd($dueYear, $dueMonth, $dueDay);

        $daysRemaining = (int) CarbonImmutable::parse($adDate)->startOfDay()
            ->diffInDays(CarbonImmutable::parse($dueDateAd)->startOfDay(), false);

        $vatSummary = null;
        $pendingRemittances = [];
        $hasPendingMonthly = false;

        $returnPeriod = FiscalPeriod::where('period_code', $duePeriodCode)->first();
        if ($returnPeriod) {
            $pack = $this->vatReportService->irdPortalFilingPack($duePeriodCode);
            $boxes = $pack['vat_portal_boxes'];

            $vatSummary = [
                'status' => $boxes['status'],
                'settlement_status' => $boxes['settlement_status'],
                'total_output_vat_npr' => $boxes['total_output_vat_npr'],
                'claimable_input_vat_npr' => $boxes['total_claimable_input_vat_npr'],
                'vat_payable_npr' => $boxes['vat_payable_npr'],
                'excess_credit_npr' => $boxes['excess_credit_carried_forward_npr'],
            ];

            if ($boxes['status'] !== 'finalized' || (Money::gt($boxes['vat_payable_npr'], '0') && $boxes['settlement_status'] !== 'settled')) {
                $hasPendingMonthly = true;
            }

            foreach ($pack['voucher_summary'] as $vRow) {
                if (str_starts_with($vRow['revenue_head'], 'VAT Payable')) {
                    continue;
                }
                if (Money::gt($vRow['pending_npr'], '0')) {
                    $hasPendingMonthly = true;
                    $pendingRemittances[] = [
                        'head' => $vRow['revenue_head'],
                        'pending_npr' => $vRow['pending_npr'],
                        'assessed_npr' => $vRow['total_assessed_npr'],
                    ];
                }
            }
        }

        // Check Sec 94 Advance Tax & Annual D-03 in applicable BS months
        $otherDueFilings = [];
        $currentPeriod = FiscalPeriod::with('fiscalYear')->where('period_code', $bs['vat_period'])->first();
        if ($currentPeriod && in_array($dueMonth, [9, 12, 3], true)) {
            $inst = AdvanceTaxInstallment::where('fiscal_year_id', $currentPeriod->fiscal_year_id)
                ->where('due_bs_period', $bs['vat_period'])
                ->where('status', '!=', 'paid')
                ->first();
            if ($inst) {
                $otherDueFilings[] = "Sec 94 Advance Tax ({$inst->installment_label}) due by end of {$dueMonthName} ({$bs['vat_period']}). Target: NPR ".Money::round((string) $inst->cumulative_target_amount_npr, 2);
            }
        }

        if ($currentPeriod && in_array($dueMonth, [6, 9], true)) {
            $prevFy = FiscalYear::where('end_date', '<', $currentPeriod->fiscalYear->start_date)
                ->orderByDesc('end_date')
                ->first();
            if ($prevFy) {
                $d03 = CorporateTaxComputation::where('fiscal_year_id', $prevFy->id)->first();
                if (! $d03 || $d03->status !== CorporateTaxComputation::STATUS_FINALIZED) {
                    $deadlineNote = $dueMonth === 6 ? 'Ashwin end (Sec 96 statutory deadline)' : 'Poush end (Sec 98 extended deadline)';
                    $otherDueFilings[] = "Annual Corporate Tax Return (Form D-03) & Annex 13 for FY {$prevFy->code} due by {$deadlineNote}.";
                }
            }
        }

        $configuredDays = $settings?->ird_reminder_bs_days;
        if (! is_array($configuredDays) || empty($configuredDays)) {
            $configuredDays = [15, 20];
        }

        return [
            ...$this->sender->details(),
            'pan_number' => $settings?->pan_number,
            'today_ad' => $adDate,
            'today_bs' => $bs['formatted'],
            'today_bs_day' => (int) $bs['day'],
            'configured_bs_days' => array_values(array_map('intval', $configuredDays)),
            'due_period_code' => $duePeriodCode,
            'due_period_label' => "{$returnMonthName} {$returnYear} BS",
            'due_date_bs' => $dueDateBs,
            'due_date_ad' => $dueDateAd,
            'days_remaining' => $daysRemaining,
            'vat_summary' => $vatSummary,
            'pending_remittances' => $pendingRemittances,
            'other_due_filings' => $otherDueFilings,
            'has_pending_filings' => $hasPendingMonthly || ! empty($otherDueFilings),
            'portal_sheet_url' => rtrim((string) config('app.url'), '/').'/ird-filing?company='.$this->context->currentOrFail()->ulid,
        ];
    }

    /**
     * Evaluate and send scheduled (15th/20th BS) or forced IRD email reminders.
     *
     * @param  array<int, string>|null  $overrideEmails
     * @return array{action: string, reason: string, log: ?IrdReminderLog, summary: array<string, mixed>}
     */
    public function processReminders(
        ?string $adDate = null,
        bool $forceSend = false,
        ?array $overrideEmails = null,
    ): array {
        $adDate ??= CarbonImmutable::now('Asia/Kathmandu')->toDateString();
        $settings = CompanySetting::current();
        $summary = $this->buildDueFilingSummary($adDate);

        if (! $settings) {
            return ['action' => 'skipped', 'reason' => 'Company settings not configured.', 'log' => null, 'summary' => $summary];
        }

        if (! $forceSend && ! $settings->ird_reminders_enabled) {
            return ['action' => 'skipped', 'reason' => 'IRD email reminders are disabled in Company Settings.', 'log' => null, 'summary' => $summary];
        }

        $bsDay = $summary['today_bs_day'];
        $configuredDays = $summary['configured_bs_days'];

        if (! $forceSend && ! in_array($bsDay, $configuredDays, true)) {
            return [
                'action' => 'skipped',
                'reason' => "Today ({$summary['today_bs']} BS) is day {$bsDay}; scheduled days are ".implode(', ', $configuredDays).'.',
                'log' => null,
                'summary' => $summary,
            ];
        }

        if (! $forceSend) {
            $alreadySent = IrdReminderLog::where('reminder_type', IrdReminderLog::TYPE_MONTHLY_25TH)
                ->where('bs_period', $summary['due_period_code'])
                ->where('bs_day', $bsDay)
                ->where('status', IrdReminderLog::STATUS_SENT)
                ->exists();

            if ($alreadySent) {
                return [
                    'action' => 'skipped',
                    'reason' => "Reminder already sent for period {$summary['due_period_code']} on BS day {$bsDay}.",
                    'log' => null,
                    'summary' => $summary,
                ];
            }
        }

        $recipients = $this->resolveRecipients($settings, $overrideEmails);
        if (empty($recipients)) {
            return [
                'action' => 'skipped',
                'reason' => 'No valid recipient emails found (enable Admin/Accountant users or add custom emails).',
                'log' => null,
                'summary' => $summary,
            ];
        }

        $reminderType = $forceSend ? IrdReminderLog::TYPE_MANUAL_TEST : IrdReminderLog::TYPE_MONTHLY_25TH;

        if (! $forceSend && ! $summary['has_pending_filings']) {
            $log = IrdReminderLog::create([
                'reminder_type' => $reminderType,
                'bs_period' => $summary['due_period_code'],
                'bs_trigger_date' => $summary['today_bs'],
                'bs_day' => $bsDay,
                'sent_date' => $adDate,
                'recipient_emails' => $recipients,
                'summary_snapshot' => $summary,
                'status' => IrdReminderLog::STATUS_SKIPPED,
                'error_message' => 'Skipped: all VAT, e-TDS, and statutory filings for this period are already finalized/settled.',
                'triggered_by' => Auth::id(),
                'sent_at' => now(),
            ]);

            return [
                'action' => 'skipped',
                'reason' => 'All filings for the due period are already completed.',
                'log' => $log,
                'summary' => $summary,
            ];
        }

        try {
            Mail::to($recipients)->send(new IrdFilingReminderMail($summary));

            $log = IrdReminderLog::create([
                'reminder_type' => $reminderType,
                'bs_period' => $summary['due_period_code'],
                'bs_trigger_date' => $summary['today_bs'],
                'bs_day' => $bsDay,
                'sent_date' => $adDate,
                'recipient_emails' => $recipients,
                'summary_snapshot' => $summary,
                'status' => IrdReminderLog::STATUS_SENT,
                'triggered_by' => Auth::id(),
                'sent_at' => now(),
            ]);

            $this->auditLogger->log('ird_reminder.sent', $log, null, [
                'reminder_type' => $reminderType,
                'bs_period' => $summary['due_period_code'],
                'bs_trigger_date' => $summary['today_bs'],
                'recipients' => $recipients,
            ]);

            return [
                'action' => 'sent',
                'reason' => 'Reminder email sent to '.count($recipients).' recipient(s).',
                'log' => $log,
                'summary' => $summary,
            ];
        } catch (Throwable $e) {
            $log = IrdReminderLog::create([
                'reminder_type' => $reminderType,
                'bs_period' => $summary['due_period_code'],
                'bs_trigger_date' => $summary['today_bs'],
                'bs_day' => $bsDay,
                'sent_date' => $adDate,
                'recipient_emails' => $recipients,
                'summary_snapshot' => $summary,
                'status' => IrdReminderLog::STATUS_FAILED,
                'error_message' => $e->getMessage(),
                'triggered_by' => Auth::id(),
                'sent_at' => now(),
            ]);

            return [
                'action' => 'failed',
                'reason' => 'Mail delivery failed: '.$e->getMessage(),
                'log' => $log,
                'summary' => $summary,
            ];
        }
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function previousBsMonth(int $bsYear, int $bsMonth): array
    {
        if ($bsMonth === 1) {
            return [$bsYear - 1, 12];
        }

        return [$bsYear, $bsMonth - 1];
    }
}
