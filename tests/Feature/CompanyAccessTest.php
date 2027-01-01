<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureBooksOpen;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\ResolveCompany;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Company;
use App\Models\CompanyInvitation;
use App\Models\CompanySetting;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\FiscalYearService;
use App\Support\CompanyContext;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route as RouteFacade;
use RuntimeException;
use Tests\SendsBearerRequests;
use Tests\TestCase;

class CompanyAccessTest extends TestCase
{
    use RefreshDatabase;
    use SendsBearerRequests;

    private const PASSWORD = 'Original-Pass-1';

    public function test_every_company_a_person_cannot_open_gives_the_same_answer(): void
    {
        $person = $this->createMember($this->firstCompany);
        $left = Company::factory()->create();
        $closed = Company::factory()->inactive()->create();
        $this->joinCompany($person, $left, ['is_active' => false]);
        $this->joinCompany($person, $closed);
        $this->actingAs($person, 'sanctum');

        $headers = [
            'empty' => '',
            'malformed' => "' or 1=1 --",
            'invalid UTF-8' => "\xC3\x28",
            'numeric id' => (string) $this->firstCompany->id,
            'own company in capitals' => strtoupper($this->firstCompany->ulid),
            'own company and another' => "{$this->firstCompany->ulid},{$this->secondCompany->ulid}",
            'unknown' => '01arz3ndektsv4rrffq69g5fav',
            'not a member' => $this->secondCompany->ulid,
            'inactive membership' => $left->ulid,
            'inactive company' => $closed->ulid,
        ];

        foreach ($headers as $case => $header) {
            $response = $this->withHeader('X-Company', $header)->getJson('/api/v1/users');

            $this->assertSame(403, $response->status(), $case);
            $this->assertSame('{"message":"You cannot open this company.","code":"company_unavailable"}', $response->getContent(), $case);
        }

        $this->forCompany($this->firstCompany)->getJson('/api/v1/users')->assertOk();
    }

    public function test_without_a_header_the_only_company_is_used_and_otherwise_one_must_be_chosen(): void
    {
        $person = $this->createMember($this->firstCompany);
        $this->actingAs($person, 'sanctum');
        $this->getJson('/api/v1/users')->assertOk();

        $membership = $this->joinCompany($person, $this->secondCompany);
        $this->getJson('/api/v1/users')->assertConflict()->assertExactJson(['message' => 'Choose a company first.', 'code' => 'company_required']);
        $this->getJson("/api/v1/users?X-Company={$this->firstCompany->ulid}&company={$this->firstCompany->ulid}")->assertConflict();

        $membership->update(['is_active' => false]);
        $this->getJson('/api/v1/users')->assertOk();

        $this->joinCompany($person, Company::factory()->inactive()->create());
        $this->getJson('/api/v1/users')->assertOk();

        $person->memberships()->update(['is_active' => false]);
        $this->getJson('/api/v1/users')->assertConflict();
    }

    /**
     * A new route without the company middleware fails here. Add it to the list only when it touches
     * no record of a company, or finds the company in another safe way.
     */
    public function test_every_company_route_selects_the_company_between_sign_in_and_bindings(): void
    {
        $withoutCompany = [];
        $router = $this->app->make('router');

        /** @var Route $route */
        foreach ($router->getRoutes() as $route) {
            $middleware = array_map(fn ($name): string => is_string($name) ? explode(':', $name)[0] : '', $router->gatherRouteMiddleware($route));
            $name = implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri();

            if (in_array(ResolveCompany::class, $middleware, true)) {
                $expected = [Authenticate::class, ResolveCompany::class, SubstituteBindings::class];
                if (in_array(EnsurePermission::class, $middleware, true)) {
                    $expected[] = EnsurePermission::class;
                }
                $this->assertSame($expected, array_values(array_intersect($middleware, $expected)), $name);
            } elseif (str_starts_with($route->uri(), 'api/')) {
                $withoutCompany[] = $name;
            }
        }

        $this->assertEqualsCanonicalizing([
            'POST api/v1/auth/login',
            'GET api/v1/auth/me',
            'POST api/v1/auth/logout',
            'POST api/v1/auth/change-password',
            'PUT api/v1/auth/profile',
            'POST api/v1/companies',
            'GET api/v1/public/invitations/{token}',
            'POST api/v1/public/invitations/{token}/accept',
            'POST api/v1/public/signup',
            'GET api/v1/public/signup/confirm',
            'POST api/v1/public/signup/confirm',
            'GET api/v1/public/bill-shares/{token}',
            'POST api/v1/public/bill-shares/{token}/request-otp',
            'POST api/v1/public/bill-shares/{token}/unlock',
            'GET api/v1/public/bill-shares/{token}/stream',
            'GET api/v1/operator/companies',
            'POST api/v1/operator/companies/{company}/approve',
            'POST api/v1/operator/companies/{company}/refuse',
            'PUT api/v1/operator/companies/{company}/end-date',
            'GET api/v1/operator/payments',
            'GET api/v1/operator/payments/{planPayment}/slip',
            'POST api/v1/operator/payments/{planPayment}/approve',
            'POST api/v1/operator/payments/{planPayment}/refuse',
            'GET api/v1/operator/settings',
            'POST api/v1/operator/settings',
            'GET api/v1/operator/settings/qr',
        ], $withoutCompany);
    }

    /**
     * A new route that leaves out the "books" middleware fails here. Without it, a company on a cloud
     * server could work before it is approved and after its plan has ended.
     */
    public function test_every_route_to_the_books_respects_the_plan_of_the_company(): void
    {
        $withoutPlan = [];
        $router = $this->app->make('router');

        /** @var Route $route */
        foreach ($router->getRoutes() as $route) {
            $middleware = $router->gatherRouteMiddleware($route);

            if (in_array(ResolveCompany::class, $middleware, true) && ! in_array(EnsureBooksOpen::class, $middleware, true)) {
                $withoutPlan[] = implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri();
            }
        }

        $this->assertEqualsCanonicalizing([
            'GET api/v1/billing',
            'GET api/v1/billing/qr',
            'POST api/v1/billing/payments',
            'GET api/v1/billing/payments/{payment}/slip',
            'PUT api/v1/users/{user}',
            'DELETE api/v1/company-invitations/{companyInvitation}',
        ], $withoutPlan);
    }

    public function test_a_record_in_a_url_comes_only_from_the_company_named_in_the_header(): void
    {
        $person = $this->createMember($this->firstCompany);
        $this->inCompany($this->secondCompany, fn () => $person->roles()->attach(Role::create(['slug' => 'admin', 'name' => 'Admin'])));
        $this->joinCompany($person, $this->secondCompany);
        $clients = [
            $this->firstCompany->id => Client::create(['code' => 'CL-0001', 'name' => 'First client']),
            $this->secondCompany->id => $this->inCompany($this->secondCompany, fn () => Client::create(['code' => 'CL-0001', 'name' => 'Second client'])),
        ];
        $this->actingAs($person, 'sanctum');

        foreach ([[$this->firstCompany, $this->secondCompany], [$this->secondCompany, $this->firstCompany]] as [$company, $other]) {
            $this->forCompany($company)->getJson("/api/v1/clients/{$clients[$company->id]->id}")->assertOk()->assertJsonPath('data.name', $clients[$company->id]->name);
            $this->forCompany($company)->getJson("/api/v1/clients/{$clients[$other->id]->id}")->assertNotFound();
            $this->assertTrue($this->app->make(CompanyContext::class)->currentOrFail()->is($this->firstCompany), 'The request must restore the earlier selection.');
        }
    }

    public function test_a_person_or_an_invitation_in_a_url_belongs_to_the_selected_company(): void
    {
        RouteFacade::middleware(['api', 'auth:sanctum', 'company'])->get('/api/probe/{user}', fn (User $user): int => $user->id);
        $admin = $this->createMember($this->firstCompany);
        $former = $this->createMember($this->firstCompany);
        $former->memberships()->update(['is_active' => false]);
        $stranger = $this->createMember($this->secondCompany, attributes: ['password' => self::PASSWORD]);
        $invitation = CompanyInvitation::create([
            'company_id' => $this->secondCompany->id, 'user_id' => $admin->id, 'email' => $admin->email, 'role_ids' => [1],
            'token_hash' => str_repeat('a', 64), 'expires_at' => now()->addDay(),
        ]);
        $this->actingAs($admin, 'sanctum');

        $this->getJson("/api/probe/{$admin->id}")->assertOk();
        $this->getJson("/api/probe/{$former->id}")->assertOk();
        $this->getJson("/api/probe/{$stranger->id}")->assertNotFound();
        $this->getJson('/api/probe/'.User::factory()->withoutCompany()->create()->id)->assertNotFound();

        $this->putJson("/api/v1/users/{$stranger->id}", ['password' => 'Taken-Over-1'])->assertNotFound();
        $this->putJson("/api/v1/users/{$stranger->id}", ['is_active' => false])->assertNotFound();
        $this->putJson('/api/v1/users/999999999999999999999', ['name' => 'Nobody'])->assertNotFound();
        $this->putJson('/api/v1/users/1%20or%201', ['name' => 'Nobody'])->assertNotFound();
        $this->deleteJson("/api/v1/company-invitations/{$invitation->id}")->assertNotFound();

        $this->assertNull($invitation->fresh()->revoked_at);
        $this->assertTrue($stranger->fresh()->canSignIn());
        $this->signIn($stranger, self::PASSWORD)->assertOk();
    }

    public function test_the_session_answer_describes_the_open_company_and_lists_the_others(): void
    {
        $person = $this->createMember($this->firstCompany, 'viewer', ['name' => 'Asha', 'password' => self::PASSWORD]);
        $person->memberships()->update(['designation' => 'Auditor', 'phone' => '9800000000']);
        $role = Role::where('slug', 'viewer')->first();
        $role->permissions()->attach(Permission::create(['slug' => 'sales.view', 'name' => 'View sales', 'module' => 'sales']));
        $this->joinCompany($person, $this->secondCompany, ['designation' => 'Advisor']);
        $this->joinCompany($person, Company::factory()->create(), ['is_active' => false]);
        $year = $this->app->make(FiscalYearService::class)->createFiscalYear(2083);
        CompanySetting::create(['company_name' => 'First Test Company', 'legal_name' => 'First Pvt. Ltd.', 'pan_number' => '601234567', 'active_fiscal_year_id' => $year->id]);

        $companies = [
            ['id' => $this->firstCompany->ulid, 'name' => 'First Test Company', 'designation' => 'Auditor'],
            ['id' => $this->secondCompany->ulid, 'name' => 'Second Test Company', 'designation' => 'Advisor'],
        ];
        $user = ['id' => $person->id, 'name' => 'Asha', 'email' => $person->email, 'phone' => null, 'designation' => null, 'is_active' => true, 'roles' => [], 'permissions' => []];
        $undecided = ['user' => $user, 'company' => null, 'companies' => $companies, 'can_create_company' => false, 'is_operator' => false];

        $login = $this->signIn($person, self::PASSWORD)->assertOk();
        $token = $login->json('token');
        $login->assertExactJson(['token' => $token, ...$undecided]);
        $this->requestAs($token, 'GET', '/auth/me')->assertOk()->assertExactJson($undecided);

        $this->requestAs($token, 'GET', '/auth/me', company: $this->firstCompany)->assertOk()->assertExactJson([
            ...$undecided,
            'user' => [...$user, 'phone' => '9800000000', 'designation' => 'Auditor', 'roles' => [['id' => $role->id, 'name' => 'viewer', 'slug' => 'viewer']], 'permissions' => ['sales.view']],
            'company' => [
                'id' => $this->firstCompany->ulid, 'company_name' => 'First Test Company', 'legal_name' => 'First Pvt. Ltd.', 'pan_number' => '601234567', 'vat_number' => null,
                'active_fiscal_year' => ['id' => $year->id, 'code' => '2083/84', 'start_date' => '2026-07-17', 'end_date' => '2027-07-16'],
                'plan' => null,
            ],
        ]);

        $this->requestAs($token, 'GET', '/auth/me', company: $this->secondCompany)->assertOk()
            ->assertJsonPath('user.designation', 'Advisor')
            ->assertJsonPath('user.permissions', [])
            ->assertJsonPath('company.company_name', 'Second Test Company')
            ->assertJsonPath('company.active_fiscal_year', null);
    }

    public function test_sign_in_and_own_account_work_without_any_selected_company(): void
    {
        $person = $this->createMember($this->firstCompany, attributes: ['password' => self::PASSWORD]);
        $this->app->make(CompanyContext::class)->forget();

        $this->signIn($person, 'wrong')->assertUnprocessable();
        $this->signIn('nobody@example.com', 'wrong')->assertUnprocessable();
        $token = $this->signIn($person, self::PASSWORD)->assertOk()->assertJsonPath('user.roles.0.slug', 'admin')->json('token');
        $this->joinCompany($person, $this->secondCompany);

        $this->withHeader('X-Company', 'nonsense');
        $this->requestAs($token, 'GET', '/auth/me')->assertOk()->assertJsonPath('company', null);
        $this->withHeader('X-Company', Company::factory()->create()->ulid);
        $this->requestAs($token, 'GET', '/auth/me')->assertOk()->assertJsonPath('company', null);

        $this->assertNull($this->app->make(CompanyContext::class)->current());
        $this->requestAs($token, 'POST', '/auth/logout')->assertOk();
        $this->requestAs($token, 'GET', '/auth/me')->assertUnauthorized();
    }

    public function test_a_login_and_its_tokens_work_only_while_an_active_company_is_left(): void
    {
        $person = $this->createMember($this->firstCompany, attributes: ['password' => self::PASSWORD]);
        $token = $this->signIn($person, self::PASSWORD)->assertOk()->json('token');

        foreach ([$person->memberships(), $this->firstCompany] as $switch) {
            $switch->update(['is_active' => false]);
            $this->requestAs($token, 'GET', '/auth/me')->assertUnauthorized();
            $this->requestAs($token, 'POST', '/auth/change-password')->assertUnauthorized();
            $this->signIn($person, 'wrong')->assertUnprocessable();
            $this->signIn($person, self::PASSWORD)->assertForbidden()->assertExactJson(['message' => 'Your account is deactivated. Contact an administrator.']);

            $switch->update(['is_active' => true]);
            $this->requestAs($token, 'GET', '/auth/me')->assertOk();
        }
    }

    public function test_a_person_can_change_only_their_own_name(): void
    {
        $person = $this->createMember($this->firstCompany, attributes: ['name' => 'Old Name', 'password' => self::PASSWORD]);
        $this->joinCompany($person, $this->secondCompany);

        $this->requestAs($this->tokenOf($person), 'PUT', '/auth/profile', ['name' => 'New Name', 'email' => 'other@example.com', 'password' => 'Another-Pass-1', 'is_active' => false])
            ->assertOk()
            ->assertJsonPath('user.name', 'New Name')
            ->assertJsonPath('user.email', $person->email);

        $this->signIn($person, self::PASSWORD)->assertOk();
        $this->requestAs($this->tokenOf($person), 'PUT', '/auth/profile', ['name' => ' '])->assertJsonValidationErrors('name');

        foreach ([$this->firstCompany, $this->secondCompany] as $company) {
            $entry = $this->events($company, 'user.updated')[0];
            $this->assertSame([['name' => 'Old Name'], ['name' => 'New Name'], $person->id], [$entry->old_values, $entry->new_values, $entry->user_id]);
        }
    }

    public function test_a_sign_in_is_recorded_once_in_each_company_that_is_opened_and_in_no_other(): void
    {
        $person = $this->createMember($this->firstCompany, attributes: ['password' => self::PASSWORD]);
        $this->joinCompany($person, $this->secondCompany);
        $logins = fn (): array => [count($this->events($this->firstCompany, 'auth.login')), count($this->events($this->secondCompany, 'auth.login'))];

        $token = $this->signIn($person, self::PASSWORD)->json('token');
        $this->requestAs($token, 'GET', '/auth/me');
        $this->assertSame([0, 0], $logins());

        $this->requestAs($token, 'GET', '/auth/me', company: $this->secondCompany);
        $this->requestAs($token, 'GET', '/auth/me', company: $this->secondCompany);
        $this->assertSame([0, 1], $logins());

        $this->requestAs($token, 'GET', '/auth/me', company: $this->firstCompany);
        $this->assertSame([1, 1], $logins());

        $this->forCompany($this->firstCompany)->signIn($person, self::PASSWORD)->assertOk();
        $this->assertSame([2, 1], $logins());

        $this->requestAs($token, 'POST', '/auth/logout', company: $this->secondCompany)->assertOk();
        $this->assertSame([0, 1], [count($this->events($this->firstCompany, 'auth.logout')), count($this->events($this->secondCompany, 'auth.logout'))]);
    }

    public function test_failed_sign_ins_and_password_changes_are_recorded_in_every_company_the_person_can_open(): void
    {
        $person = $this->createMember($this->firstCompany, attributes: ['password' => self::PASSWORD]);
        $this->joinCompany($person, $this->secondCompany);
        $left = Company::factory()->create();
        $this->joinCompany($person, $left, ['is_active' => false]);
        $counts = fn (string $event): array => array_map(fn (Company $company): int => count($this->events($company, $event)), [$this->firstCompany, $this->secondCompany, $left]);

        $this->signIn($person, 'wrong')->assertUnprocessable();
        $this->assertSame([1, 1, 0], $counts('auth.login_failed'));

        $this->requestAs($this->tokenOf($person), 'POST', '/auth/change-password', ['current_password' => self::PASSWORD, 'password' => 'Replaced-Pass-2', 'password_confirmation' => 'Replaced-Pass-2'])->assertOk();
        $this->assertSame([1, 1, 0], $counts('auth.password_changed'));

        for ($i = 0; $i < 12; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])->signIn($person, 'wrong');
        }
        $this->assertSame([1, 1, 0], $counts('auth.login_blocked'));

        $this->travel(16)->minutes();
        $person->memberships()->update(['is_active' => false]);
        $failed = $counts('auth.login_failed');
        $this->signIn($person, 'Replaced-Pass-2')->assertForbidden();
        $this->assertSame([$failed[0] + 1, $failed[1] + 1, 1], $counts('auth.login_failed'));
        $this->assertSame(['email' => $person->email, 'reason' => 'inactive account'], collect($this->events($left, 'auth.login_failed'))->last()->new_values);
    }

    public function test_a_company_whose_log_cannot_be_written_stops_neither_the_request_nor_the_others(): void
    {
        Exceptions::fake();
        $person = $this->createMember($this->firstCompany, attributes: ['password' => self::PASSWORD]);
        $this->joinCompany($person, $this->secondCompany);
        $broken = $this->firstCompany->id;
        AuditLog::creating(fn () => $this->app->make(CompanyContext::class)->id() === $broken ? throw new RuntimeException('The log is full.') : null);

        $this->signIn($person, 'wrong')->assertUnprocessable();
        $token = $this->forCompany($this->firstCompany)->signIn($person, self::PASSWORD)->assertOk()->json('token');
        $this->requestAs($token, 'POST', '/auth/logout')->assertOk();

        $this->assertCount(1, $this->events($this->secondCompany, 'auth.login_failed'));
        Exceptions::assertReportedCount(3);
    }

    public function test_other_people_appear_by_name_only_in_logs_and_journals(): void
    {
        $admin = $this->createMember($this->firstCompany);
        $colleague = $this->createMember($this->firstCompany, attributes: ['name' => 'Colleague']);
        $entry = DB::table('journal_entries')->insertGetId($this->journalEntry($colleague));
        AuditLog::create(['user_id' => $colleague->id, 'event' => 'client.created', 'created_at' => now()]);
        $this->actingAs($admin, 'sanctum');

        $this->getJson('/api/v1/audit-logs')->assertOk()->assertJsonPath('data.0.user', ['id' => $colleague->id, 'name' => 'Colleague']);
        $journal = $this->getJson("/api/v1/journal-entries/{$entry}")->assertOk();
        $journal->assertJsonPath('data.creator', ['id' => $colleague->id, 'name' => 'Colleague'])->assertJsonPath('data.poster', ['id' => $colleague->id, 'name' => 'Colleague']);
        $this->assertStringNotContainsString($colleague->email, $journal->getContent());
    }

    /**
     * @return list<AuditLog>
     */
    private function events(Company $company, string $event): array
    {
        return $this->inCompany($company, fn () => AuditLog::where('event', $event)->orderBy('id')->get()->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function journalEntry(User $author): array
    {
        $year = $this->app->make(FiscalYearService::class)->createFiscalYear(2083);

        return [
            'entry_number' => 'JE-1',
            'entry_date' => '2027-01-01',
            'bs_date' => '2083-09-17',
            'vat_period' => '2083-09',
            'description' => 'Opening',
            'fiscal_year_id' => $year->id,
            'fiscal_period_id' => $year->periods()->value('id'),
            'status' => 'posted',
            'created_by' => $author->id,
            'posted_by' => $author->id,
        ];
    }
}
