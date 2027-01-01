<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyInvitation;
use App\Models\CompanyMembership;
use App\Models\Role;
use App\Models\User;
use App\Services\MembershipService;
use Closure;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SendsBearerRequests;
use Tests\TestCase;

/**
 * The administrator of the first company created a login, so he knows its password and may be signed
 * in with it. Nothing he can do with that may open the second company, which invites the same person.
 */
class CompanyPasswordRulesTest extends TestCase
{
    use RefreshDatabase;
    use SendsBearerRequests;

    private const KNOWN_PASSWORD = 'Known-To-Admin-1';

    private const PRIVATE_PASSWORD = 'Private-Pass-2';

    private string $adminToken;

    private Role $role;

    protected function setUp(): void
    {
        parent::setUp();

        config(['companies.allow_creation' => true]);
        $this->adminToken = $this->tokenOf($this->createMember($this->firstCompany));
        $this->role = $this->inCompany($this->secondCompany, fn () => Role::create(['slug' => 'admin', 'name' => 'Admin']));
    }

    /**
     * @param  list<string>  $steps
     */
    #[DataProvider('ordersOfSteps')]
    public function test_an_administrator_who_knows_the_password_gets_into_no_other_company(array $steps): void
    {
        $person = $this->newPerson();
        $known = [self::KNOWN_PASSWORD];
        $sessions = [$this->signIn($person, self::KNOWN_PASSWORD)->assertOk()->json('token')];
        $link = null;

        foreach ($steps as $step) {
            $current = end($known);
            $next = 'Known-To-Admin-'.(count($known) + 1);
            $joined = $person->memberships()->count() > 1;

            if ($step === 'invite') {
                $link = $this->invite($person);
            } elseif ($step === 'accept') {
                $this->accept($link, $current, self::PRIVATE_PASSWORD)->assertOk();
            } else {
                $response = $step === 'reset'
                    ? $this->requestAs($this->adminToken, 'PUT', "/users/{$person->id}", ['password' => $next], $this->firstCompany)
                    : $this->changePassword(end($sessions), $current, $next);

                $this->assertSame($joined ? ($step === 'reset' ? 422 : 401) : 200, $response->status(), $step);
                $known[] = $next;
            }

            $session = $this->signIn($person, end($known))->json('token');
            $sessions = [...$sessions, ...($session ? [$session] : [])];
        }

        foreach ($known as $password) {
            $this->signIn($person, $password)->assertUnprocessable();
        }
        foreach ($sessions as $session) {
            $this->requestAs($session, 'GET', '/users', company: $this->secondCompany)->assertUnauthorized();
        }
        $token = $this->signIn($person, self::PRIVATE_PASSWORD)->assertOk()->json('token');
        $this->requestAs($token, 'GET', '/users', company: $this->secondCompany)->assertOk();
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function ordersOfSteps(): array
    {
        $orders = [[]];

        foreach (['invite', 'change', 'reset', 'accept'] as $step) {
            $longer = [];
            foreach ($orders as $order) {
                for ($i = 0; $i <= count($order); $i++) {
                    $longer[] = [...array_slice($order, 0, $i), $step, ...array_slice($order, $i)];
                }
            }
            $orders = $longer;
        }

        $possible = array_filter($orders, fn (array $order): bool => array_search('invite', $order, true) < array_search('accept', $order, true));

        return array_combine(array_map(fn (array $order): string => implode(', ', $order), $possible), array_map(fn (array $order): array => [$order], $possible));
    }

    public function test_creating_a_company_with_the_known_password_opens_no_company_of_the_person(): void
    {
        $person = $this->newPerson();
        $session = $this->signIn($person, self::KNOWN_PASSWORD)->json('token');
        $link = $this->invite($person);

        // The administrator makes the login his own. The person can no longer accept, and no password helps him without the link.
        $created = $this->createCompany($session, self::KNOWN_PASSWORD, 'Known-To-Admin-2')->assertCreated();
        $this->requestAs($session, 'GET', '/auth/me')->assertUnauthorized();
        $this->requestAs($created->json('token'), 'GET', '/users', company: $this->secondCompany)->assertForbidden();
        $this->accept($link, self::KNOWN_PASSWORD, self::PRIVATE_PASSWORD)->assertUnprocessable();
        $this->requestAs($this->adminToken, 'PUT', "/users/{$person->id}", ['password' => 'Known-To-Admin-3'])->assertUnprocessable();

        // After the person has joined, the old session and the old password create nothing.
        $other = $this->newPerson();
        $session = $this->signIn($other, self::KNOWN_PASSWORD)->json('token');
        $this->accept($this->invite($other), self::KNOWN_PASSWORD, self::PRIVATE_PASSWORD)->assertOk();
        $this->createCompany($session, self::KNOWN_PASSWORD, 'Known-To-Admin-2')->assertUnauthorized();
        $this->createCompany($this->tokenOf($other), self::KNOWN_PASSWORD, 'Known-To-Admin-2')->assertUnprocessable();
        $this->assertSame(2, $other->memberships()->count());
    }

    /**
     * Something happens to the login after the request has checked the password and before it acts on it.
     */
    #[DataProvider('requestsWithAPassword')]
    public function test_a_login_that_changes_while_its_password_is_being_checked_opens_nothing(string $request): void
    {
        foreach ([['password' => Hash::make('Changed-Meanwhile-9')], ['is_active' => false]] as $change) {
            $person = $this->newPerson();
            $session = $this->tokenOf($person);
            $link = $this->invite($person);
            $this->whenTheNextTransactionBegins(fn () => DB::table('users')->where('id', $person->id)->update($change));

            $response = match ($request) {
                'sign in' => $this->signIn($person, self::KNOWN_PASSWORD),
                'accept' => $this->accept($link, self::KNOWN_PASSWORD, self::PRIVATE_PASSWORD),
                'change password' => $this->changePassword($session, self::KNOWN_PASSWORD, self::PRIVATE_PASSWORD),
                'create company' => $this->createCompany($session, self::KNOWN_PASSWORD, self::PRIVATE_PASSWORD),
            };

            $response->assertUnprocessable()->assertJsonMissingPath('token');
            $this->assertFalse(Hash::check(self::PRIVATE_PASSWORD, $person->fresh()->password));
            $this->assertSame(1, $person->tokens()->count());
            $this->assertSame(1, $person->memberships()->count());
            $this->assertSame(2, Company::count());
        }
    }

    /**
     * The administrator may change the address of the login. A link that followed such a change would
     * reach him instead of the person the second company asked for.
     */
    public function test_an_invitation_is_sent_only_to_the_address_that_was_asked_for(): void
    {
        Mail::fake();
        $person = $this->newPerson();
        $second = $this->tokenOf($this->createMember($this->secondCompany));
        $companies = Company::count();
        $redirect = fn () => $this->whenTheNextTransactionBegins(fn () => DB::table('users')->where('id', $person->id)->update(['email' => 'administrator@example.test']));

        $redirect();
        $this->requestAs($second, 'POST', '/users', ['name' => 'x', 'email' => $person->email, 'role_ids' => [$this->role->id]])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This email cannot be used.');

        DB::table('users')->where('id', $person->id)->update(['email' => $person->email]);
        $redirect();
        $this->artisan('company:create', ['--name' => 'Third', '--legal-name' => 'Third', '--pan' => '', '--city' => 'x', '--province' => 'x', '--admin-email' => $person->email])
            ->expectsOutputToContain('This email cannot be used.')
            ->assertFailed();

        $this->assertSame([$companies, 0], [Company::count(), CompanyInvitation::count()]);
        Mail::assertNothingSent();
    }

    /**
     * Each of these requests must read the person with a lock before anything else in its transaction.
     */
    #[DataProvider('requestsWithAPassword')]
    #[DataProvider('requestsOfAnAdministrator')]
    public function test_every_change_of_a_login_or_its_companies_starts_by_locking_the_person(string $request): void
    {
        $person = $this->newPerson();
        $session = $this->tokenOf($person);
        $link = $request === 'accept' ? $this->invite($person) : null;
        $second = $this->tokenOf($this->createMember($this->secondCompany));
        $statements = [];
        $this->whenTheNextTransactionBegins(function () use (&$statements): void {
            DB::listen(function ($query) use (&$statements): void {
                $statements[] = $query->toRawSql();
            });
        });

        match ($request) {
            'sign in' => $this->signIn($person, self::KNOWN_PASSWORD)->assertOk(),
            'accept' => $this->accept($link, self::KNOWN_PASSWORD, self::PRIVATE_PASSWORD)->assertOk(),
            'change password' => $this->changePassword($session, self::KNOWN_PASSWORD, self::PRIVATE_PASSWORD)->assertOk(),
            'create company' => $this->createCompany($session, self::KNOWN_PASSWORD, self::PRIVATE_PASSWORD)->assertCreated(),
            'edit person' => $this->requestAs($this->adminToken, 'PUT', "/users/{$person->id}", ['is_active' => false])->assertOk(),
            'invite' => $this->requestAs($second, 'POST', '/users', ['name' => 'x', 'email' => $person->email, 'role_ids' => [$this->role->id]])->assertCreated(),
        };

        $this->assertSame("select * from `users` where `users`.`id` = {$person->id} limit 1 for update", $statements[0]);
    }

    /**
     * Otherwise two administrators who leave at the same moment would each still count the other.
     */
    public function test_changing_a_member_makes_every_other_change_of_the_members_wait(): void
    {
        $person = $this->newPerson();
        $statements = [];
        DB::listen(function ($query) use (&$statements): void {
            $statements[] = $query->toRawSql();
        });

        $this->requestAs($this->adminToken, 'PUT', "/users/{$person->id}", ['is_active' => false])->assertOk();

        $this->assertContains("select * from `company_user` where `company_user`.`company_id` = {$this->firstCompany->id} and `company_user`.`company_id` is not null for update", $statements);
    }

    public function test_a_password_that_cannot_be_stored_is_refused(): void
    {
        $person = $this->newPerson();
        $session = $this->tokenOf($person);
        $impossible = "Long-Enough\0-1";

        $this->changePassword($session, self::KNOWN_PASSWORD, $impossible)->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->createCompany($session, self::KNOWN_PASSWORD, $impossible)->assertUnprocessable()->assertJsonValidationErrors('new_password');
        $this->accept($this->invite($person), self::KNOWN_PASSWORD, $impossible)->assertUnprocessable()->assertJsonValidationErrors('new_password');
        $this->requestAs($this->adminToken, 'PUT', "/users/{$person->id}", ['password' => $impossible])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->requestAs($this->tokenOf($this->createMember($this->secondCompany)), 'POST', '/users', ['name' => 'x', 'email' => 'new@example.test', 'password' => $impossible, 'role_ids' => [$this->role->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function requestsWithAPassword(): array
    {
        return [
            'sign in' => ['sign in'],
            'accept' => ['accept'],
            'change password' => ['change password'],
            'create company' => ['create company'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function requestsOfAnAdministrator(): array
    {
        return [
            'edit person' => ['edit person'],
            'invite' => ['invite'],
        ];
    }

    public function test_an_administrator_cannot_reset_the_password_while_the_person_is_joining_another_company(): void
    {
        $person = $this->newPerson();
        $this->whenTheNextTransactionBegins(fn () => CompanyMembership::create(['company_id' => $this->secondCompany->id, 'user_id' => $person->id]));

        $this->requestAs($this->adminToken, 'PUT', "/users/{$person->id}", ['password' => 'Taken-Over-1'])->assertUnprocessable();

        $this->assertTrue(Hash::check(self::KNOWN_PASSWORD, $person->fresh()->password));
    }

    public function test_the_last_company_can_be_lost_while_a_person_signs_in(): void
    {
        $person = $this->newPerson();
        $this->whenTheNextTransactionBegins(fn () => $person->memberships()->update(['is_active' => false]));

        $this->signIn($person, self::KNOWN_PASSWORD)->assertForbidden();

        $this->assertSame(0, $person->tokens()->count());
    }

    /**
     * Inviting again while the older link is being accepted must not hand out the newer roles.
     */
    public function test_a_link_that_is_replaced_while_it_is_being_accepted_is_refused(): void
    {
        $person = $this->newPerson();
        $link = $this->invite($person);
        $this->whenTheNextTransactionBegins(fn () => $this->invite($person));

        $this->accept($link, self::KNOWN_PASSWORD, self::PRIVATE_PASSWORD)->assertUnprocessable()->assertJsonValidationErrors('invitation');

        $this->assertSame(1, $person->memberships()->count());
        $this->assertTrue(Hash::check(self::KNOWN_PASSWORD, $person->fresh()->password));
    }

    private function newPerson(): User
    {
        return $this->createMember($this->firstCompany, 'viewer', ['password' => self::KNOWN_PASSWORD]);
    }

    private function invite(User $person): string
    {
        return $this->app->make(MembershipService::class)->invite($this->secondCompany, $person, [$this->role->id], null, null, null)['token'];
    }

    private function accept(string $link, string $password, string $newPassword): TestResponse
    {
        return $this->postJson("/api/v1/public/invitations/{$link}/accept", [
            'password' => $password,
            'new_password' => $newPassword,
            'new_password_confirmation' => $newPassword,
        ]);
    }

    private function changePassword(string $session, string $password, string $newPassword): TestResponse
    {
        return $this->requestAs($session, 'POST', '/auth/change-password', [
            'current_password' => $password,
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
        ]);
    }

    private function createCompany(string $session, string $password, string $newPassword): TestResponse
    {
        return $this->requestAs($session, 'POST', '/companies', [
            'company_name' => 'Third Company',
            'city' => 'Pokhara',
            'province' => 'Gandaki',
            'current_password' => $password,
            'new_password' => $newPassword,
            'new_password_confirmation' => $newPassword,
        ]);
    }

    /**
     * Runs the callback once, inside the transaction of the request and before its first statement.
     */
    private function whenTheNextTransactionBegins(Closure $callback): void
    {
        Event::listen(TransactionBeginning::class, function () use (&$callback): void {
            if ($callback !== null) {
                $run = $callback;
                $callback = null;
                $run();
            }
        });
    }
}
