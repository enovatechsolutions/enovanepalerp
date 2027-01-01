<?php

namespace App\Services;

use App\Mail\CloudPlanMail;
use App\Models\CloudSetting;
use App\Models\Company;
use App\Models\CompanyPlan;
use App\Models\PlanPayment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The emails between the operator of a cloud server and the administrators of its companies. They are
 * sent during the request, and one that fails never undoes the decision it is about.
 */
class CloudPlanMailer
{
    public function __construct(private readonly MembershipService $memberships) {}

    public function companyWaits(Company $company, User $person): bool
    {
        return $this->toOperators("New company: {$company->name}", [
            "{$person->name} ({$person->email}) created the company {$company->name}. It waits for your approval.",
        ], 'Open the Operator Page');
    }

    public function slipArrived(Company $company, PlanPayment $payment): bool
    {
        return $this->toOperators("Deposit slip from {$company->name}", [
            "{$company->name} sent a deposit slip of NPR ".number_format((float) $payment->amount, 2).' for one '.($payment->period === PlanPayment::PERIOD_YEARLY ? 'year' : 'month').'. Check that the money arrived, then approve or refuse the slip.',
        ], 'Open the Operator Page');
    }

    public function companyApproved(Company $company, CompanyPlan $plan): bool
    {
        return $this->toAdministrators($company, "{$company->name} is approved", [
            "Your company {$company->name} is approved. You can use everything until {$this->day($plan->ends_on)} for free.",
            'To continue after that day, pay by bank transfer and upload the deposit slip under Billing.',
        ], '/', 'Open the App');
    }

    public function companyRefused(Company $company, string $reason): bool
    {
        return $this->toAdministrators($company, "{$company->name} is not approved", [
            "Your company {$company->name} was not approved.",
            "Reason: {$reason}",
        ], '/', 'Open the App');
    }

    public function paymentApproved(Company $company, CompanyPlan $plan): bool
    {
        return $this->toAdministrators($company, "Payment received for {$company->name}", [
            'Thank you. We received your payment.',
            $plan->ends_on === null
                ? "The plan of {$company->name} has no end date."
                : "{$company->name} is now paid until {$this->day($plan->ends_on)}.",
        ], '/billing', 'Open Billing');
    }

    public function paymentRefused(Company $company, string $reason): bool
    {
        return $this->toAdministrators($company, "Deposit slip not accepted for {$company->name}", [
            "We could not accept the deposit slip of {$company->name}.",
            "Reason: {$reason}",
            'You can upload another slip under Billing.',
        ], '/billing', 'Open Billing');
    }

    public function planEnds(Company $company, CompanyPlan $plan): bool
    {
        $when = match ($plan->daysLeft()) {
            0 => 'today',
            1 => 'tomorrow',
            default => "in {$plan->daysLeft()} days",
        };

        return $this->toAdministrators($company, "The plan of {$company->name} ends {$when}", [
            "The plan of {$company->name} ends {$when}. The last day is {$this->day($plan->ends_on)}.",
            'After that day you can still read and export everything, but not add or change records. Nothing is deleted.',
            'To continue, pay by bank transfer and upload the deposit slip under Billing.',
        ], '/billing', 'Open Billing');
    }

    /**
     * @param  non-empty-list<string>  $paragraphs
     */
    private function toOperators(string $subject, array $paragraphs, string $button): bool
    {
        $emails = User::query()->where('is_operator', true)->where('is_active', true)->pluck('email')->all();

        return $this->send($emails, $subject, $paragraphs, '/operator', $button);
    }

    /**
     * @param  non-empty-list<string>  $paragraphs
     */
    private function toAdministrators(Company $company, string $subject, array $paragraphs, string $path, string $button): bool
    {
        // A person with several companies must land in the right one.
        return $this->send(
            $this->memberships->holdersOfTheAdminRole($company)->pluck('email')->all(),
            $subject,
            $paragraphs,
            "{$path}?company={$company->ulid}",
            $button,
        );
    }

    /**
     * @param  list<string>  $emails
     * @param  non-empty-list<string>  $paragraphs
     * @return bool false when nobody got the message
     */
    private function send(array $emails, string $subject, array $paragraphs, string $path, string $button): bool
    {
        if ($emails === []) {
            return false;
        }

        try {
            Mail::to($emails)->send(new CloudPlanMail([
                'subject' => $subject,
                'paragraphs' => $paragraphs,
                'button' => $button,
                'url' => rtrim((string) config('app.url'), '/').$path,
                'contact_email' => CloudSetting::current()->contact_email,
            ]));
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }

        return config('mail.default') !== 'log';
    }

    private function day(CarbonImmutable $day): string
    {
        return $day->format('j F Y');
    }
}
