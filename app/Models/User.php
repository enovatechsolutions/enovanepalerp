<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\Contracts\HasAbilities;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'is_active',
        'password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'is_operator',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'is_operator' => 'boolean',
        ];
    }

    /**
     * One mailbox is one login, however its address is typed. Lower-case the input of every lookup too.
     *
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::set(fn (string $value): string => self::normalizeEmail($value));
    }

    public static function normalizeEmail(string $email): string
    {
        return Str::lower(trim($email));
    }

    /**
     * The database also finds "a@example.com" for "á@example.com". Only the exact address counts,
     * or every spelling would have its own limit for wrong passwords.
     */
    public static function findByEmail(string $email): ?self
    {
        $email = self::normalizeEmail($email);
        $user = self::query()->where('email', $email)->first();

        return $user?->email === $email ? $user : null;
    }

    /**
     * Reads this person again and makes every other change of the login, its sessions or its companies
     * wait. Call it first in a transaction: a record that refers to the person, written before it,
     * could block two requests forever.
     */
    public function lockedCopy(): self
    {
        return self::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(CompanyMembership::class);
    }

    public function companies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class, 'company_user')
            ->withPivot(['designation', 'phone', 'is_active'])
            ->withTimestamps();
    }

    /**
     * Companies this person can open now: both the membership and the company are active.
     */
    public function activeCompanies(): BelongsToMany
    {
        return $this->companies()
            ->wherePivot('is_active', true)
            ->where('companies.is_active', true)
            ->orderBy('companies.name')
            ->orderBy('companies.id');
    }

    public function canSignIn(): bool
    {
        return $this->is_active && $this->activeCompanies()->exists();
    }

    /**
     * Roles are kept in each company, so this reads those of the selected company.
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_user')->withTimestamps();
    }

    public function hasRole(string $slug): bool
    {
        return $this->roles()->where('slug', $slug)->exists();
    }

    /**
     * Read again on every call: roles kept on the model could be those of another company.
     *
     * @return array<int, string>
     */
    public function permissionSlugs(): array
    {
        return $this->roles()->with('permissions')->get()
            ->flatMap(fn (Role $role) => $role->permissions->pluck('slug'))
            ->unique()
            ->values()
            ->all();
    }

    public function hasPermission(string $slug): bool
    {
        if ($this->hasRole('admin')) {
            return true;
        }

        return in_array($slug, $this->permissionSlugs(), true);
    }

    /**
     * Signs the user out on every device, except the one using the given token.
     */
    public function revokeTokens(?HasAbilities $except = null): void
    {
        $tokens = $this->tokens();

        if ($except instanceof PersonalAccessToken) {
            $tokens->whereKeyNot($except->getKey());
        }

        $tokens->delete();
    }
}
