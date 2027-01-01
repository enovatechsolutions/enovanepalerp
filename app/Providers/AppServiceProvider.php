<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->refuseTokensOfInactiveUsers();
    }

    /**
     * Checked where the token is read, so every signed-in route is covered, including
     * those without a permission middleware.
     */
    private function refuseTokensOfInactiveUsers(): void
    {
        Sanctum::authenticateAccessTokensUsing(
            fn (PersonalAccessToken $token, bool $isValid): bool => $isValid && (bool) $token->tokenable?->is_active
        );
    }
}
