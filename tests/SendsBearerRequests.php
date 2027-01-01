<?php

namespace Tests;

use App\Models\Company;
use App\Models\User;
use App\Services\CompanyAccess;
use Illuminate\Testing\TestResponse;

/**
 * Requests with real tokens, for tests about sessions and about who may do what.
 */
trait SendsBearerRequests
{
    /**
     * Guards are forgotten first because the test application would otherwise keep the person of
     * the previous request.
     *
     * @param  array<string, mixed>  $data
     */
    protected function requestAs(string $token, string $method, string $uri, array $data = [], ?Company $company = null): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->json($method, "/api/v1{$uri}", $data, [
            'Authorization' => "Bearer {$token}",
            ...($company ? [CompanyAccess::HEADER => $company->ulid] : []),
        ]);
    }

    protected function signIn(User|string $person, string $password): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/v1/auth/login', [
            'email' => $person instanceof User ? $person->email : $person,
            'password' => $password,
        ]);
    }

    protected function tokenOf(User $person): string
    {
        return $person->createToken('test')->plainTextToken;
    }
}
