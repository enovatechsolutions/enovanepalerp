<?php

namespace App\Providers;

use App\Models\CompanyInvitation;
use App\Models\User;
use App\Support\CompanyContext;
use App\Support\Database\CompanyMariaDbConnection;
use App\Support\Database\CompanyMySqlConnection;
use App\Support\Database\CompanyStatementCheck;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(CompanyContext::class);
        $this->keepCompaniesApartInTheDatabase();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        DB::prohibitDestructiveCommands($this->app->isProduction());
        $this->refuseTokensWithoutAccess();
        $this->bindPeopleToTheSelectedCompany();
    }

    /**
     * Only these connections filter by company, so a database of another kind would mix them.
     */
    private function keepCompaniesApartInTheDatabase(): void
    {
        foreach (['mysql' => CompanyMySqlConnection::class, 'mariadb' => CompanyMariaDbConnection::class] as $driver => $class) {
            Connection::resolverFor($driver, function (mixed $pdo, string $database, string $prefix, array $config) use ($class): Connection {
                $connection = new $class($pdo, $database, $prefix, $config);

                return $connection->beforeExecuting(fn (string $sql) => $this->app->make(CompanyStatementCheck::class)($sql));
            });
        }

        foreach (['pgsql', 'sqlite', 'sqlsrv'] as $driver) {
            Connection::resolverFor($driver, fn (): never => throw new RuntimeException("This application needs MySQL or MariaDB. \"{$driver}\" is not supported."));
        }
    }

    /**
     * Turning off an account or its last company takes effect on the next request, not when its tokens expire.
     */
    private function refuseTokensWithoutAccess(): void
    {
        Sanctum::authenticateAccessTokensUsing(
            fn (PersonalAccessToken $token, bool $isValid): bool => $isValid
                && $token->tokenable instanceof User
                && $token->tokenable->canSignIn()
        );
    }

    /**
     * Logins and invitations are shared, so without this a route could reach those of another company.
     */
    private function bindPeopleToTheSelectedCompany(): void
    {
        Route::bind('user', fn (string $id): User => User::query()
            ->whereKey($this->routeId($id))
            ->whereHas('memberships', $this->inSelectedCompany())
            ->firstOrFail());

        Route::bind('companyInvitation', fn (string $id): CompanyInvitation => CompanyInvitation::query()
            ->whereKey($this->routeId($id))
            ->where($this->inSelectedCompany())
            ->firstOrFail());
    }

    /**
     * @return Closure(Builder<covariant \Illuminate\Database\Eloquent\Model>): mixed
     */
    private function inSelectedCompany(): Closure
    {
        return fn (Builder $query) => $query->where('company_id', $this->app->make(CompanyContext::class)->id());
    }

    private function routeId(string $id): int
    {
        abort_unless(preg_match('/^\d{1,18}$/D', $id) === 1, 404);

        return (int) $id;
    }
}
