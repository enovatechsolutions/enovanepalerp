<?php

namespace Tests\Feature;

use App\Mail\CompanyInvitationMail;
use App\Models\AuditLog;
use App\Models\CompanyInvitation;
use App\Models\CompanyMembership;
use App\Models\CompanySetting;
use App\Models\Role;
use App\Models\User;
use App\Services\MembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\SendsBearerRequests;
use Tests\TestCase;

/**
 * The second company invites a person who already works in the first one.
 */
class CompanyInvitationTest extends TestCase
{
    use RefreshDatabase;
    use SendsBearerRequests;

    private const PASSWORD = 'Original-Pass-1';

    private const NEW_PASSWORD = 'Private-Pass-2';

    private User $person;

    private User $inviter;

    private string $inviterToken;

    private Role $role;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://books.example.test']);
        $this->person = $this->createMember($this->firstCompany, 'viewer', ['name' => 'Registered Name', 'email' => 'person@example.test', 'password' => self::PASSWORD]);
        $this->inviter = $this->createMember($this->secondCompany, attributes: ['name' => 'Second Admin']);
        $this->inviterToken = $this->tokenOf($this->inviter);
        $this->role = $this->inCompany($this->secondCompany, fn () => Role::create(['slug' => 'accountant', 'name' => 'Accountant']));
    }

    public function test_somebody_with_a_login_is_invited_instead_of_added(): void
    {
        Mail::fake();
        $this->inCompany($this->secondCompany, fn () => CompanySetting::create(['company_name' => 'Second Test Company', 'legal_name' => 'Second Pvt. Ltd.', 'email' => 'office@second.test']));

        $response = $this->withHeader('Host', 'evil.example')->invite(['email' => 'Person@Example.test', 'name' => 'Other Name', 'password' => 'x', 'designation' => 'Advisor'])->assertCreated();

        $invitation = CompanyInvitation::sole();
        $url = $response->json('invitation.url');
        $response->assertExactJson(['data' => null, 'invitation' => [
            'id' => $invitation->id,
            'email' => 'person@example.test',
            'url' => $url,
            'expires_at' => $invitation->expires_at->toJSON(),
            'email_sent' => true,
        ]]);
        $this->assertMatchesRegularExpression('~^https://books\.example\.test/invitation/[A-Za-z0-9]{40}$~', $url);
        $this->assertSame(7.0, round(now()->diffInDays($invitation->expires_at), 2));
        $this->assertSame(CompanyInvitation::hashToken($this->tokenIn($url)), $invitation->token_hash);
        $this->assertFalse(CompanyMembership::where('company_id', $this->secondCompany->id)->where('user_id', $this->person->id)->exists());
        $this->assertSame('Registered Name', $this->person->fresh()->name);
        $this->signIn($this->person, self::PASSWORD)->assertOk()->assertJsonCount(1, 'companies');

        Mail::assertSent(CompanyInvitationMail::class, function (CompanyInvitationMail $mail) use ($url): bool {
            $mail->assertHasTo('person@example.test');
            $mail->assertFrom(config('mail.from.address'), 'Second Test Company');
            $mail->assertHasReplyTo('office@second.test');
            $mail->assertHasSubject('Invitation to join Second Test Company');
            $mail->assertSeeInHtml($url);
            $mail->assertSeeInHtml('as Advisor');
            $mail->assertDontSeeInHtml('Registered Name');
            $mail->assertDontSeeInHtml('Enova');

            return true;
        });
    }

    public function test_an_invitation_is_kept_when_no_email_can_be_sent(): void
    {
        config(['mail.default' => 'log']);
        $this->invite()->assertCreated()->assertJsonPath('invitation.email_sent', false);

        Exceptions::fake();
        config(['mail.default' => 'array']);
        Mail::shouldReceive('to')->andThrow(new RuntimeException('No connection'));
        $url = $this->invite()->assertCreated()->assertJsonPath('invitation.email_sent', false)->json('invitation.url');

        Exceptions::assertReported(RuntimeException::class);
        $this->show($url)->assertJsonPath('data.status', 'open');
    }

    public function test_the_link_shows_the_company_and_nothing_about_the_login(): void
    {
        $url = $this->invite(['designation' => 'Advisor'])->json('invitation.url');

        $this->forCompany($this->firstCompany);
        $this->show($url)->assertOk()->assertExactJson(['data' => [
            'company_name' => 'Second Test Company',
            'email' => 'person@example.test',
            'designation' => 'Advisor',
            'status' => 'open',
            'expires_at' => CompanyInvitation::sole()->expires_at->toJSON(),
        ]]);

        $this->show(str_repeat('x', 40))->assertNotFound()->assertJsonPath('message', 'This invitation link is not valid.');
        $this->show(CompanyInvitation::sole()->token_hash)->assertNotFound();
        $this->accept(str_repeat('x', 40))->assertNotFound();
    }

    public function test_accepting_needs_both_passwords_ends_every_session_and_opens_the_company(): void
    {
        $url = $this->invite(['designation' => 'Advisor', 'phone' => '9811111111'])->json('invitation.url');
        $oldSession = $this->tokenOf($this->person);

        $this->accept($url, ['password' => 'wrong'])->assertUnprocessable()->assertExactJson(['message' => 'The password is not correct.']);
        $this->accept($url, ['new_password' => null])->assertJsonValidationErrors('new_password');
        $this->accept($url, ['new_password' => 'short', 'new_password_confirmation' => 'short'])->assertJsonValidationErrors('new_password');
        $this->accept($url, ['new_password_confirmation' => 'other'])->assertJsonValidationErrors('new_password');
        $this->accept($url, ['new_password' => self::PASSWORD, 'new_password_confirmation' => self::PASSWORD])->assertJsonValidationErrors('new_password');
        $this->requestAs($oldSession, 'GET', '/auth/me')->assertOk();
        $this->assertNull(CompanyInvitation::sole()->accepted_at);

        $response = $this->accept($url)->assertOk()
            ->assertJsonPath('user.email', 'person@example.test')
            ->assertJsonPath('user.designation', 'Advisor')
            ->assertJsonPath('user.phone', '9811111111')
            ->assertJsonPath('user.roles.*.slug', ['accountant'])
            ->assertJsonPath('company.id', $this->secondCompany->ulid)
            ->assertJsonCount(2, 'companies');

        $this->requestAs($oldSession, 'GET', '/auth/me')->assertUnauthorized();
        $this->assertSame(1, $this->person->tokens()->count());
        $this->requestAs($response->json('token'), 'GET', '/auth/me', company: $this->secondCompany)->assertOk();
        $this->requestAs($response->json('token'), 'GET', '/auth/me', company: $this->firstCompany)->assertOk()->assertJsonPath('user.roles.*.slug', ['viewer']);
        $this->signIn($this->person, self::PASSWORD)->assertUnprocessable();
        $this->signIn($this->person, self::NEW_PASSWORD)->assertOk();

        $this->show($url)->assertJsonPath('data.status', 'used');
        $this->accept($url, ['password' => self::NEW_PASSWORD, 'new_password' => 'Third-Pass-3', 'new_password_confirmation' => 'Third-Pass-3'])->assertJsonValidationErrors('invitation');
        $this->assertSame(1, CompanyMembership::where('company_id', $this->secondCompany->id)->where('user_id', $this->person->id)->count());

        $events = fn ($company): array => $this->inCompany($company, fn () => AuditLog::where('user_id', $this->person->id)->orderBy('id')->pluck('event')->all());
        $this->assertSame(['company_invitation.accepted', 'auth.password_changed', 'auth.login'], $events($this->secondCompany));
        $this->assertSame(['auth.login', 'auth.password_changed', 'auth.login'], $events($this->firstCompany), 'The first sign-in is the one of the old session.');
        $this->assertStringNotContainsString('Second', $this->inCompany($this->firstCompany, fn () => AuditLog::all()->toJson()));
    }

    public function test_spaces_at_the_ends_of_a_new_password_are_part_of_it(): void
    {
        $url = $this->invite()->json('invitation.url');
        $password = ' my new pass ';

        $this->accept($url, ['new_password' => $password, 'new_password_confirmation' => $password])->assertOk();

        $this->signIn($this->person, $password)->assertOk();
    }

    /**
     * Everything that can happen between the invitation and the click on its link.
     */
    #[DataProvider('eventsThatCloseAnInvitation')]
    public function test_an_invitation_that_is_no_longer_wanted_cannot_be_accepted(string $event, string $status): void
    {
        $url = $this->invite()->json('invitation.url');

        match ($event) {
            'time' => $this->travel(8)->days(),
            'cancelled' => $this->requestAs($this->inviterToken, 'DELETE', '/company-invitations/'.CompanyInvitation::sole()->id)->assertOk(),
            'company switched off' => $this->secondCompany->update(['is_active' => false]),
            'address changed' => $this->person->update(['email' => 'moved@example.test']),
            'inviter left' => $this->inviter->memberships()->update(['is_active' => false]),
            'inviter switched off' => $this->inviter->update(['is_active' => false]),
            'inviter lost the role' => $this->inCompany($this->secondCompany, fn () => $this->inviter->roles()->detach()),
            'removed after joining' => $this->joinCompany($this->person, $this->secondCompany, ['is_active' => false]),
        };

        $this->show($url)->assertOk()->assertJsonPath('data.status', $status);
        $this->accept($url)->assertUnprocessable()->assertJsonValidationErrors('invitation');
        $this->assertFalse(CompanyMembership::where('company_id', $this->secondCompany->id)->where('user_id', $this->person->id)->where('is_active', true)->exists());
        $this->assertTrue(password_verify(self::PASSWORD, $this->person->fresh()->password));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function eventsThatCloseAnInvitation(): array
    {
        return [
            'time' => ['time', 'expired'],
            'cancelled' => ['cancelled', 'cancelled'],
            'company switched off' => ['company switched off', 'cancelled'],
            'address changed' => ['address changed', 'cancelled'],
            'inviter left' => ['inviter left', 'cancelled'],
            'inviter switched off' => ['inviter switched off', 'cancelled'],
            'inviter lost the role' => ['inviter lost the role', 'cancelled'],
            'removed after joining' => ['removed after joining', 'cancelled'],
        ];
    }

    public function test_inviting_again_replaces_the_earlier_link(): void
    {
        $first = $this->invite()->json('invitation.url');
        $admin = $this->inCompany($this->secondCompany, fn () => Role::where('slug', 'admin')->value('id'));
        $second = $this->invite(['role_ids' => [$admin]])->json('invitation.url');

        $this->show($first)->assertNotFound();
        $this->accept($first)->assertNotFound();
        $this->assertSame(1, CompanyInvitation::count());
        $this->accept($second)->assertOk()->assertJsonPath('user.roles.*.slug', ['admin']);
    }

    public function test_an_invitation_by_the_server_operator_has_no_inviter(): void
    {
        $invited = $this->app->make(MembershipService::class)->invite($this->secondCompany, $this->person, [$this->role->id], null, null, null);

        $this->requestAs($this->inviterToken, 'GET', '/company-invitations')->assertOk()->assertJsonPath('data.0.invited_by', null);
        $this->accept($invited['url'])->assertOk()->assertJsonPath('company.id', $this->secondCompany->ulid);
    }

    public function test_the_list_shows_open_invitations_of_this_company_only(): void
    {
        $this->invite(['designation' => 'Advisor']);
        $invitation = CompanyInvitation::sole();
        $firstAdmin = $this->createMember($this->firstCompany);

        $this->requestAs($this->inviterToken, 'GET', '/company-invitations')->assertOk()->assertExactJson(['data' => [[
            'id' => $invitation->id,
            'email' => 'person@example.test',
            'roles' => ['Accountant'],
            'designation' => 'Advisor',
            'expires_at' => $invitation->expires_at->toJSON(),
            'invited_by' => ['id' => $this->inviter->id, 'name' => 'Second Admin'],
        ]]]);
        $firstToken = $this->tokenOf($firstAdmin);
        $this->requestAs($firstToken, 'GET', '/company-invitations')->assertOk()->assertExactJson(['data' => []]);

        $this->requestAs($firstToken, 'DELETE', "/company-invitations/{$invitation->id}")->assertNotFound();
        $this->requestAs($firstToken, 'DELETE', "/company-invitations/{$invitation->id}", company: $this->secondCompany)->assertForbidden();
        $this->assertNull($invitation->fresh()->revoked_at);

        $this->requestAs($this->inviterToken, 'DELETE', "/company-invitations/{$invitation->id}")->assertOk();
        $this->requestAs($this->inviterToken, 'DELETE', "/company-invitations/{$invitation->id}")->assertUnprocessable();
        $this->requestAs($this->inviterToken, 'GET', '/company-invitations')->assertExactJson(['data' => []]);
        $this->assertSame(['company_invitation.created', 'company_invitation.cancelled'], $this->inCompany($this->secondCompany, fn () => AuditLog::where('event', 'like', 'company_invitation.%')->orderBy('id')->pluck('event')->all()));
    }

    /**
     * The administrator of the first company may be signed in as this person.
     */
    public function test_nothing_in_the_app_tells_the_invited_person_about_the_invitation(): void
    {
        $this->invite();
        $session = $this->signIn($this->person, self::PASSWORD)->assertOk();

        foreach ([$session, $this->requestAs($session->json('token'), 'GET', '/auth/me')] as $response) {
            $this->assertStringNotContainsStringIgnoringCase('invitation', $response->getContent());
            $this->assertStringNotContainsString($this->secondCompany->ulid, $response->getContent());
        }
    }

    public function test_accepting_follows_the_limits_and_switches_of_signing_in(): void
    {
        $url = $this->invite()->json('invitation.url');

        for ($i = 1; $i <= 5; $i++) {
            $this->accept($url, ['password' => 'wrong'])->assertUnprocessable();
            $this->signIn($this->person, 'wrong')->assertUnprocessable();
        }
        $this->accept($url)->assertTooManyRequests()->assertHeader('Retry-After');
        $this->assertSame(10, AuditLog::where('event', 'auth.login_failed')->count());
        $this->assertSame(1, AuditLog::where('event', 'auth.login_blocked')->count());

        $this->travel(16)->minutes();
        $this->person->update(['is_active' => false]);
        $this->accept($url)->assertForbidden();
        $this->person->update(['is_active' => true]);
        $this->accept($url)->assertOk();
    }

    public function test_somebody_who_left_their_only_company_can_join_another(): void
    {
        $this->person->memberships()->update(['is_active' => false]);
        $url = $this->invite()->json('invitation.url');

        $this->accept($url)->assertOk()->assertJsonPath('company.id', $this->secondCompany->ulid)->assertJsonCount(1, 'companies');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function invite(array $overrides = []): TestResponse
    {
        return $this->requestAs($this->inviterToken, 'POST', '/users', [
            'name' => 'Person',
            'email' => $this->person->email,
            'role_ids' => [$this->role->id],
            ...$overrides,
        ]);
    }

    private function show(string $urlOrToken): TestResponse
    {
        return $this->getJson("/api/v1/public/invitations/{$this->tokenIn($urlOrToken)}");
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function accept(string $urlOrToken, array $overrides = []): TestResponse
    {
        return $this->postJson("/api/v1/public/invitations/{$this->tokenIn($urlOrToken)}/accept", [
            'password' => self::PASSWORD,
            'new_password' => self::NEW_PASSWORD,
            'new_password_confirmation' => self::NEW_PASSWORD,
            ...$overrides,
        ]);
    }

    private function tokenIn(string $url): string
    {
        return basename($url);
    }
}
