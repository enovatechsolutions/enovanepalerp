<?php

namespace Tests\Feature;

use App\Mail\CompanyInvitationMail;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompanyInvitation;
use App\Models\CompanySetting;
use App\Models\FiscalYear;
use App\Models\User;
use App\Support\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CompanyCommandsTest extends TestCase
{
    use RefreshDatabase;

    private const OPTIONS = [
        '--name' => 'Himal Traders',
        '--legal-name' => 'Himal Traders Pvt. Ltd.',
        '--pan' => '301234567',
        '--city' => 'Pokhara',
        '--province' => 'Gandaki',
        '--admin-name' => 'Maya Rai',
        '--admin-email' => 'Maya@Himal.test',
        '--admin-password' => 'first-password-1',
        '--no-interaction' => true,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'Asia/Kathmandu'));
        $this->app->make(CompanyContext::class)->forget();
    }

    public function test_company_create_makes_a_company_and_an_administrator_who_can_sign_in(): void
    {
        [$exitCode, $output] = $this->callCommand('company:create', [...self::OPTIONS, '--from-year' => '2082']);

        $this->assertSame(0, $exitCode, $output);
        $company = Company::where('name', 'Himal Traders')->sole();
        $this->assertStringContainsString($company->ulid, $output);
        $this->assertStringNotContainsString('first-password-1', $output);
        $this->inCompany($company, function (): void {
            $this->assertSame(['301234567', 'Pokhara', 'Gandaki'], array_values(CompanySetting::sole()->only(['pan_number', 'city', 'province'])));
            $this->assertSame(['2082/83', '2083/84'], FiscalYear::orderBy('code')->pluck('code')->all());
            $this->assertStringNotContainsString('first-password-1', AuditLog::get()->toJson());
        });

        $this->postJson('/api/v1/auth/login', ['email' => 'maya@himal.test', 'password' => 'first-password-1'])
            ->assertOk()
            ->assertJsonPath('company.id', $company->ulid)
            ->assertJsonPath('user.roles.0.slug', 'admin');
    }

    public function test_company_create_asks_for_what_is_missing(): void
    {
        $this->artisan('company:create')
            ->expectsQuestion('Company name', 'Himal Traders')
            ->expectsQuestion('Legal name', 'Himal Traders')
            ->expectsQuestion('PAN (9 digits, may stay empty)', '')
            ->expectsQuestion('City', 'Pokhara')
            ->expectsQuestion('Province', 'Gandaki')
            ->expectsQuestion('Email of the administrator', 'maya@himal.test')
            ->expectsQuestion('Name of the administrator', 'Maya Rai')
            ->expectsQuestion('Password for maya@himal.test (at least 8 characters, empty to generate one)', 'first-password-1')
            ->expectsQuestion('The same password again', 'first-password-1')
            ->doesntExpectOutputToContain('first-password-1')
            ->assertSuccessful();

        $this->assertTrue(Hash::check('first-password-1', User::sole()->password));
        $this->inCompany(Company::where('name', 'Himal Traders')->sole(), fn () => $this->assertNull(CompanySetting::sole()->pan_number));
    }

    public function test_a_generated_password_is_shown_once_and_works(): void
    {
        [$exitCode, $output] = $this->callCommand('company:create', array_diff_key(self::OPTIONS, ['--admin-password' => true]));

        $this->assertSame(0, $exitCode, $output);
        $this->assertTrue(Hash::check($this->shownPassword($output), User::sole()->password));
    }

    public function test_a_person_with_a_login_is_only_invited_to_the_new_company(): void
    {
        $person = $this->createMember($this->firstCompany, 'viewer', ['email' => 'maya@himal.test', 'password' => 'known-password']);

        [$exitCode, $output] = $this->callCommand('company:create', self::OPTIONS);

        $this->assertSame(0, $exitCode, $output);
        $company = Company::where('name', 'Himal Traders')->sole();
        $this->assertSame(0, $company->memberships()->count());
        $this->assertTrue(Hash::check('known-password', $person->fresh()->password));
        $this->assertInvitationShown($output, $company, $person);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    #[DataProvider('unusableInput')]
    public function test_company_create_refuses_unusable_input_and_creates_nothing(array $changes, string $message): void
    {
        $companies = Company::count();

        [$exitCode, $output] = $this->callCommand('company:create', array_filter([...self::OPTIONS, ...$changes], fn (mixed $value): bool => $value !== null));

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString($message, $output);
        $this->assertSame([$companies, 0], [Company::count(), User::count()]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function unusableInput(): array
    {
        return [
            'no name' => [['--name' => null], 'The name field is required.'],
            'no city' => [['--city' => null], 'The city field is required.'],
            'PAN with letters' => [['--pan' => '30123456A'], 'The PAN must have 9 digits.'],
            'no administrator' => [['--admin-email' => null], 'The admin email field is required.'],
            'not an email' => [['--admin-email' => 'maya'], 'The admin email field must be a valid email address.'],
            'no name for a new login' => [['--admin-name' => null], 'The admin name field is required.'],
            'short password' => [['--admin-password' => 'short'], 'The password must have at least 8 characters.'],
            'year in the future' => [['--from-year' => '2084'], 'The first fiscal year must start between 2075 and 2083 (BS).'],
            'year that is no number' => [['--from-year' => 'last'], 'The from year field must be an integer.'],
        ];
    }

    public function test_company_list_shows_every_company(): void
    {
        $this->createMember($this->firstCompany);
        $this->joinCompany(User::factory()->create(), $this->firstCompany, ['is_active' => false]);
        $this->secondCompany->update(['is_active' => false]);

        $created = $this->firstCompany->created_at->toDateString();

        $this->artisan('company:list')
            ->expectsTable(['Id', 'Name', 'Status', 'Active people', 'Created'], [
                [$this->firstCompany->ulid, 'First Test Company', 'active', '1', $created],
                [$this->secondCompany->ulid, 'Second Test Company', 'deactivated', '0', $created],
            ])
            ->assertSuccessful();
    }

    public function test_deactivating_a_company_closes_only_that_company_until_it_is_activated(): void
    {
        $this->travelTo(now()->addSecond());
        $own = $this->createMember($this->firstCompany)->createToken('web-spa')->plainTextToken;
        $other = $this->createMember($this->secondCompany)->createToken('web-spa')->plainTextToken;
        $status = function (string $token): int {
            $this->app->make('auth')->forgetGuards();

            return $this->withToken($token)->getJson('/api/v1/auth/me')->status();
        };
        $this->assertSame([200, 200], [$status($own), $status($other)]);

        $this->artisan('company:deactivate', ['company' => 'First Test Company'])->assertSuccessful();
        $this->assertSame([401, 200], [$status($own), $status($other)]);

        $this->artisan('company:activate', ['company' => strtoupper($this->firstCompany->ulid)])->assertSuccessful();
        $this->assertSame([200, 200], [$status($own), $status($other)]);

        $this->inCompany($this->firstCompany, fn () => $this->assertSame(['company.deactivated', 'company.activated'], AuditLog::where('event', 'like', 'company.%')->orderBy('id')->pluck('event')->all()));
    }

    public function test_an_unknown_or_ambiguous_company_is_refused(): void
    {
        $this->secondCompany->update(['name' => 'First Test Company']);

        $this->artisan('company:deactivate', ['company' => 'First'])->expectsOutputToContain('No company has this id or exact name.')->assertFailed();
        $this->artisan('company:deactivate', ['company' => 'First Test Company'])->expectsOutputToContain('Several companies have this name. Use the id from "php artisan company:list".')->assertFailed();
        $this->artisan('company:deactivate', ['company' => 'first test company'])->assertFailed();

        $this->assertSame(2, Company::where('is_active', true)->count());
    }

    /**
     * Administrators choose the names of their companies. None may pose as another one in a command.
     */
    public function test_an_id_wins_over_a_company_that_is_named_like_it(): void
    {
        $this->secondCompany->update(['name' => $this->firstCompany->ulid]);

        $this->artisan('company:deactivate', ['company' => $this->firstCompany->ulid])->assertSuccessful();

        $this->assertSame([false, true], [$this->firstCompany->fresh()->is_active, $this->secondCompany->fresh()->is_active]);
    }

    public function test_company_invite_admin_invites_a_person_with_a_login(): void
    {
        $this->callCommand('company:create', self::OPTIONS);
        $company = Company::where('name', 'Himal Traders')->sole();
        $person = $this->createMember($this->firstCompany, 'viewer', ['email' => 'hari@first.test']);

        [$exitCode, $output] = $this->callCommand('company:invite-admin', ['company' => 'Himal Traders', 'email' => ' Hari@First.test ', '--no-interaction' => true]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertInvitationShown($output, $company, $person);

        [$exitCode, $output] = $this->callCommand('company:invite-admin', ['company' => 'Himal Traders', 'email' => 'maya@himal.test', '--no-interaction' => true]);
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('This person is already in your list.', $output);
        $this->assertStringContainsString('user:reset-password', $output);
    }

    public function test_company_invite_admin_creates_a_login_for_a_new_person(): void
    {
        $this->callCommand('company:create', self::OPTIONS);
        $company = Company::where('name', 'Himal Traders')->sole();

        [$exitCode, $output] = $this->callCommand('company:invite-admin', ['company' => $company->ulid, 'email' => 'hari@himal.test', '--admin-name' => 'Hari Rai', '--no-interaction' => true]);

        $this->assertSame(0, $exitCode, $output);
        $person = User::where('email', 'hari@himal.test')->sole();
        $this->assertTrue(Hash::check($this->shownPassword($output), $person->password));
        $this->assertTrue($this->inCompany($company, fn () => $person->hasRole('admin')));
    }

    public function test_company_invite_admin_refuses_a_deactivated_company(): void
    {
        $this->firstCompany->update(['is_active' => false]);

        [$exitCode, $output] = $this->callCommand('company:invite-admin', ['company' => 'First Test Company', 'email' => 'hari@himal.test', '--admin-name' => 'Hari Rai', '--no-interaction' => true]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('company:activate', $output);
        $this->assertSame(0, User::count());
    }

    public function test_user_reset_password_ends_every_session(): void
    {
        $person = $this->createMember($this->firstCompany, 'viewer', ['email' => 'maya@himal.test', 'password' => 'old-password']);
        $other = $this->createMember($this->firstCompany);
        $person->createToken('web-spa');
        $person->createToken('web-spa');
        $other->createToken('web-spa');

        $this->artisan('user:reset-password', ['email' => 'Maya@Himal.test'])
            ->expectsQuestion('Password for maya@himal.test (at least 8 characters, empty to generate one)', 'new-password-1')
            ->expectsQuestion('The same password again', 'new-password-1')
            ->doesntExpectOutputToContain('new-password-1')
            ->assertSuccessful();

        $this->assertTrue(Hash::check('new-password-1', $person->fresh()->password));
        $this->assertSame([0, 1], [$person->tokens()->count(), $other->tokens()->count()]);
        $this->inCompany($this->firstCompany, function () use ($person): void {
            $entry = AuditLog::where('event', 'auth.password_changed')->sole();
            $this->assertSame([$person->id, null, 'server operator'], [$entry->auditable_id, $entry->user_id, $entry->new_values['changed_by']]);
        });

        [$exitCode, $output] = $this->callCommand('user:reset-password', ['email' => 'maya@himal.test', '--no-interaction' => true]);
        $this->assertSame(0, $exitCode, $output);
        $this->assertTrue(Hash::check($this->shownPassword($output), $person->fresh()->password));
    }

    public function test_user_reset_password_changes_nothing_after_a_mistake(): void
    {
        $person = $this->createMember($this->firstCompany, 'viewer', ['email' => 'maya@himal.test', 'password' => 'old-password']);
        $question = 'Password for maya@himal.test (at least 8 characters, empty to generate one)';

        $this->artisan('user:reset-password', ['email' => 'nobody@himal.test'])->expectsOutputToContain('No login has this email address.')->assertFailed();
        $this->artisan('user:reset-password', ['email' => 'maya@himal.test'])->expectsQuestion($question, 'new-password-1')->expectsQuestion('The same password again', 'new-password-2')
            ->expectsOutputToContain('The two passwords are different.')->assertFailed();
        $this->artisan('user:reset-password', ['email' => 'maya@himal.test'])->expectsQuestion($question, 'short')->expectsQuestion('The same password again', 'short')
            ->expectsOutputToContain('at least 8 characters')->assertFailed();

        $this->assertTrue(Hash::check('old-password', $person->fresh()->password));
    }

    public function test_user_change_email_moves_a_login_that_no_administrator_may_change(): void
    {
        $person = $this->createMember($this->firstCompany, 'viewer', ['email' => 'maya@himal.test', 'password' => 'old-password']);
        $this->joinCompany($person, $this->secondCompany);
        $this->createMember($this->firstCompany, attributes: ['email' => 'taken@himal.test']);

        foreach ([['nobody@himal.test', 'new@himal.test', 'No login has this email address.'], ['maya@himal.test', 'new', 'must be a valid email address'], ['maya@himal.test', 'Taken@himal.test', 'This email cannot be used.']] as [$email, $newEmail, $message]) {
            $this->artisan('user:change-email', ['email' => $email, 'new-email' => $newEmail])->expectsOutputToContain($message)->assertFailed();
        }
        $this->assertSame('maya@himal.test', $person->fresh()->email);

        $this->artisan('user:change-email', ['email' => 'Maya@Himal.test', 'new-email' => ' Maya.Rai@Himal.test '])->assertSuccessful();

        $this->postJson('/api/v1/auth/login', ['email' => 'maya.rai@himal.test', 'password' => 'old-password'])->assertOk();

        foreach ([$this->firstCompany, $this->secondCompany] as $company) {
            $this->inCompany($company, function () use ($person): void {
                $entry = AuditLog::where('event', 'auth.email_changed')->sole();
                $this->assertSame([$person->id, 'maya@himal.test', 'maya.rai@himal.test', 'server operator'], [$entry->auditable_id, $entry->old_values['email'], $entry->new_values['email'], $entry->new_values['changed_by']]);
            });
        }
    }

    private function assertInvitationShown(string $output, Company $company, User $person): void
    {
        $invitation = CompanyInvitation::sole();
        $this->assertSame([$company->id, $person->id, null], [$invitation->company_id, $invitation->user_id, $invitation->invited_by]);
        $this->assertSame(['admin'], $this->inCompany($company, fn () => $person->roles()->getRelated()->newQuery()->whereKey($invitation->role_ids)->pluck('slug')->all()));
        $this->assertSame(1, preg_match('#'.preg_quote(config('app.url'), '#').'/invitation/(\w{40})\s#', $output, $matches), $output);
        $this->assertSame($invitation->token_hash, hash('sha256', $matches[1]));
        Mail::assertSent(CompanyInvitationMail::class, fn (CompanyInvitationMail $mail): bool => $mail->hasTo($person->email));
    }

    private function shownPassword(string $output): string
    {
        $this->assertSame(1, preg_match_all('/^Password: (\S+)$/m', $output, $matches), $output);

        return $matches[1][0];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{int, string}
     */
    private function callCommand(string $command, array $parameters): array
    {
        return [$this->withoutMockingConsoleOutput()->artisan($command, $parameters), Artisan::output()];
    }
}
