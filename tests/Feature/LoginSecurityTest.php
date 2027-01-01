<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\SystemSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LoginSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Original-Pass-1';

    private const NEW_PASSWORD = 'Replaced-Pass-2';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemSeeder::class);
    }

    public function test_deactivating_a_user_ends_their_sessions_and_reactivating_does_not_restore_them(): void
    {
        $user = $this->createUser();
        $token = $this->loginToken($user);
        $adminToken = $this->createUser('admin')->createToken('test')->plainTextToken;

        $this->requestAs($token, 'GET', '/auth/me')->assertOk();

        $this->requestAs($adminToken, 'PUT', "/users/{$user->id}", ['is_active' => false])->assertOk();
        $this->requestAs($token, 'GET', '/auth/me')->assertUnauthorized();
        $this->requestAs($token, 'GET', '/dashboard')->assertUnauthorized();

        $this->requestAs($adminToken, 'PUT', "/users/{$user->id}", ['is_active' => true])->assertOk();
        $this->requestAs($token, 'GET', '/auth/me')->assertUnauthorized();
        $this->requestAs($this->loginToken($user), 'GET', '/auth/me')->assertOk();
    }

    public function test_token_of_an_inactive_account_is_refused_however_it_was_deactivated(): void
    {
        $user = $this->createUser();
        $token = $this->loginToken($user);

        User::whereKey($user->id)->update(['is_active' => false]);

        $this->requestAs($token, 'GET', '/auth/me')->assertUnauthorized();
        $this->requestAs($token, 'GET', '/dashboard')->assertUnauthorized();
        $this->requestAs($token, 'POST', '/auth/change-password', [
            'current_password' => self::PASSWORD,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertUnauthorized();

        $this->attemptLogin($user->email, self::PASSWORD, '127.0.0.1')->assertForbidden();
        $this->assertDatabaseHas('audit_logs', ['event' => 'auth.login_failed', 'auditable_id' => $user->id]);
    }

    public function test_changing_own_password_signs_out_every_other_device_only(): void
    {
        $user = $this->createUser();
        $otherDevice = $this->loginToken($user);
        $thisDevice = $this->loginToken($user);
        $colleague = $this->loginToken($this->createUser());

        $this->requestAs($thisDevice, 'POST', '/auth/change-password', [
            'current_password' => 'not-the-password',
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertUnprocessable();
        $this->requestAs($otherDevice, 'GET', '/auth/me')->assertOk();

        $this->requestAs($thisDevice, 'POST', '/auth/change-password', [
            'current_password' => self::PASSWORD,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertOk();

        $this->requestAs($otherDevice, 'GET', '/auth/me')->assertUnauthorized();
        $this->requestAs($thisDevice, 'GET', '/auth/me')->assertOk();
        $this->requestAs($colleague, 'GET', '/auth/me')->assertOk();
    }

    public function test_admin_password_reset_signs_the_user_out_everywhere(): void
    {
        $user = $this->createUser();
        $token = $this->loginToken($user);
        $adminToken = $this->createUser('admin')->createToken('test')->plainTextToken;

        $this->requestAs($adminToken, 'PUT', "/users/{$user->id}", ['phone' => '9800000000'])->assertOk();
        $this->requestAs($token, 'GET', '/auth/me')->assertOk();

        $this->requestAs($adminToken, 'PUT', "/users/{$user->id}", ['password' => self::NEW_PASSWORD])->assertOk();
        $this->requestAs($token, 'GET', '/auth/me')->assertUnauthorized();
        $this->requestAs($adminToken, 'GET', '/auth/me')->assertOk();
    }

    public function test_admin_resetting_their_own_password_keeps_only_the_current_session(): void
    {
        $admin = $this->createUser('admin');
        $otherDevice = $admin->createToken('other')->plainTextToken;
        $thisDevice = $admin->createToken('this')->plainTextToken;

        $this->requestAs($thisDevice, 'PUT', "/users/{$admin->id}", ['password' => self::NEW_PASSWORD])->assertOk();

        $this->requestAs($otherDevice, 'GET', '/auth/me')->assertUnauthorized();
        $this->requestAs($thisDevice, 'GET', '/auth/me')->assertOk();
    }

    public function test_an_account_stops_accepting_guesses_even_when_each_comes_from_a_new_address(): void
    {
        $user = $this->createUser();
        $colleague = $this->createUser();

        for ($i = 1; $i <= 10; $i++) {
            $this->attemptLogin($user->email, 'wrong-guess', "10.0.0.{$i}")->assertUnprocessable();
        }

        $blocked = $this->attemptLogin(strtoupper($user->email), 'wrong-guess', '10.0.1.1');
        $blocked->assertTooManyRequests()->assertHeader('Retry-After');
        $this->assertStringContainsString('15 minutes', $blocked->json('message'));

        $this->attemptLogin($user->email, self::PASSWORD, '10.0.1.2')->assertTooManyRequests();
        $this->attemptLogin($colleague->email, self::PASSWORD, '10.0.1.3')->assertOk();

        $this->travel(16)->minutes();
        $this->attemptLogin($user->email, self::PASSWORD, '10.0.1.4')->assertOk();
    }

    public function test_an_unknown_email_is_limited_the_same_way_so_it_does_not_reveal_who_has_an_account(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->attemptLogin('nobody@example.com', 'wrong-guess', "10.0.0.{$i}")->assertUnprocessable();
        }

        $this->attemptLogin('nobody@example.com', 'wrong-guess', '10.0.1.1')->assertTooManyRequests();
    }

    public function test_a_successful_login_resets_the_failed_attempt_count(): void
    {
        $user = $this->createUser();

        for ($i = 1; $i <= 9; $i++) {
            $this->attemptLogin($user->email, 'wrong-guess', "10.0.0.{$i}")->assertUnprocessable();
        }
        $this->attemptLogin($user->email, self::PASSWORD, '10.0.1.1')->assertOk();

        for ($i = 1; $i <= 9; $i++) {
            $this->attemptLogin($user->email, 'wrong-guess', "10.0.2.{$i}")->assertUnprocessable();
        }
        $this->attemptLogin($user->email, self::PASSWORD, '10.0.3.1')->assertOk();
    }

    public function test_failed_logins_are_audited_without_the_password_and_blocked_ones_only_once(): void
    {
        $user = $this->createUser();

        for ($i = 1; $i <= 14; $i++) {
            $this->attemptLogin($user->email, 'wrong-guess', "10.0.0.{$i}");
        }
        $this->attemptLogin('nobody@example.com', 'wrong-guess', '10.0.1.1');

        $failed = AuditLog::where('event', 'auth.login_failed')->orderBy('id')->get();
        $this->assertCount(11, $failed);
        $this->assertSame($user->id, $failed->first()->auditable_id);
        $this->assertNull($failed->first()->user_id, 'A failed login is not an action by the account owner.');
        $this->assertSame('10.0.0.1', $failed->first()->ip_address);
        $this->assertSame(['email' => $user->email], $failed->first()->new_values);
        $this->assertSame(['email' => 'nobody@example.com'], $failed->last()->new_values);
        $this->assertNull($failed->last()->auditable_id);

        $blocked = AuditLog::where('event', 'auth.login_blocked')->get();
        $this->assertCount(1, $blocked);
        $this->assertSame('10.0.0.11', $blocked->first()->ip_address);
    }

    private function createUser(string $roleSlug = 'sales_ops'): User
    {
        $user = User::factory()->create(['password' => self::PASSWORD, 'is_active' => true]);
        $user->roles()->sync([Role::where('slug', $roleSlug)->value('id')]);

        return $user;
    }

    private function loginToken(User $user): string
    {
        return $this->attemptLogin($user->email, self::PASSWORD, '127.0.0.1')->assertOk()->json('token');
    }

    private function attemptLogin(string $email, string $password, string $ipAddress): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ipAddress])
            ->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password]);
    }

    /**
     * Sends a request with a real bearer token. Guards are forgotten first because the test
     * application would otherwise keep the previous request's user.
     *
     * @param  array<string, mixed>  $data
     */
    private function requestAs(string $token, string $method, string $uri, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->json($method, "/api/v1{$uri}", $data, ['Authorization' => "Bearer {$token}"]);
    }
}
