<?php

namespace App\Services;

use App\Mail\SignupMail;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\NewAccessToken;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Lets somebody without a login create a company. The email is proven first: nothing is stored and no
 * password is taken before the link sent to it is opened. Otherwise a stranger could prepare a login
 * for the mailbox of somebody else and wait until its owner confirms it.
 *
 * The signed link is the only record of a request. It is spent as soon as its email has a login.
 */
class SignupService
{
    public const CONFIRM_ROUTE = 'public.signup.confirm';

    private const LINK_HOURS = 24;

    private const MAX_EMAILS_PER_HOUR = 3;

    public function __construct(
        private readonly CompanyProvisioner $provisioner,
        private readonly MembershipService $memberships,
        private readonly CloudPlan $cloudPlan,
    ) {}

    /**
     * An email that has a login gets a message too, so the answer does not reveal which emails have one.
     */
    public function sendLink(string $email): void
    {
        $email = User::normalizeEmail($email);
        $limitKey = 'signup-email:'.hash('sha256', $email);

        // Counted per mailbox, because requests that flood one can come from many addresses.
        if (RateLimiter::hit($limitKey, 3600) > self::MAX_EMAILS_PER_HOUR) {
            abort(429, 'This address has received several emails already. Look in the spam folder, or try again in an hour.');
        }

        try {
            $this->refuseMailerThatSendsNothing();
            Mail::to($email)->send(new SignupMail([
                'signup_url' => $this->hasLogin($email) ? null : $this->linkFor($email),
                'login_url' => $this->appUrl('/login'),
                'valid_hours' => self::LINK_HOURS,
            ]));
        } catch (Throwable $exception) {
            report($exception);
            RateLimiter::decrement($limitKey, 3600);
            abort(503, 'The email could not be sent. Try again later.');
        }
    }

    public function hasLogin(string $email): bool
    {
        return User::findByEmail($email) !== null;
    }

    /**
     * Creates the company with this person as its administrator. Call it only with an email that was proven.
     *
     * @param  array{name: string, password: string, company_name: string, legal_name?: ?string, pan_number?: ?string, city: string, province: string}  $data
     * @return array{person: User, company: Company, token: NewAccessToken}
     */
    public function complete(string $email, #[SensitiveParameter] array $data): array
    {
        return DB::transaction(function () use ($email, $data): array {
            $person = null;

            $company = $this->provisioner->create(
                Arr::only($data, array_keys(CompanyProvisioner::PROFILE_RULES)),
                function (Company $company) use ($email, $data, &$person): void {
                    $person = $this->createAdministrator($company, $email, $data);
                    $this->cloudPlan->start($company, $person);
                },
            );

            return ['person' => $person, 'company' => $company, 'token' => $person->createToken('web-spa')];
        });
    }

    /**
     * @param  array{name: string, password: string}  $data
     */
    private function createAdministrator(Company $company, string $email, #[SensitiveParameter] array $data): User
    {
        try {
            return $this->memberships->createLogin(
                $company,
                ['name' => $data['name'], 'email' => $email, 'password' => $data['password']],
                Role::where('slug', 'admin')->pluck('id')->all(),
            );
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'This email cannot be used. If you have a login already, sign in.']);
        }
    }

    /**
     * The address of the server comes from the configuration. The request could name another one.
     */
    private function linkFor(string $email): string
    {
        $signed = URL::temporarySignedRoute(self::CONFIRM_ROUTE, now()->addHours(self::LINK_HOURS), ['email' => $email], absolute: false);

        return $this->appUrl('/signup/confirm?'.parse_url($signed, PHP_URL_QUERY));
    }

    private function appUrl(string $path): string
    {
        return rtrim((string) config('app.url'), '/').$path;
    }

    /**
     * On a developer's computer the link is read from the log. Real visitors would wait for it in vain.
     */
    private function refuseMailerThatSendsNothing(): void
    {
        if (config('mail.default') === 'log' && app()->isProduction()) {
            throw new RuntimeException('Signing up needs a real MAIL_MAILER. "log" sends nothing.');
        }
    }
}
