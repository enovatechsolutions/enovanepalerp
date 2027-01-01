<?php

namespace Database\Factories;

use App\Models\CompanyMembership;
use App\Models\User;
use App\Support\CompanyContext;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'is_active' => true,
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * A login without a company cannot sign in, so a new one joins the selected company, if any.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (User $user): void {
            $company = app(CompanyContext::class)->current();

            if ($company !== null) {
                CompanyMembership::create(['company_id' => $company->id, 'user_id' => $user->id]);
            }
        });
    }

    /**
     * Indicate that the person belongs to no company.
     */
    public function withoutCompany(): static
    {
        return $this->afterCreating(fn (User $user) => $user->memberships()->delete());
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
