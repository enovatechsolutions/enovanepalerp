<?php

namespace Tests;

use App\Mail\CloudPlanMail;
use App\Models\CloudSetting;
use App\Models\Company;
use App\Models\CompanyPlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

/**
 * For tests about a server that companies pay for. The operator works in a company of their own.
 */
trait RunsAsCloudServer
{
    use SendsBearerRequests;

    private User $operator;

    /**
     * Noon in Nepal on 1 February 2027.
     */
    protected function startCloudServer(): void
    {
        Mail::fake();
        config(['cloud.enabled' => true, 'app.url' => 'https://books.example.test']);
        $this->travelTo(CarbonImmutable::parse('2027-02-01 12:00', 'Asia/Kathmandu'));

        $ownCompany = Company::factory()->create(['name' => 'Operator Company']);
        $this->operator = $this->createMember($ownCompany, attributes: ['email' => 'operator@example.test']);
        $this->operator->forceFill(['is_operator' => true])->save();

        CloudSetting::current()->update([
            'operator_name' => 'Example Cloud Pvt. Ltd.',
            'contact_email' => 'help@example.test',
            'monthly_price' => '1000.00',
            'yearly_price' => '10000.00',
            'bank_name' => 'Example Bank',
        ]);
    }

    /**
     * With a new token each time, because the tests travel further than one lasts.
     *
     * @param  array<string, mixed>  $data
     */
    protected function asOperator(string $method, string $uri, array $data = []): TestResponse
    {
        return $this->requestAs($this->tokenOf($this->operator), $method, $uri, $data);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function givePlan(Company $company, User $administrator, array $attributes = []): CompanyPlan
    {
        return $company->plan()->create([
            'status' => CompanyPlan::STATUS_APPROVED,
            'terms_accepted_by' => $administrator->id,
            'terms_accepted_at' => now(),
            ...$attributes,
        ]);
    }

    /**
     * Makes sure that exactly one new email with this subject went to these people, and returns it as text.
     *
     * @param  list<string>  $recipients
     */
    protected function assertPlanMail(string $subject, array $recipients): string
    {
        $mails = Mail::sent(CloudPlanMail::class, fn (CloudPlanMail $mail): bool => $mail->payload['subject'] === $subject);

        $this->assertCount(1, $mails, $subject);
        $this->assertSame($recipients, array_column($mails->first()->to, 'address'));
        $mails->first()->assertHasReplyTo('help@example.test');

        return implode("\n", $mails->first()->payload['paragraphs']).$mails->first()->payload['url'];
    }
}
