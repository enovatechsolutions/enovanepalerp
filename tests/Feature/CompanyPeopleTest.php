<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompanyInvitation;
use App\Models\CompanyMembership;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SendsBearerRequests;
use Tests\TestCase;

class CompanyPeopleTest extends TestCase
{
    use RefreshDatabase;
    use SendsBearerRequests;

    private const PASSWORD = 'Original-Pass-1';

    private const OWN_LOGIN = 'This person manages their own login. Ask them to change it, or ask the server operator to reset it.';

    private User $admin;

    private string $adminToken;

    private Role $viewer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createMember($this->firstCompany, attributes: ['name' => 'Admin', 'password' => self::PASSWORD]);
        $this->adminToken = $this->tokenOf($this->admin);
        $this->viewer = Role::create(['slug' => 'viewer', 'name' => 'Viewer']);
    }

    public function test_a_person_without_a_login_is_added_at_once(): void
    {
        $response = $this->asAdmin('POST', '/users', $this->newPerson(['email' => ' New@Example.test ']))->assertCreated();

        $person = User::findByEmail('new@example.test');
        $response->assertExactJson(['invitation' => null, 'data' => [
            'id' => $person->id,
            'name' => 'New Person',
            'email' => 'new@example.test',
            'phone' => '9811111111',
            'designation' => 'Clerk',
            'is_active' => true,
            'can_manage_login' => true,
            'roles' => [['id' => $this->viewer->id, 'name' => 'Viewer', 'slug' => 'viewer']],
            'created_at' => $person->memberships->sole()->created_at->toJSON(),
        ]]);
        $this->signIn('new@example.test', 'New-Person-1')->assertOk()->assertJsonPath('company.id', $this->firstCompany->ulid)->assertJsonPath('user.roles.0.slug', 'viewer');
        $this->assertSame(['email' => 'new@example.test', 'role_ids' => [$this->viewer->id]], AuditLog::where('event', 'user.created')->sole()->new_values);
    }

    public function test_a_new_login_needs_a_password_and_roles_of_this_company(): void
    {
        $foreignRole = $this->inCompany($this->secondCompany, fn () => Role::create(['slug' => 'viewer', 'name' => 'Viewer']));

        $this->asAdmin('POST', '/users', $this->newPerson(['password' => null]))->assertJsonValidationErrors('password');
        $this->asAdmin('POST', '/users', $this->newPerson(['password' => 'short']))->assertJsonValidationErrors('password');
        $this->asAdmin('POST', '/users', $this->newPerson(['role_ids' => [$foreignRole->id]]))->assertJsonValidationErrors('role_ids.0');
        $this->asAdmin('PUT', "/users/{$this->admin->id}", ['role_ids' => [$foreignRole->id]])->assertJsonValidationErrors('role_ids.0');

        $this->assertNull(User::findByEmail('new@example.test'));
    }

    public function test_an_address_that_only_looks_like_another_one_cannot_be_used(): void
    {
        $this->createMember($this->secondCompany, attributes: ['email' => 'cafe@example.test']);

        $this->asAdmin('POST', '/users', $this->newPerson(['email' => 'café@example.test']))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This email cannot be used.');

        $this->assertSame(0, CompanyInvitation::count());
    }

    public function test_somebody_who_is_in_the_list_is_not_added_again_even_after_leaving(): void
    {
        $member = $this->createMember($this->firstCompany, 'viewer');

        foreach ([true, false] as $isActive) {
            $member->memberships()->update(['is_active' => $isActive]);
            $this->asAdmin('POST', '/users', $this->newPerson(['email' => $member->email]))
                ->assertUnprocessable()
                ->assertJsonPath('message', 'This person is already in your list.');
        }
    }

    public function test_the_list_shows_only_people_of_the_company_and_hides_the_address_of_somebody_who_works_elsewhere(): void
    {
        $this->createMember($this->secondCompany, attributes: ['name' => 'Stranger']);
        $people = [];

        foreach (['Here', 'Left', 'Shared', 'Shared and left'] as $name) {
            $people[$name] = $this->createMember($this->firstCompany, 'viewer', ['name' => $name]);
            if (str_contains($name, 'Shared')) {
                $this->joinCompany($people[$name], $this->secondCompany, ['designation' => 'Advisor', 'phone' => '9899999999']);
            }
            if (str_contains($name, 'eft')) {
                $people[$name]->memberships()->where('company_id', $this->firstCompany->id)->update(['is_active' => false]);
            }
        }

        $rows = $this->asAdmin('GET', '/users')->assertOk()->json('data');

        $this->assertSame([
            ['Admin', $this->admin->email, true, true],
            ['Here', $people['Here']->email, true, true],
            ['Left', $people['Left']->email, false, true],
            ['Shared', $people['Shared']->email, true, false],
            ['Shared and left', null, false, false],
        ], array_map(fn (array $row): array => [$row['name'], $row['email'], $row['is_active'], $row['can_manage_login']], $rows));

        $this->asAdmin('PUT', "/users/{$people['Shared and left']->id}", ['phone' => '9800000000'])->assertOk()->assertJsonPath('data.email', null);
        $this->assertStringNotContainsString($people['Shared and left']->email, $this->asAdmin('GET', '/audit-logs')->assertOk()->getContent());
        $this->assertSame([null], array_values(array_unique(array_column($rows, 'phone'))));
        $this->assertSame([null], array_values(array_unique(array_column($rows, 'designation'))));
    }

    /**
     * @param  array<string, mixed>  $change
     */
    #[DataProvider('changesOfALogin')]
    public function test_no_administrator_can_change_the_login_of_a_person_who_belongs_to_two_companies(array $change): void
    {
        $person = $this->sharedPerson();
        $before = $person->fresh()->getAttributes();
        $secondToken = $this->tokenOf($this->createMember($this->secondCompany));

        foreach ([$this->adminToken, $secondToken] as $token) {
            $this->requestAs($token, 'PUT', "/users/{$person->id}", [...$change, 'phone' => '9800000001'])
                ->assertUnprocessable()
                ->assertJsonPath('message', self::OWN_LOGIN);
        }

        // Somebody who left the other company, or whose other company is closed, can be let in again there.
        $this->memberships($person, $this->secondCompany)->update(['is_active' => false]);
        $this->asAdmin('PUT', "/users/{$person->id}", $change)->assertUnprocessable();
        $this->memberships($person, $this->secondCompany)->update(['is_active' => true]);
        $this->secondCompany->update(['is_active' => false]);
        $this->asAdmin('PUT', "/users/{$person->id}", $change)->assertUnprocessable();

        $this->assertSame($before, $person->fresh()->getAttributes());
        $this->assertNull($this->memberships($person, $this->firstCompany)->value('phone'));
        $this->signIn($person, self::PASSWORD)->assertOk();
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function changesOfALogin(): array
    {
        return [
            'name' => [['name' => 'Renamed']],
            'email' => [['email' => 'moved@example.test']],
            'password' => [['password' => 'Taken-Over-1']],
            'everything' => [['name' => 'Renamed', 'email' => 'moved@example.test', 'password' => 'Taken-Over-1', 'is_active' => true]],
        ];
    }

    public function test_the_place_of_a_shared_person_in_one_company_leaves_the_other_untouched(): void
    {
        $person = $this->sharedPerson();
        $this->memberships($person, $this->secondCompany)->update(['phone' => '9811111111', 'designation' => 'Advisor']);

        $this->asAdmin('PUT', "/users/{$person->id}", ['phone' => '9822222222', 'designation' => 'Director', 'role_ids' => [$this->viewer->id]])
            ->assertOk()
            ->assertJsonPath('data.phone', '9822222222')
            ->assertJsonPath('data.designation', 'Director')
            ->assertJsonPath('data.can_manage_login', false)
            ->assertJsonPath('data.roles.*.slug', ['viewer']);

        $this->assertSame(['9811111111', 'Advisor'], array_values($this->memberships($person, $this->secondCompany)->first()->only(['phone', 'designation'])));
        $this->assertSame(['admin'], $this->inCompany($this->secondCompany, fn () => $person->roles()->pluck('slug')->all()));
        $this->assertSame([], $this->inCompany($this->secondCompany, fn () => AuditLog::where('event', 'user.updated')->get()->all()));
    }

    public function test_an_administrator_manages_the_login_of_a_person_who_is_only_here(): void
    {
        $person = $this->createMember($this->firstCompany, 'viewer', ['name' => 'Before', 'email' => 'before@example.test', 'password' => self::PASSWORD]);
        $taken = $this->createMember($this->secondCompany, attributes: ['email' => 'taken@example.test']);
        $session = $this->tokenOf($person);

        $this->asAdmin('PUT', "/users/{$person->id}", ['email' => strtoupper($taken->email)])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This email cannot be used.');
        $this->requestAs($session, 'GET', '/auth/me')->assertOk();

        $this->asAdmin('PUT', "/users/{$person->id}", ['name' => 'After', 'email' => 'After@example.test', 'password' => 'Replaced-Pass-2'])
            ->assertOk()
            ->assertJsonPath('data.name', 'After')
            ->assertJsonPath('data.email', 'after@example.test');

        $this->requestAs($session, 'GET', '/auth/me')->assertUnauthorized();
        $this->signIn('after@example.test', self::PASSWORD)->assertUnprocessable();
        $this->signIn('after@example.test', 'Replaced-Pass-2')->assertOk();
        $entry = AuditLog::where('event', 'user.updated')->sole();
        $this->assertSame('before@example.test', $entry->old_values['email']);
        $this->assertEquals(['name' => 'After', 'email' => 'after@example.test', 'phone' => null, 'designation' => null, 'is_active' => true, 'role_ids' => [$this->viewer->id], 'password_reset' => true], $entry->new_values);
    }

    public function test_deactivation_in_one_company_leaves_the_other_working_and_keeps_the_roles(): void
    {
        $person = $this->sharedPerson();
        $session = $this->tokenOf($person);

        $this->asAdmin('PUT', "/users/{$person->id}", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false)->assertJsonPath('data.email', null);

        $this->requestAs($session, 'GET', '/users', company: $this->firstCompany)->assertForbidden()->assertJsonPath('code', 'company_unavailable');
        $this->requestAs($session, 'GET', '/users', company: $this->secondCompany)->assertOk();
        $this->requestAs($session, 'GET', '/auth/me', company: $this->firstCompany)->assertOk()->assertJsonPath('company.id', $this->secondCompany->ulid)->assertJsonCount(1, 'companies');
        $this->assertTrue($person->fresh()->is_active);

        $secondToken = $this->tokenOf($this->createMember($this->secondCompany));
        $this->requestAs($secondToken, 'PUT', "/users/{$person->id}", ['is_active' => false])->assertOk();
        $this->assertSame(0, $person->tokens()->count());

        $this->asAdmin('PUT', "/users/{$person->id}", ['is_active' => true])->assertOk()->assertJsonPath('data.roles.*.slug', ['admin']);
        $this->requestAs($session, 'GET', '/auth/me')->assertUnauthorized();
        $this->signIn($person, self::PASSWORD)->assertOk();
    }

    public function test_a_company_keeps_at_least_one_active_administrator(): void
    {
        $manager = Role::create(['slug' => 'people_manager', 'name' => 'People manager']);
        $manager->permissions()->attach(Permission::create(['slug' => 'users.manage', 'name' => 'Manage people', 'module' => 'users']));
        $switchedOff = $this->createMember($this->firstCompany, attributes: ['is_active' => false]);
        $former = $this->createMember($this->firstCompany);
        $former->memberships()->update(['is_active' => false]);
        $this->inCompany($this->secondCompany, fn () => $this->createMember($this->secondCompany));
        $viewer = $this->createMember($this->firstCompany, 'viewer');

        foreach ([['is_active' => false], ['role_ids' => [$this->viewer->id]]] as $change) {
            $this->asAdmin('PUT', "/users/{$this->admin->id}", $change)->assertUnprocessable()->assertJsonPath('message', 'A company needs at least one active administrator.');
        }
        $this->assertTrue($this->admin->memberships()->sole()->is_active);
        $this->assertSame(['admin'], $this->admin->roles()->pluck('slug')->all());

        // Managing people counts, whatever the role is called.
        $this->asAdmin('PUT', "/users/{$viewer->id}", ['role_ids' => [$manager->id]])->assertOk();
        $this->asAdmin('PUT', "/users/{$this->admin->id}", ['role_ids' => [$this->viewer->id]])->assertOk();
        $this->asAdmin('PUT', "/users/{$viewer->id}", ['is_active' => false])->assertForbidden();
        $this->requestAs($this->tokenOf($viewer), 'PUT', "/users/{$viewer->id}", ['is_active' => false])->assertUnprocessable();
        $this->assertFalse($switchedOff->fresh()->is_active);
    }

    public function test_losing_the_right_to_manage_people_cancels_the_invitations_a_person_sent(): void
    {
        foreach ([['is_active' => false], ['role_ids' => [$this->viewer->id]]] as $change) {
            $leaving = $this->createMember($this->firstCompany);
            $sent = $this->invitationBy($leaving);
            $other = $this->invitationBy($this->admin);
            $this->asAdmin('PUT', "/users/{$leaving->id}", ['phone' => '9800000000'])->assertOk();
            $this->assertNull($sent->fresh()->revoked_at);

            $this->asAdmin('PUT', "/users/{$leaving->id}", $change)->assertOk();

            $this->assertNotNull($sent->fresh()->revoked_at);
            $this->assertNull($other->fresh()->revoked_at);
        }
    }

    /**
     * The answers to these requests show whether an address has a login, so nobody may try many.
     */
    public function test_addresses_cannot_be_tried_in_quick_succession(): void
    {
        $person = $this->createMember($this->firstCompany, 'viewer');
        $this->createMember($this->secondCompany, attributes: ['email' => 'taken@example.test']);

        foreach (range(1, 30) as $ignored) {
            $this->asAdmin('PUT', "/users/{$person->id}", ['email' => 'taken@example.test'])->assertUnprocessable();
            $this->asAdmin('POST', '/users', [])->assertUnprocessable();
            $this->getJson('/api/v1/public/invitations/'.str_repeat('x', 40))->assertNotFound();
        }

        $this->asAdmin('PUT', "/users/{$person->id}", ['email' => 'taken@example.test'])->assertTooManyRequests();
        $this->asAdmin('POST', '/users', [])->assertTooManyRequests();
        $this->getJson('/api/v1/public/invitations/'.str_repeat('x', 40))->assertTooManyRequests();
    }

    public function test_reading_people_and_changing_them_need_their_permissions(): void
    {
        $token = $this->tokenOf($this->createMember($this->firstCompany, 'viewer'));
        $invitation = $this->invitationBy($this->admin);

        foreach ([['GET', '/users'], ['GET', '/roles'], ['POST', '/users'], ['PUT', "/users/{$this->admin->id}"], ['GET', '/company-invitations'], ['DELETE', "/company-invitations/{$invitation->id}"]] as [$method, $uri]) {
            $this->requestAs($token, $method, $uri)->assertForbidden();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function asAdmin(string $method, string $uri, array $data = []): TestResponse
    {
        return $this->requestAs($this->adminToken, $method, $uri, $data);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function newPerson(array $overrides = []): array
    {
        return [
            'name' => 'New Person',
            'email' => 'new@example.test',
            'phone' => '9811111111',
            'designation' => 'Clerk',
            'password' => 'New-Person-1',
            'role_ids' => [$this->viewer->id],
            ...$overrides,
        ];
    }

    /**
     * An administrator of both companies.
     */
    private function sharedPerson(): User
    {
        $person = $this->createMember($this->firstCompany, attributes: ['password' => self::PASSWORD]);
        $this->joinCompany($person, $this->secondCompany);
        $this->inCompany($this->secondCompany, fn () => $person->roles()->attach(Role::firstOrCreate(['slug' => 'admin'], ['name' => 'admin'])));

        return $person;
    }

    private function memberships(User $person, Company $company): Builder
    {
        return CompanyMembership::where('company_id', $company->id)->where('user_id', $person->id);
    }

    private function invitationBy(User $inviter): CompanyInvitation
    {
        $invited = $this->createMember($this->secondCompany);

        return CompanyInvitation::create([
            'company_id' => $this->firstCompany->id,
            'user_id' => $invited->id,
            'email' => $invited->email,
            'role_ids' => [$this->viewer->id],
            'token_hash' => CompanyInvitation::hashToken(fake()->uuid()),
            'invited_by' => $inviter->id,
            'expires_at' => now()->addDay(),
        ]);
    }
}
