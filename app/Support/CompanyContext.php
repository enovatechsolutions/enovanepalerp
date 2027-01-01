<?php

namespace App\Support;

use App\Models\Company;
use App\Models\User;
use Closure;
use Illuminate\Auth\AuthManager;
use LogicException;

/**
 * Holds the company whose books are open. The database connection reads it for every query on a
 * company table and refuses to run one while no company is selected.
 */
final class CompanyContext
{
    private ?Company $company = null;

    public function __construct(private readonly AuthManager $auth) {}

    public function current(): ?Company
    {
        return $this->company;
    }

    public function currentOrFail(): Company
    {
        return $this->company ?? throw new LogicException('No company is selected.');
    }

    public function id(): int
    {
        return $this->currentOrFail()->id;
    }

    /**
     * Selects a company until further notice. Prefer run(), which always puts the previous one back.
     */
    public function use(?Company $company): void
    {
        $isSameCompany = $this->company?->getKey() === $company?->getKey();
        $this->company = $company;

        if (! $isSameCompany) {
            $this->forgetLoadedRoles();
        }
    }

    public function forget(): void
    {
        $this->use(null);
    }

    /**
     * Runs the callback for a company and selects the previous one again afterwards, also when the
     * callback fails. Load every model inside the callback: a model keeps no note of its company.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function run(Company $company, Closure $callback): mixed
    {
        $previous = $this->company;
        $this->use($company);

        try {
            return $callback();
        } finally {
            $this->use($previous);
        }
    }

    /**
     * Roles belong to a company, so the signed-in person's loaded roles end with the selection.
     */
    private function forgetLoadedRoles(): void
    {
        if (! $this->auth->hasResolvedGuards() || ! $this->auth->guard()->hasUser()) {
            return;
        }

        $user = $this->auth->guard()->user();

        if ($user instanceof User) {
            $user->unsetRelation('roles');
        }
    }
}
