<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Company;
use App\Models\CompanyPlan;
use App\Models\CompanySetting;
use App\Models\Currency;
use App\Models\User;
use App\Services\SignupService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\RunsAsCloudServer;
use Tests\TestCase;

class CloudPlanTest extends TestCase
{
    use RefreshDatabase;
    use RunsAsCloudServer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startCloudServer();
    }

    public function test_a_new_company_waits_until_the_operator_approves_it_and_then_has_a_free_trial(): void
    {
        $session = $this->signUp()->assertCreated()->assertJsonPath('company.plan.state', 'waiting')->json();
        $company = Company::where('ulid', $session['company']['id'])->sole();

        $this->assertStringContainsString('Founder (founder@example.test)', $this->assertPlanMail('New company: Himal Traders', ['operator@example.test']));
        $this->assertBooksAreClosed($session['token'], $company, 'plan_waiting');

        $this->asOperator('GET', '/operator/companies')->assertJsonPath('data', [[
            'id' => $company->ulid,
            'name' => 'Himal Traders',
            'pan_number' => '601234567',
            'city' => 'Pokhara',
            'administrators' => [['name' => 'Founder', 'email' => 'founder@example.test']],
            'state' => 'waiting',
            'ends_on' => null,
            'refusal_reason' => null,
            'created_at' => now()->toIso8601String(),
        ]]);

        $this->asOperator('POST', "/operator/companies/{$company->ulid}/approve")->assertOk()->assertExactJson(['email_sent' => true]);

        $this->assertStringContainsString('until 3 March 2027 for free', $this->assertPlanMail('Himal Traders is approved', ['founder@example.test']));
        $this->requestAs($session['token'], 'GET', '/auth/me')
            ->assertJsonPath('company.plan.state', 'open')
            ->assertJsonPath('company.plan.ends_on', '2027-03-03')
            ->assertJsonPath('company.plan.days_left', 30);
        $this->addClient($session['token'], $company)->assertCreated();
        $this->assertSame(1, $this->inCompany($company, fn () => AuditLog::where('event', 'plan.approved')->where('user_id', $this->operator->id)->count()));

        $this->travel(1)->days();
        $this->asOperator('POST', "/operator/companies/{$company->ulid}/approve")->assertConflict();
        $this->assertSame('2027-03-03', $company->plan()->sole()->ends_on->toDateString());
    }

    public function test_a_refused_company_learns_the_reason_and_can_still_be_approved(): void
    {
        $session = $this->signUp()->json();
        $company = Company::where('ulid', $session['company']['id'])->sole();
        $address = "/operator/companies/{$company->ulid}";

        $this->asOperator('POST', "{$address}/refuse", ['reason' => ''])->assertJsonValidationErrors('reason');
        $this->asOperator('POST', "{$address}/refuse", ['reason' => 'The PAN belongs to another company.'])->assertOk();

        $this->assertStringContainsString('The PAN belongs to another company.', $this->assertPlanMail('Himal Traders is not approved', ['founder@example.test']));
        $this->requestAs($session['token'], 'GET', '/auth/me')
            ->assertJsonPath('company.plan.state', 'refused')
            ->assertJsonPath('company.plan.refusal_reason', 'The PAN belongs to another company.')
            ->assertJsonPath('company.plan.contact_email', 'help@example.test');
        $this->assertBooksAreClosed($session['token'], $company, 'plan_refused');
        $this->asOperator('POST', "{$address}/refuse", ['reason' => 'Again'])->assertConflict();
        $this->asOperator('PUT', "{$address}/end-date", ['ends_on' => '2027-12-31'])->assertConflict();

        $this->asOperator('POST', "{$address}/approve")->assertOk();
        $this->requestAs($session['token'], 'GET', '/auth/me')->assertJsonPath('company.plan.state', 'open')->assertJsonPath('company.plan.refusal_reason', null);

        $this->asOperator('POST', "{$address}/refuse", ['reason' => 'Too late'])->assertConflict();
    }

    public function test_nobody_signs_up_without_accepting_the_terms(): void
    {
        $this->signUp(['accept_terms' => false])->assertJsonValidationErrors('accept_terms');
        $this->assertSame(0, CompanyPlan::count());

        $this->signUp()->assertCreated();

        $plan = CompanyPlan::sole();
        $this->assertSame('founder@example.test', User::findOrFail($plan->terms_accepted_by)->email);
        $this->assertTrue($plan->terms_accepted_at->equalTo(now()));
    }

    public function test_a_further_company_of_the_same_person_waits_too(): void
    {
        config(['companies.allow_creation' => true]);
        $person = $this->createMember($this->firstCompany, attributes: ['password' => 'Original-Pass-1']);
        $form = [
            'company_name' => 'Second Shop', 'city' => 'Pokhara', 'province' => 'Gandaki',
            'current_password' => 'Original-Pass-1', 'new_password' => 'Private-Pass-2', 'new_password_confirmation' => 'Private-Pass-2',
        ];

        $this->requestAs($this->tokenOf($person), 'POST', '/companies', $form)->assertJsonValidationErrors('accept_terms');
        $this->requestAs($this->tokenOf($person), 'POST', '/companies', [...$form, 'accept_terms' => true])
            ->assertCreated()
            ->assertJsonPath('company.plan.state', 'waiting');

        $this->assertPlanMail('New company: Second Shop', ['operator@example.test']);
    }

    public function test_after_its_last_day_a_company_can_read_but_not_change_its_books(): void
    {
        $administrator = $this->createMember($this->firstCompany);
        $colleague = $this->createMember($this->firstCompany, 'viewer');
        $this->givePlan($this->firstCompany, $administrator, ['ends_on' => '2027-02-10']);

        // The last day ends at midnight in Nepal, which is 18:15 in the clock of the server.
        $this->travelTo(CarbonImmutable::parse('2027-02-10 23:59', 'Asia/Kathmandu'));
        $token = $this->tokenOf($administrator);
        $this->addClient($token, $this->firstCompany)->assertCreated();

        $this->travelTo(CarbonImmutable::parse('2027-02-11 00:00', 'Asia/Kathmandu'));
        $this->addClient($token, $this->firstCompany)
            ->assertForbidden()
            ->assertJsonPath('code', 'plan_ended')
            ->assertJsonPath('message', 'The plan of this company ended on 2027-02-10. You can read and export everything, but not change it. An administrator can pay under Billing.');

        $client = Client::sole();
        $this->requestAs($token, 'PUT', "/clients/{$client->id}", ['name' => 'Changed'])->assertForbidden();
        $this->requestAs($token, 'GET', "/clients/{$client->id}")->assertOk();
        $this->requestAs($token, 'GET', '/auth/me')->assertJsonPath('company.plan.state', 'ended')->assertJsonPath('company.plan.days_left', -1);

        // Somebody who leaves must lose access at any time.
        $this->requestAs($token, 'PUT', "/users/{$colleague->id}", ['is_active' => false])->assertOk();
        $this->assertFalse($colleague->canSignIn());
    }

    public function test_a_company_without_a_plan_is_never_limited(): void
    {
        $token = $this->tokenOf($this->createMember($this->firstCompany));

        $this->requestAs($token, 'GET', '/auth/me')->assertJsonPath('company.plan', null);
        $this->addClient($token, $this->firstCompany)->assertCreated();
        $this->requestAs($token, 'GET', '/billing')->assertNotFound();
        $this->asOperator('GET', '/operator/companies')->assertJsonPath('data', []);
        $this->asOperator('PUT', "/operator/companies/{$this->firstCompany->ulid}/end-date", ['ends_on' => '2027-01-01'])->assertNotFound();
    }

    public function test_a_server_that_is_no_cloud_service_has_no_approval_trial_or_operator(): void
    {
        config(['cloud.enabled' => false]);

        $session = $this->signUp(['accept_terms' => false])->assertCreated()->assertJsonPath('company.plan', null)->json();
        $company = Company::where('ulid', $session['company']['id'])->sole();
        $this->addClient($session['token'], $company)->assertCreated();
        $this->assertSame(0, CompanyPlan::count());

        $this->asOperator('GET', '/operator/companies')->assertForbidden();
        $this->asOperator('GET', '/auth/me')->assertJsonPath('is_operator', false);
        $this->get('/login')->assertDontSee('name="cloud-trial-days"', escape: false);
        $this->get('/terms')->assertNotFound();
        $this->get('/privacy')->assertNotFound();
        $this->artisan('cloud:send-reminders')->assertSuccessful();
        Mail::assertNothingSent();
    }

    public function test_only_the_operator_opens_the_operator_page_and_nobody_gets_that_right_in_the_app(): void
    {
        $administrator = $this->createMember($this->firstCompany);
        $token = $this->tokenOf($administrator);
        $this->givePlan($this->firstCompany, $administrator, ['status' => CompanyPlan::STATUS_WAITING]);

        $this->getJson('/api/v1/operator/companies')->assertUnauthorized();
        $this->requestAs($token, 'PUT', '/auth/profile', ['name' => 'Somebody', 'is_operator' => true])->assertOk()->assertJsonPath('is_operator', false);
        $this->requestAs($token, 'PUT', "/users/{$administrator->id}", ['name' => 'Somebody', 'is_operator' => true])->assertOk();

        foreach (['GET /operator/companies', 'GET /operator/payments', 'GET /operator/settings', 'POST /operator/settings', "POST /operator/companies/{$this->firstCompany->ulid}/approve"] as $request) {
            $this->requestAs($token, ...explode(' ', $request))->assertForbidden();
        }

        $this->asOperator('GET', '/auth/me')->assertJsonPath('is_operator', true);
        $this->assertArrayNotHasKey('is_operator', $this->operator->refresh()->toArray());
    }

    public function test_a_colleague_cannot_take_over_the_login_of_the_operator(): void
    {
        $colleague = $this->createMember($this->operator->companies()->sole());

        $this->requestAs($this->tokenOf($colleague), 'PUT', "/users/{$this->operator->id}", ['password' => 'Taken-Over-1'])
            ->assertJsonValidationErrors('password');
        $this->signIn($this->operator, 'password')->assertOk();
    }

    public function test_the_operator_finds_companies_by_name_and_sees_those_that_wait_first(): void
    {
        foreach (['Alpha Shop' => ['ends_on' => '2027-06-01'], 'Beta Shop' => ['ends_on' => '2027-03-01'], 'Gamma Store' => ['status' => CompanyPlan::STATUS_WAITING]] as $name => $plan) {
            $company = Company::factory()->create(['name' => $name]);
            $this->givePlan($company, $this->createMember($company), $plan);
            $this->inCompany($company, fn () => CompanySetting::create(['company_name' => $name, 'legal_name' => $name, 'city' => "City of {$name}"]));
        }

        $this->asOperator('GET', '/operator/companies')
            ->assertJsonPath('data.*.name', ['Gamma Store', 'Beta Shop', 'Alpha Shop'])
            ->assertJsonPath('data.*.city', ['City of Gamma Store', 'City of Beta Shop', 'City of Alpha Shop']);
        $this->asOperator('GET', '/operator/companies?search=shop')->assertJsonPath('data.*.name', ['Beta Shop', 'Alpha Shop']);
    }

    public function test_an_email_that_cannot_be_sent_does_not_undo_an_approval(): void
    {
        $this->givePlan($this->firstCompany, $this->createMember($this->firstCompany), ['status' => CompanyPlan::STATUS_WAITING]);
        Mail::shouldReceive('to')->andThrow(new RuntimeException('No connection'));

        $this->asOperator('POST', "/operator/companies/{$this->firstCompany->ulid}/approve")->assertOk()->assertExactJson(['email_sent' => false]);

        $this->assertSame(CompanyPlan::STATUS_APPROVED, $this->firstCompany->plan()->sole()->status);
    }

    public function test_the_operator_right_is_given_and_taken_on_the_server(): void
    {
        $person = $this->createMember($this->firstCompany, attributes: ['email' => 'new-operator@example.test']);
        $token = $this->tokenOf($person);

        $this->artisan('cloud:operator', ['email' => 'nobody@example.test'])->assertFailed();
        $this->artisan('cloud:operator', ['email' => 'New-Operator@example.test'])->assertSuccessful();
        $this->requestAs($token, 'GET', '/operator/companies')->assertOk();

        $this->artisan('cloud:operator', ['email' => 'new-operator@example.test', '--remove' => true])->assertSuccessful();
        $this->requestAs($token, 'GET', '/operator/companies')->assertForbidden();
        $this->assertSame(2, AuditLog::where('event', 'user.operator_changed')->count());
    }

    public function test_the_terms_name_the_operator_and_the_app_says_how_long_the_trial_is(): void
    {
        $this->get('/login')->assertSee('<meta name="cloud-trial-days" content="30">', escape: false);

        foreach (['/terms' => 'Terms of Service', '/privacy' => 'Privacy Policy'] as $address => $title) {
            $this->get($address)->assertOk()->assertSee($title)->assertSee('Example Cloud Pvt. Ltd.')->assertSee('help@example.test');
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function signUp(array $overrides = []): TestResponse
    {
        $link = URL::temporarySignedRoute(SignupService::CONFIRM_ROUTE, now()->addHour(), ['email' => 'founder@example.test'], absolute: false);

        return $this->postJson($link, [
            'name' => 'Founder',
            'password' => 'Founder-Pass-1',
            'password_confirmation' => 'Founder-Pass-1',
            'company_name' => 'Himal Traders',
            'pan_number' => '601234567',
            'city' => 'Pokhara',
            'province' => 'Gandaki',
            'accept_terms' => true,
            ...$overrides,
        ]);
    }

    private function addClient(string $token, Company $company): TestResponse
    {
        $this->inCompany($company, fn () => Currency::firstOrCreate(['code' => 'NPR'], ['name' => 'Nepalese Rupee', 'symbol' => 'Rs', 'is_base' => true]));

        return $this->requestAs($token, 'POST', '/clients', [
            'name' => 'Everest Hotel',
            'client_type' => 'domestic_b2b',
            'country' => 'Nepal',
            'currency_code' => 'NPR',
        ], $company);
    }

    private function assertBooksAreClosed(string $token, Company $company, string $code): void
    {
        foreach (['GET /dashboard', 'GET /clients', 'GET /company-settings', 'GET /users', 'POST /clients'] as $request) {
            $this->requestAs($token, ...explode(' ', $request), company: $company)->assertForbidden()->assertJsonPath('code', $code);
        }
    }
}
