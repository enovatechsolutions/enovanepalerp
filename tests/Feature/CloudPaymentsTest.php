<?php

namespace Tests\Feature;

use App\Mail\CloudPlanMail;
use App\Models\CloudSetting;
use App\Models\CompanyPlan;
use App\Models\PlanPayment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\RunsAsCloudServer;
use Tests\TestCase;

class CloudPaymentsTest extends TestCase
{
    use RefreshDatabase;
    use RunsAsCloudServer;

    private User $administrator;

    private string $token;

    private CompanyPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->startCloudServer();

        $this->administrator = $this->createMember($this->firstCompany, attributes: ['email' => 'admin@example.test']);
        $this->token = $this->tokenOf($this->administrator);
        $this->plan = $this->givePlan($this->firstCompany, $this->administrator, ['ends_on' => '2027-02-10']);
    }

    public function test_an_approved_slip_adds_a_month_after_the_days_that_are_left(): void
    {
        $this->requestAs($this->token, 'GET', '/billing')
            ->assertOk()
            ->assertJsonPath('data.settings.monthly_price', '1000.00')
            ->assertJsonPath('data.settings.bank_name', 'Example Bank')
            ->assertJsonPath('data.payments', []);

        $payment = $this->sendSlip('monthly')->assertCreated()->assertJsonPath('data.amount', '1000.00')->json('data');
        $this->assertStringContainsString('NPR 1,000.00 for one month', $this->assertPlanMail('Deposit slip from First Test Company', ['operator@example.test']));
        $this->asOperator('GET', '/operator/payments')
            ->assertJsonPath('data.0.id', $payment['id'])
            ->assertJsonPath('data.0.company_name', 'First Test Company')
            ->assertJsonPath('data.0.status', 'waiting');
        $this->assertSame('2027-02-10', $this->endDate(), 'A slip alone adds no time.');

        $this->asOperator('POST', "/operator/payments/{$payment['id']}/approve")->assertOk()->assertExactJson(['email_sent' => true]);

        $this->assertSame('2027-03-10', $this->endDate());
        $this->assertStringContainsString('paid until 10 March 2027', $this->assertPlanMail('Payment received for First Test Company', ['admin@example.test']));
        $this->requestAs($this->token, 'GET', '/billing')
            ->assertJsonPath('data.payments.0.status', 'approved')
            ->assertJsonPath('data.payments.0.paid_until', '2027-03-10');
    }

    public function test_paid_time_starts_today_when_the_plan_has_ended(): void
    {
        $this->plan->update(['ends_on' => '2026-11-30']);

        $payment = $this->sendSlip('yearly')->assertCreated()->assertJsonPath('data.amount', '10000.00')->json('data');
        $this->asOperator('POST', "/operator/payments/{$payment['id']}/approve")->assertOk();

        $this->assertSame('2028-02-01', $this->endDate());
        $this->requestAs($this->token, 'GET', '/auth/me')->assertJsonPath('company.plan.state', 'open');
    }

    public function test_a_slip_is_decided_only_once(): void
    {
        $address = '/operator/payments/'.$this->sendSlip('monthly')->json('data.id');

        $this->asOperator('POST', "{$address}/approve")->assertOk();
        $this->asOperator('POST', "{$address}/approve")->assertConflict();
        $this->asOperator('POST', "{$address}/refuse", ['reason' => 'Changed my mind'])->assertConflict();

        $this->assertSame('2027-03-10', $this->endDate());
        $this->assertSame('approved', PlanPayment::sole()->status);
    }

    public function test_after_a_refused_slip_the_company_sees_the_reason_and_sends_another(): void
    {
        $payment = $this->sendSlip('monthly')->json('data');
        $this->sendSlip('monthly')->assertConflict()->assertJsonPath('message', 'Your last deposit slip is still being checked. Wait for the answer before you send another one.');

        $this->asOperator('POST', "/operator/payments/{$payment['id']}/refuse")->assertJsonValidationErrors('reason');
        $this->asOperator('POST', "/operator/payments/{$payment['id']}/refuse", ['reason' => 'The slip is not readable.'])->assertOk();

        $this->assertStringContainsString('The slip is not readable.', $this->assertPlanMail('Deposit slip not accepted for First Test Company', ['admin@example.test']));
        $this->assertSame('2027-02-10', $this->endDate());
        $this->requestAs($this->token, 'GET', '/billing')->assertJsonPath('data.payments.0.refusal_reason', 'The slip is not readable.');
        $this->sendSlip('monthly')->assertCreated();
    }

    public function test_only_the_administrators_of_the_company_and_the_operator_see_a_slip(): void
    {
        $id = $this->sendSlip('monthly')->json('data.id');
        $employee = $this->tokenOf($this->createMember($this->firstCompany, 'accountant'));
        $stranger = $this->createMember($this->secondCompany);
        $this->givePlan($this->secondCompany, $stranger, ['ends_on' => '2027-02-10']);

        $this->requestAs($this->token, 'GET', "/billing/payments/{$id}/slip")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->asOperator('GET', "/operator/payments/{$id}/slip")->assertOk();

        $this->requestAs($employee, 'GET', "/billing/payments/{$id}/slip")->assertForbidden();
        $this->requestAs($employee, 'GET', '/billing')->assertForbidden();
        $this->requestAs($employee, 'POST', '/billing/payments')->assertForbidden();
        $this->requestAs($this->tokenOf($stranger), 'GET', "/billing/payments/{$id}/slip")->assertNotFound();
        $this->requestAs($this->tokenOf($stranger), 'GET', '/billing')->assertJsonPath('data.payments', []);
    }

    public function test_only_a_readable_slip_for_an_offered_period_is_accepted(): void
    {
        $this->sendSlip('weekly')->assertJsonValidationErrors('period');
        $this->sendSlip('monthly', $this->webPageNamedLikeASlip())->assertJsonValidationErrors('slip');
        $this->sendSlip('monthly', UploadedFile::fake()->create('slip.pdf', 10241, 'application/pdf'))->assertJsonValidationErrors('slip');

        CloudSetting::current()->update(['yearly_price' => null]);
        $this->sendSlip('yearly')->assertJsonValidationErrors('period');

        $this->plan->update(['ends_on' => null]);
        $this->sendSlip('monthly')->assertConflict();

        $this->assertSame(0, PlanPayment::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_operator_changes_or_removes_an_end_date(): void
    {
        $address = "/operator/companies/{$this->firstCompany->ulid}/end-date";

        $this->asOperator('PUT', $address, ['ends_on' => '2027-13-01'])->assertJsonValidationErrors('ends_on');
        $this->asOperator('PUT', $address, [])->assertJsonValidationErrors('ends_on');
        $this->asOperator('PUT', $address, ['ends_on' => '2027-06-30'])->assertNoContent();
        $this->assertSame('2027-06-30', $this->endDate());

        $this->asOperator('PUT', $address, ['ends_on' => null])->assertNoContent();
        $this->requestAs($this->token, 'GET', '/auth/me')->assertJsonPath('company.plan.state', 'open')->assertJsonPath('company.plan.ends_on', null);
    }

    public function test_the_operator_enters_prices_bank_details_and_a_qr_code(): void
    {
        $details = ['operator_name' => 'New Name Pvt. Ltd.', 'contact_email' => 'new@example.test', 'monthly_price' => '1500.50', 'account_number' => '001-22'];

        $this->saveSettings([...$details, 'monthly_price' => '-1'])->assertJsonValidationErrors('monthly_price');
        $this->saveSettings([...$details, 'qr' => UploadedFile::fake()->create('qr.svg', 1, 'image/svg+xml')])->assertJsonValidationErrors('qr');
        $this->requestAs($this->token, 'GET', '/billing/qr')->assertNotFound();

        $this->saveSettings([...$details, 'qr' => UploadedFile::fake()->image('qr.png')])
            ->assertOk()
            ->assertJsonPath('data.monthly_price', '1500.50')
            ->assertJsonPath('data.has_qr', true);
        $first = Storage::disk('local')->allFiles();
        $this->requestAs($this->token, 'GET', '/billing/qr')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->requestAs($this->token, 'GET', '/billing')->assertJsonPath('data.settings.account_number', '001-22');

        $this->saveSettings($details)->assertJsonPath('data.has_qr', true);
        $this->saveSettings([...$details, 'qr' => UploadedFile::fake()->image('new.png')])->assertOk();
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertNotSame($first, Storage::disk('local')->allFiles());

        $this->saveSettings([...$details, 'remove_qr' => '1'])->assertJsonPath('data.has_qr', false);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_administrators_are_reminded_seven_days_and_one_day_before_the_end(): void
    {
        $this->createMember($this->firstCompany, 'accountant', ['email' => 'accountant@example.test']);
        $sentOn = [];

        for ($day = CarbonImmutable::parse('2027-02-01 09:00', 'Asia/Kathmandu'); $day->day < 15; $day = $day->addDay()) {
            $this->travelTo($day);
            $before = Mail::sent(CloudPlanMail::class)->count();
            $this->artisan('cloud:send-reminders')->assertSuccessful();
            $this->artisan('cloud:send-reminders')->assertSuccessful();

            if (Mail::sent(CloudPlanMail::class)->count() > $before) {
                $sentOn[$day->toDateString()] = Mail::sent(CloudPlanMail::class)->last()->payload['subject'];
            }
        }

        $this->assertSame([
            '2027-02-03' => 'The plan of First Test Company ends in 7 days',
            '2027-02-09' => 'The plan of First Test Company ends tomorrow',
        ], $sentOn);
        $text = $this->assertPlanMail('The plan of First Test Company ends tomorrow', ['admin@example.test']);
        $this->assertStringContainsString('10 February 2027', $text);
        $this->assertStringContainsString("https://books.example.test/billing?company={$this->firstCompany->ulid}", $text);
    }

    public function test_a_missed_or_failed_reminder_is_made_up_for(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-05 09:00', 'Asia/Kathmandu'));
        $working = Mail::getFacadeRoot();
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('No connection'));
        $this->artisan('cloud:send-reminders')->assertFailed();

        Mail::swap($working);
        $this->artisan('cloud:send-reminders')->assertSuccessful();
        $this->assertPlanMail('The plan of First Test Company ends in 5 days', ['admin@example.test']);

        // A new end date starts over.
        $this->asOperator('PUT', "/operator/companies/{$this->firstCompany->ulid}/end-date", ['ends_on' => '2027-02-11'])->assertNoContent();
        $this->artisan('cloud:send-reminders')->assertSuccessful();
        $this->assertPlanMail('The plan of First Test Company ends in 6 days', ['admin@example.test']);
    }

    /**
     * A fake upload reports the type of its name. This one is checked like a real one, by its content.
     */
    private function webPageNamedLikeASlip(): UploadedFile
    {
        $page = tmpfile();
        fwrite($page, '<html><body><script>alert(1)</script></body></html>');
        $this->beforeApplicationDestroyed(fn () => fclose($page));

        return new UploadedFile(stream_get_meta_data($page)['uri'], 'slip.pdf', 'application/pdf', test: true);
    }

    private function endDate(): ?string
    {
        return $this->plan->refresh()->ends_on?->toDateString();
    }

    private function sendSlip(string $period, ?UploadedFile $slip = null): TestResponse
    {
        return $this->upload($this->token, '/billing/payments', ['period' => $period, 'slip' => $slip ?? UploadedFile::fake()->image('slip.jpg')]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function saveSettings(array $data): TestResponse
    {
        return $this->upload($this->tokenOf($this->operator), '/operator/settings', $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function upload(string $token, string $uri, array $data): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->post("/api/v1{$uri}", $data, ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
    }
}
