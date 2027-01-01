<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\User;
use App\Support\CompanyContext;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Contracts\HasAbilities;
use Laravel\Sanctum\PersonalAccessToken;

class AuditLogger
{
    public function __construct(private readonly CompanyContext $context) {}

    /**
     * Writes to the audit log of the selected company.
     *
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    public function log(
        string $event,
        ?Model $auditable = null,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?int $userId = null,
    ): AuditLog {
        $request = request();

        return AuditLog::create([
            'user_id' => $userId ?? Auth::id(),
            'event' => $event,
            'auditable_type' => $auditable ? $auditable->getMorphClass() : null,
            'auditable_id' => $auditable?->getKey(),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
            'created_at' => now(),
        ]);
    }

    /**
     * Writes an event about a login to every company the person can open now, or to all companies of
     * somebody who can open none. Call it after the transaction: a company whose log cannot be
     * written must stop neither the request nor the other companies.
     *
     * @param  array<string, mixed>|null  $newValues
     * @param  array<string, mixed>|null  $oldValues
     */
    public function logForPerson(string $event, User $person, ?array $newValues = null, ?int $userId = null, ?array $oldValues = null): void
    {
        $companies = $person->activeCompanies()->get();

        foreach ($companies->isEmpty() ? $person->companies()->get() : $companies as $company) {
            $this->tryInCompany($company, fn () => $this->log($event, $person, $oldValues, $newValues, $userId));
        }
    }

    /**
     * Records a sign-in in a company when the company is first opened with that session. Another
     * company of the same person does not learn when the person works elsewhere.
     */
    public function logSignIn(User $person, ?Company $company, ?HasAbilities $token): void
    {
        if (! $company || ! $token instanceof PersonalAccessToken) {
            return;
        }

        $lifetime = now()->addMinutes(config('sanctum.expiration') ?: 43200);

        if (Cache::add("sign-in-recorded:{$token->getKey()}:{$company->id}", true, $lifetime)) {
            $this->tryInCompany($company, fn () => $this->log('auth.login', $person, null, ['email' => $person->email], $person->id));
        }
    }

    public function logSignOut(User $person, ?Company $company): void
    {
        if ($company) {
            $this->tryInCompany($company, fn () => $this->log('auth.logout', $person, null, null, $person->id));
        }
    }

    /**
     * @param  Closure(): mixed  $callback
     */
    private function tryInCompany(Company $company, Closure $callback): void
    {
        rescue(fn () => $this->context->run($company, $callback));
    }
}
