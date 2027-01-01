<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompanySetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\SendsBearerRequests;
use Tests\TestCase;

class CompanyCreationTest extends TestCase
{
    use RefreshDatabase;
    use SendsBearerRequests;

    private const PASSWORD = 'Original-Pass-1';

    private const NEW_PASSWORD = 'Private-Pass-2';

    private User $person;

    private string $session;

    protected function setUp(): void
    {
        parent::setUp();

        config(['companies.allow_creation' => true]);
        $this->person = $this->createMember($this->firstCompany, 'viewer', ['password' => self::PASSWORD]);
        $this->session = $this->tokenOf($this->person);
    }

    public function test_the_creator_becomes_administrator_of_the_new_company_with_a_new_password(): void
    {
        $otherDevice = $this->tokenOf($this->person);

        $response = $this->create()->assertCreated()
            ->assertJsonPath('company.company_name', 'Himal Traders')
            ->assertJsonPath('company.pan_number', '601234567')
            ->assertJsonPath('user.roles.*.slug', ['admin'])
            ->assertJsonPath('companies.*.name', ['First Test Company', 'Himal Traders']);

        foreach ([$this->session, $otherDevice] as $token) {
            $this->requestAs($token, 'GET', '/auth/me')->assertUnauthorized();
        }
        $this->signIn($this->person, self::PASSWORD)->assertUnprocessable();
        $this->signIn($this->person, self::NEW_PASSWORD)->assertOk();

        $company = Company::where('ulid', $response->json('company.id'))->sole();
        $this->requestAs($response->json('token'), 'GET', '/users', company: $company)->assertOk()->assertJsonPath('data.*.id', [$this->person->id]);
        $this->requestAs($response->json('token'), 'GET', '/users', company: $this->firstCompany)->assertForbidden();

        $settings = $this->inCompany($company, fn () => CompanySetting::sole());
        $this->assertSame(['Himal Traders', 'Himal Traders', 'Pokhara', 'Gandaki'], [$settings->company_name, $settings->legal_name, $settings->city, $settings->province]);
        $this->assertSame(1, $this->inCompany($company, fn () => AuditLog::where('event', 'auth.login')->count()));
        $this->assertSame(1, AuditLog::where('event', 'auth.password_changed')->count());
    }

    public function test_only_valid_requests_create_a_company(): void
    {
        foreach ([
            'company_name' => '', 'city' => '', 'province' => '', 'pan_number' => '12', 'current_password' => '',
            'new_password' => 'short', 'new_password_confirmation' => 'different',
        ] as $field => $value) {
            $this->create([$field => $value])->assertJsonValidationErrors($field === 'new_password_confirmation' ? 'new_password' : $field);
            $this->travel(1)->minutes();
        }

        $this->create(['current_password' => 'wrong'])->assertUnprocessable()->assertJsonPath('message', 'Current password is incorrect.');
        $this->create(['new_password' => self::PASSWORD, 'new_password_confirmation' => self::PASSWORD])->assertJsonValidationErrors('new_password');
        $this->assertNothingHappened();
    }

    public function test_the_server_operator_decides_whether_and_how_many_companies_a_person_may_create(): void
    {
        config(['companies.allow_creation' => false]);
        $this->requestAs($this->session, 'GET', '/auth/me')->assertJsonPath('can_create_company', false);
        $this->create()->assertForbidden();

        config(['companies.allow_creation' => true, 'companies.max_per_user' => 1]);
        $this->requestAs($this->session, 'GET', '/auth/me')->assertJsonPath('can_create_company', false);
        $this->create()->assertUnprocessable()->assertJsonPath('message', 'You cannot create more companies. Ask the server operator.');
        $this->assertNothingHappened();

        config(['companies.max_per_user' => 2]);
        $this->requestAs($this->session, 'GET', '/auth/me')->assertJsonPath('can_create_company', true);
        $this->create()->assertCreated()->assertJsonPath('can_create_company', false);
    }

    public function test_a_company_that_cannot_be_finished_changes_nothing(): void
    {
        Exceptions::fake();
        AuditLog::creating(fn () => throw new RuntimeException('Stopped halfway.'));

        $this->create()->assertServerError();

        $this->assertNothingHappened();
    }

    public function test_companies_cannot_be_created_in_quick_succession(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->create(['current_password' => 'wrong'])->assertUnprocessable();
        }

        $this->create()->assertTooManyRequests();
    }

    private function assertNothingHappened(): void
    {
        $this->assertSame(2, Company::count());
        $this->assertSame(1, $this->person->memberships()->count());
        $this->requestAs($this->session, 'GET', '/auth/me')->assertOk();
        $this->assertTrue(password_verify(self::PASSWORD, $this->person->fresh()->password));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function create(array $overrides = []): TestResponse
    {
        return $this->requestAs($this->session, 'POST', '/companies', [
            'company_name' => 'Himal Traders',
            'pan_number' => '601234567',
            'city' => 'Pokhara',
            'province' => 'Gandaki',
            'current_password' => self::PASSWORD,
            'new_password' => self::NEW_PASSWORD,
            'new_password_confirmation' => self::NEW_PASSWORD,
            ...$overrides,
        ]);
    }
}
