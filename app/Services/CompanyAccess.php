<?php

namespace App\Services;

use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Decides which company a request of a signed-in person is for. The header is the only source: a
 * query parameter would let a link move somebody into another company.
 */
class CompanyAccess
{
    public const HEADER = 'X-Company';

    /**
     * Null when the id is malformed or unknown and when the person may not open the company, so
     * callers cannot tell these cases apart.
     */
    public function find(User $user, ?string $publicId): ?Company
    {
        if ($publicId === null || preg_match('/^[0-9a-hjkmnp-tv-z]{26}$/D', $publicId) !== 1) {
            return null;
        }

        return $user->activeCompanies()->where('companies.ulid', $publicId)->first();
    }

    /**
     * The company of a person who has access to exactly one.
     */
    public function onlyCompany(User $user): ?Company
    {
        $companies = $user->activeCompanies()->limit(2)->get();

        return $companies->count() === 1 ? $companies->first() : null;
    }

    /**
     * For requests that also work without a company: an unusable header counts as no header.
     */
    public function resolveLeniently(User $user, Request $request): ?Company
    {
        return $this->find($user, $request->header(self::HEADER)) ?? $this->onlyCompany($user);
    }

    /**
     * Former companies count too, so leaving one does not free a place.
     */
    public function canCreateCompany(User $user): bool
    {
        return config('companies.allow_creation') && $user->memberships()->count() < config('companies.max_per_user');
    }
}
