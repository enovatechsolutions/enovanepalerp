<?php

namespace Tests;

use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Role;
use App\Models\User;
use App\Services\CompanyAccess;
use App\Support\CompanyContext;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use RuntimeException;

/**
 * Every test with a database starts with the first of two companies selected. Both are empty.
 */
abstract class TestCase extends BaseTestCase
{
    protected Company $firstCompany;

    protected Company $secondCompany;

    /**
     * The test classes use RefreshDatabase themselves, so its hooks cannot be overridden here.
     *
     * @return array<class-string, class-string>
     */
    protected function setUpTraits(): array
    {
        $this->assertSafeDatabase();
        $this->withoutVite();

        $uses = parent::setUpTraits();

        if (isset($uses[RefreshDatabase::class])) {
            $this->firstCompany = Company::factory()->create(['name' => 'First Test Company']);
            $this->secondCompany = Company::factory()->create(['name' => 'Second Test Company']);
            $this->app->make(CompanyContext::class)->use($this->firstCompany);
        }

        return $uses;
    }

    /**
     * Tests empty their database. A cached configuration ignores phpunit.xml and can name the real one.
     */
    protected function assertSafeDatabase(): void
    {
        $database = DB::connection()->getDatabaseName();

        if (! $this->app->environment('testing')) {
            throw new RuntimeException('Tests run only in the testing environment.');
        }

        if ($this->app->configurationIsCached()) {
            throw new RuntimeException('The configuration is cached, so the tests would use the real database. Run "php artisan config:clear" first.');
        }

        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException("Tests need a database whose name ends in _test, not \"{$database}\".");
        }
    }

    /**
     * A real request starts without a selected company, so a route that forgets to select one must fail here too.
     *
     * @param  string  $method
     * @param  string  $uri
     * @param  array<string, mixed>  $parameters
     * @param  array<string, mixed>  $cookies
     * @param  array<string, mixed>  $files
     * @param  array<string, mixed>  $server
     * @param  string|null  $content
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null): TestResponse
    {
        $context = $this->app->make(CompanyContext::class);
        $previous = $context->current();
        $context->forget();

        try {
            return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        } finally {
            $context->use($previous);
        }
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    protected function inCompany(Company $company, Closure $callback): mixed
    {
        return $this->app->make(CompanyContext::class)->run($company, $callback);
    }

    /**
     * Sends this and all later requests of the test for the given company.
     */
    protected function forCompany(Company $company): static
    {
        return $this->withHeader(CompanyAccess::HEADER, $company->ulid);
    }

    /**
     * Makes a login a member of a company, by default the first one.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function joinCompany(User $user, ?Company $company = null, array $attributes = []): CompanyMembership
    {
        return CompanyMembership::create([
            'company_id' => ($company ?? $this->firstCompany)->id,
            'user_id' => $user->id,
            ...$attributes,
        ]);
    }

    /**
     * Creates a login that belongs only to the given company and holds the role there. The role is
     * created without permissions when the company has none of that name; "admin" needs none.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function createMember(Company $company, string $roleSlug = 'admin', array $attributes = []): User
    {
        return $this->inCompany($company, function () use ($roleSlug, $attributes): User {
            $user = User::factory()->create($attributes);
            $user->roles()->attach(Role::firstOrCreate(['slug' => $roleSlug], ['name' => $roleSlug]));

            return $user;
        });
    }
}
