<?php

namespace App\Console\Commands\Concerns;

use App\Models\Company;

trait FindsCompany
{
    /**
     * Finds the company of the "company" argument, which is its id or its exact name. Shows why and
     * gives null when there is not exactly one. An id comes first, because administrators choose
     * the names of their companies.
     */
    private function findCompany(): ?Company
    {
        $given = (string) $this->argument('company');
        $company = Company::where('ulid', strtolower($given))->first();

        if ($company !== null) {
            return $company;
        }

        // The database also finds other spellings of a name.
        $companies = Company::where('name', $given)->get()->whereStrict('name', $given);

        if ($companies->count() === 1) {
            return $companies->first();
        }

        $this->error($companies->isEmpty()
            ? 'No company has this id or exact name. See "php artisan company:list".'
            : 'Several companies have this name. Use the id from "php artisan company:list".');

        return null;
    }
}
