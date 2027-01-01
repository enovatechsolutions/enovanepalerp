<?php

namespace Tests\Feature;

use App\Mail\SignupMail;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompanySetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\SendsBearerRequests;
use Tests\TestCase;

class CompanySignupTest extends TestCase
{
    use RefreshDatabase;
    use SendsBearerRequests;

    private const EMAIL = 'founder+books@example.test';

    private const PASSWORD = 'Founder-Pass-1';

    protected function setUp(): void
    {
        parent::setUp();

        config(['companies.allow_signup' => true, 'app.url' => 'https://books.example.test']);
        Mail::fake();
    }

    public function test_the_owner_of_a_confirmed_email_becomes_administrator_of_a_new_company(): void
    {
        $link = $this->linkFor(' Founder+Books@Example.test ');

        $this->assertStringStartsWith('https://books.example.test/signup/confirm?', $link);
        $this->assertSame(0, User::count(), 'Nothing is stored before the email is confirmed.');
        $this->show($link)->assertOk()->assertExactJson(['data' => ['email' => self::EMAIL, 'has_login' => false]]);

        $response = $this->confirm($link)->assertCreated()
            ->assertJsonPath('user.name', 'Founder')
            ->assertJsonPath('user.email', self::EMAIL)
            ->assertJsonPath('user.roles.*.slug', ['admin'])
            ->assertJsonPath('company.company_name', 'Himal Traders')
            ->assertJsonPath('company.pan_number', '601234567')
            ->assertJsonPath('companies.*.name', ['Himal Traders']);

        $company = Company::where('ulid', $response->json('company.id'))->sole();
        $token = $response->json('token');
        $this->requestAs($token, 'GET', '/users', company: $company)->assertOk()->assertJsonPath('data.*.email', [self::EMAIL]);
        $this->requestAs($token, 'GET', '/users', company: $this->firstCompany)->assertForbidden();
        $this->signIn(self::EMAIL, self::PASSWORD)->assertOk();

        $settings = $this->inCompany($company, fn () => CompanySetting::sole());
        $this->assertSame(['Himal Traders', 'Pokhara', 'Gandaki'], [$settings->legal_name, $settings->city, $settings->province]);
        $this->assertSame(1, $this->inCompany($company, fn () => AuditLog::where('event', 'user.created')->count()));
    }

    public function test_a_link_creates_only_one_company(): void
    {
        $first = $this->linkFor();
        $second = $this->linkFor();
        $this->confirm($first)->assertCreated();

        foreach ([$first, $second] as $link) {
            $this->show($link)->assertOk()->assertJsonPath('data.has_login', true);
            $this->confirm($link, ['password' => 'Another-Pass-2', 'password_confirmation' => 'Another-Pass-2'])->assertJsonValidationErrors('email');
        }

        $this->assertSame(3, Company::count());
        $this->signIn(self::EMAIL, self::PASSWORD)->assertOk();
    }

    public function test_only_the_email_that_received_the_link_can_be_used(): void
    {
        $link = $this->linkFor();
        $forOther = str_replace(rawurlencode(self::EMAIL), rawurlencode('other@example.test'), $link);
        $this->assertNotSame($link, $forOther);

        foreach ([$forOther, strtok($link, '?'), substr($link, 0, -1)] as $broken) {
            $this->show($broken)->assertForbidden()->assertJsonPath('message', 'This link is not complete or has expired. Ask for a new one.');
            $this->confirm($broken)->assertForbidden();
        }

        $this->confirm($link, ['email' => 'other@example.test'])->assertCreated()->assertJsonPath('user.email', self::EMAIL);
        $this->assertSame([self::EMAIL], User::pluck('email')->all());
    }

    public function test_a_link_expires_after_a_day(): void
    {
        $link = $this->linkFor();

        $this->travel(23)->hours();
        $this->show($link)->assertOk();

        $this->travel(2)->hours();
        $this->show($link)->assertForbidden();
        $this->confirm($link)->assertForbidden();
        $this->assertNothingWasCreated();
    }

    public function test_the_answer_does_not_reveal_who_has_a_login(): void
    {
        $member = $this->createMember($this->firstCompany, attributes: ['email' => 'member@example.test']);

        $unknown = $this->askForLink(self::EMAIL)->assertAccepted();
        $known = $this->askForLink('Member@Example.test')->assertAccepted();

        $this->assertSame($unknown->getContent(), $known->getContent());
        Mail::assertSent(SignupMail::class, function (SignupMail $mail) use ($member): bool {
            if (! $mail->hasTo($member->email)) {
                return false;
            }

            $mail->assertSeeInHtml('already has a login');
            $mail->assertSeeInHtml('https://books.example.test/login');
            $mail->assertDontSeeInHtml('/signup/confirm');

            return true;
        });
    }

    public function test_only_complete_answers_create_a_company(): void
    {
        $link = $this->linkFor();

        foreach ([
            'name' => '', 'password' => 'short', 'company_name' => '', 'pan_number' => '12', 'city' => '', 'province' => '',
        ] as $field => $value) {
            $this->confirm($link, [$field => $value])->assertJsonValidationErrors($field);
        }
        $this->confirm($link, ['password_confirmation' => 'different'])->assertJsonValidationErrors('password');

        $this->assertNothingWasCreated();
    }

    public function test_a_company_that_cannot_be_finished_leaves_nothing_behind(): void
    {
        $link = $this->linkFor();
        Exceptions::fake();
        AuditLog::creating(fn () => throw new RuntimeException('Stopped halfway.'));

        $this->confirm($link)->assertServerError();

        $this->assertNothingWasCreated();
    }

    public function test_the_server_operator_decides_whether_people_can_sign_up(): void
    {
        $link = $this->linkFor();
        $this->get('/login')->assertOk()->assertSee('name="company-signup"', escape: false);

        config(['companies.allow_signup' => false]);

        $this->get('/login')->assertOk()->assertDontSee('company-signup');
        $this->askForLink('other@example.test')->assertForbidden();
        $this->show($link)->assertForbidden();
        $this->confirm($link)->assertForbidden();
        Mail::assertSentCount(1);
        $this->assertNothingWasCreated();
    }

    public function test_a_mailbox_cannot_be_flooded(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->askForLink()->assertAccepted();
        }
        $this->travel(2)->minutes();

        $this->askForLink(strtoupper(self::EMAIL))->assertTooManyRequests();
        $this->askForLink('other@example.test')->assertAccepted();
        Mail::assertSentCount(4);

        $this->travel(1)->hours();
        $this->askForLink()->assertAccepted();
    }

    public function test_an_email_that_cannot_be_sent_is_reported_and_not_counted(): void
    {
        Exceptions::fake();
        Mail::shouldReceive('to')->times(4)->andThrow(new RuntimeException('No connection'));

        for ($i = 0; $i < 4; $i++) {
            $this->askForLink()->assertServiceUnavailable();
        }

        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_a_live_server_without_a_mailer_does_not_promise_an_email(): void
    {
        Exceptions::fake();
        config(['mail.default' => 'log']);
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->askForLink()->assertServiceUnavailable();

        Mail::assertNothingSent();
        Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), 'MAIL_MAILER'));
    }

    private function assertNothingWasCreated(): void
    {
        $this->assertSame(0, User::count());
        $this->assertSame(2, Company::count());
    }

    private function askForLink(string $email = self::EMAIL): TestResponse
    {
        return $this->postJson('/api/v1/public/signup', ['email' => $email]);
    }

    /**
     * The link in the email that the request sends.
     */
    private function linkFor(string $email = self::EMAIL): string
    {
        $this->askForLink($email)->assertAccepted();

        $mail = Mail::sent(SignupMail::class)->last();
        $mail->assertHasTo(self::EMAIL);
        $mail->assertSeeInHtml($mail->payload['signup_url']);
        $mail->assertSeeInText($mail->payload['signup_url']);

        return $mail->payload['signup_url'];
    }

    private function show(string $link): TestResponse
    {
        return $this->getJson($this->apiAddress($link));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function confirm(string $link, array $overrides = []): TestResponse
    {
        return $this->postJson($this->apiAddress($link), [
            'name' => 'Founder',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'company_name' => 'Himal Traders',
            'pan_number' => '601234567',
            'city' => 'Pokhara',
            'province' => 'Gandaki',
            ...$overrides,
        ]);
    }

    /**
     * The page sends the query of its own address to the server, as the app does.
     */
    private function apiAddress(string $link): string
    {
        return '/api/v1/public/signup/confirm?'.parse_url($link, PHP_URL_QUERY);
    }
}
