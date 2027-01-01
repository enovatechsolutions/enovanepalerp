<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * The one check of an email and a password, for signing in and for accepting an invitation. A second
 * place with its own rules would be a second place to guess.
 */
class PasswordCheck
{
    /** For every new password. The hash function cannot store a zero byte. */
    public const NEW_PASSWORD_RULES = ['string', 'min:8', 'not_regex:/\x00/'];

    private const MAX_ATTEMPTS_PER_ACCOUNT = 10;

    private const ATTEMPT_WINDOW_SECONDS = 900;

    public function __construct(private readonly AuditLogger $auditLogger) {}

    /**
     * Gives the person, or ends the request with the refusal. Use lock() before acting on the result.
     */
    public function verify(string $email, #[SensitiveParameter] string $password, string $refusal = 'Invalid email or password.'): User
    {
        $person = User::findByEmail($email);
        $attemptsKey = $this->attemptsKey($email);
        $attempts = RateLimiter::hit($attemptsKey, self::ATTEMPT_WINDOW_SECONDS);

        if ($attempts > self::MAX_ATTEMPTS_PER_ACCOUNT) {
            $this->refuseBlocked($attemptsKey, $attempts, $email, $person);
        }

        $isRight = Hash::check($password, $person->password ?? $this->hashOfNobody());

        if (! $person || ! $isRight) {
            $this->record('auth.login_failed', $person, ['email' => $email]);
            $this->refuse(422, $refusal);
        }

        if (! $person->is_active) {
            $this->refuseInactive($person);
        }

        RateLimiter::clear($attemptsKey);

        return $person;
    }

    /**
     * Checking a password takes long enough for somebody to change it meanwhile. Call this first in
     * the transaction that acts on the check: it ends the request when the login is no longer the
     * one that was checked.
     */
    public function lock(User $verified, string $refusal = 'Invalid email or password.'): User
    {
        $person = $verified->lockedCopy();

        if (! $person->is_active || ! hash_equals($verified->password, $person->password)) {
            $this->refuse(422, $refusal);
        }

        return $person;
    }

    /**
     * The hash of a new password that other people who know the current one do not know.
     */
    public function hashOfDifferent(#[SensitiveParameter] string $newPassword, User $person): string
    {
        if (Hash::check($newPassword, $person->password)) {
            throw ValidationException::withMessages(['new_password' => 'Choose a password that is different from the current one.']);
        }

        return Hash::make($newPassword);
    }

    public function refuseInactive(User $person): never
    {
        $this->record('auth.login_failed', $person, ['email' => $person->email, 'reason' => 'inactive account']);
        $this->refuse(403, 'Your account is deactivated. Contact an administrator.');
    }

    /**
     * Counts attempts per email rather than per address, because guesses can come from many addresses.
     * Unknown emails are counted too, so the limit does not reveal which accounts exist.
     */
    private function attemptsKey(string $email): string
    {
        return 'login-account:'.hash('sha256', User::normalizeEmail($email));
    }

    /**
     * No password fits this hash. Checking it takes as long as a real one, so the time of the answer
     * does not reveal which emails have a login.
     */
    private function hashOfNobody(): string
    {
        return sprintf('$2y$%02d$', config('hashing.bcrypt.rounds')).str_repeat('x', 53);
    }

    /**
     * Only the first blocked attempt is audited, so continued guessing cannot flood the audit log.
     */
    private function refuseBlocked(string $attemptsKey, int $attempts, string $email, ?User $person): never
    {
        if ($attempts === self::MAX_ATTEMPTS_PER_ACCOUNT + 1) {
            $this->record('auth.login_blocked', $person, ['email' => $email]);
        }

        $seconds = max(1, RateLimiter::availableIn($attemptsKey));
        $minutes = (int) ceil($seconds / 60);

        $this->refuse(
            429,
            "Too many failed sign-in attempts. Try again in {$minutes} ".Str::plural('minute', $minutes).'.',
            ['Retry-After' => $seconds],
        );
    }

    /**
     * An unknown email belongs to no company, so only the server operator can see such attempts.
     *
     * @param  array<string, string>  $details
     */
    private function record(string $event, ?User $person, array $details): void
    {
        if ($person) {
            $this->auditLogger->logForPerson($event, $person, $details);

            return;
        }

        Log::info("{$event} for an unknown email.", [...$details, 'ip_address' => request()->ip()]);
    }

    /**
     * @param  array<string, int>  $headers
     */
    private function refuse(int $status, string $message, array $headers = []): never
    {
        abort(response()->json(['message' => $message], $status, $headers));
    }
}
