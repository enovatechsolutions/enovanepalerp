<?php

namespace App\Services;

use App\Models\CloudSetting;
use App\Models\Company;
use App\Models\CompanyPlan;
use App\Models\PlanPayment;
use App\Models\User;
use App\Support\CompanyContext;
use App\Support\NepalDay;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Approval, trial and paid time of the companies on a cloud server. It is the only code that changes
 * a plan. While the server does not run as a cloud service, no company has one.
 *
 * Every change locks the plan of the company first, so two clicks cannot count one payment twice.
 */
class CloudPlan
{
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly CompanyContext $context,
        private readonly AuditLogger $auditLogger,
        private readonly CloudPlanMailer $mailer,
        private readonly CloudFiles $files,
    ) {}

    public function isOn(): bool
    {
        return (bool) config('cloud.enabled');
    }

    public function isOperator(User $person): bool
    {
        return $this->isOn() && $person->is_operator;
    }

    /**
     * Null for a company without limits.
     */
    public function of(Company $company): ?CompanyPlan
    {
        return $this->isOn() ? $company->plan()->first() : null;
    }

    public function isApproved(Company $company): bool
    {
        $plan = $this->of($company);

        return $plan === null || $plan->status === CompanyPlan::STATUS_APPROVED;
    }

    /**
     * @return array{state: string, ends_on: ?string, days_left: ?int, refusal_reason: ?string, contact_email: ?string}|null
     */
    public function summary(Company $company): ?array
    {
        $plan = $this->of($company);

        return $plan === null ? null : [
            'state' => $plan->state(),
            'ends_on' => $plan->ends_on?->toDateString(),
            'days_left' => $plan->daysLeft(),
            'refusal_reason' => $plan->refusal_reason,
            'contact_email' => CloudSetting::current()->contact_email,
        ];
    }

    /**
     * For every form in which somebody creates a company.
     *
     * @return array<string, list<string>>
     */
    public function termsRules(): array
    {
        return $this->isOn() ? ['accept_terms' => ['accepted']] : [];
    }

    /**
     * For a company that somebody creates in the app. Call it in the transaction that creates it.
     */
    public function start(Company $company, User $person): void
    {
        if (! $this->isOn()) {
            return;
        }

        $company->plan()->create([
            'status' => CompanyPlan::STATUS_WAITING,
            'terms_accepted_by' => $person->id,
            'terms_accepted_at' => now(),
        ]);

        DB::afterCommit(fn () => $this->mailer->companyWaits($company, $person));
    }

    /**
     * Starts the free trial today, also for a company that was refused before.
     *
     * @return bool whether the company got an email about it
     */
    public function approve(Company $company): bool
    {
        $plan = $this->change($company, 'plan.approved', function (CompanyPlan $plan): void {
            abort_if($plan->status === CompanyPlan::STATUS_APPROVED, 409, 'This company is approved already.');

            $plan->update([
                'status' => CompanyPlan::STATUS_APPROVED,
                'ends_on' => NepalDay::today()->addDays(config('cloud.trial_days')),
                'refusal_reason' => null,
                'reminded_days_before' => null,
            ]);
        });

        return $this->mailer->companyApproved($company, $plan);
    }

    /**
     * @return bool whether the company got an email about it
     */
    public function refuse(Company $company, string $reason): bool
    {
        $this->change($company, 'plan.refused', function (CompanyPlan $plan) use ($reason): void {
            abort_if($plan->status !== CompanyPlan::STATUS_WAITING, 409, 'This company is no longer waiting for approval.');

            $plan->update(['status' => CompanyPlan::STATUS_REFUSED, 'refusal_reason' => $reason]);
        });

        return $this->mailer->companyRefused($company, $reason);
    }

    /**
     * @param  ?CarbonImmutable  $endsOn  the last day on which records can be changed, or null for no end
     */
    public function changeEndDate(Company $company, ?CarbonImmutable $endsOn): void
    {
        $this->change($company, 'plan.end_date_changed', function (CompanyPlan $plan) use ($endsOn): void {
            abort_if($plan->status !== CompanyPlan::STATUS_APPROVED, 409, 'Approve this company first.');

            $plan->update(['ends_on' => $endsOn, 'reminded_days_before' => null]);
        });
    }

    public function submitPayment(Company $company, User $person, string $period, UploadedFile $slip): PlanPayment
    {
        $payment = null;

        $this->change($company, 'plan.payment_sent', function (CompanyPlan $plan) use ($company, $person, $period, $slip, &$payment): void {
            abort_if($plan->status !== CompanyPlan::STATUS_APPROVED || $plan->ends_on === null, 409, 'There is nothing to pay for this company now.');
            abort_if(
                $company->planPayments()->where('status', PlanPayment::STATUS_WAITING)->exists(),
                409,
                'Your last deposit slip is still being checked. Wait for the answer before you send another one.',
            );

            $price = CloudSetting::current()->priceOf($period)
                ?? throw ValidationException::withMessages(['period' => 'This period is not offered.']);

            $payment = $company->planPayments()->create([
                'period' => $period,
                'amount' => $price,
                'status' => PlanPayment::STATUS_WAITING,
                'slip_path' => $this->files->store($slip, "companies/{$company->ulid}/plan-payments"),
                'submitted_by' => $person->id,
            ]);
        });

        $this->mailer->slipArrived($company, $payment);

        return $payment;
    }

    /**
     * Adds the paid time after the time that is left, so paying early costs no days.
     *
     * @return bool whether the company got an email about it
     */
    public function approvePayment(PlanPayment $payment): bool
    {
        $company = $payment->company;

        $plan = $this->change($company, 'plan.payment_approved', function (CompanyPlan $plan) use ($payment): void {
            $endsOn = null;

            if ($plan->ends_on !== null) {
                $from = $plan->state() === CompanyPlan::STATE_ENDED ? NepalDay::today() : $plan->ends_on;
                $endsOn = $payment->period === PlanPayment::PERIOD_YEARLY ? $from->addYearNoOverflow() : $from->addMonthNoOverflow();
            }

            $this->decide($payment, ['status' => PlanPayment::STATUS_APPROVED, 'paid_until' => $endsOn]);
            $plan->update(['ends_on' => $endsOn, 'reminded_days_before' => null]);
        });

        return $this->mailer->paymentApproved($company, $plan);
    }

    /**
     * @return bool whether the company got an email about it
     */
    public function refusePayment(PlanPayment $payment, string $reason): bool
    {
        $company = $payment->company;

        $this->change($company, 'plan.payment_refused', fn () => $this->decide(
            $payment,
            ['status' => PlanPayment::STATUS_REFUSED, 'refusal_reason' => $reason],
        ));

        return $this->mailer->paymentRefused($company, $reason);
    }

    /**
     * Changes the plan under a lock and writes the change to the audit log of the company.
     *
     * @param  Closure(CompanyPlan): mixed  $callback
     */
    private function change(Company $company, string $event, Closure $callback): CompanyPlan
    {
        return DB::transaction(function () use ($company, $event, $callback): CompanyPlan {
            $plan = $company->plan()->lockForUpdate()->firstOrFail();
            $old = $this->audited($plan);
            $callback($plan);

            $this->context->run($company, fn () => $this->auditLogger->log($event, $plan, $old, $this->audited($plan)));

            return $plan;
        }, self::ATTEMPTS);
    }

    /**
     * @param  array<string, mixed>  $decision
     */
    private function decide(PlanPayment $payment, array $decision): void
    {
        $payment->refresh();
        abort_if($payment->status !== PlanPayment::STATUS_WAITING, 409, 'This deposit slip was checked already.');

        $payment->update([...$decision, 'decided_by' => Auth::id(), 'decided_at' => now()]);
    }

    /**
     * @return array{status: string, ends_on: ?string, refusal_reason: ?string}
     */
    private function audited(CompanyPlan $plan): array
    {
        return [
            'status' => $plan->status,
            'ends_on' => $plan->ends_on?->toDateString(),
            'refusal_reason' => $plan->refusal_reason,
        ];
    }
}
