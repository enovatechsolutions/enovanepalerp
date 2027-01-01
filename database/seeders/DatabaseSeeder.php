<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Services\CompanyProvisioner;
use App\Support\CompanyContext;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Creates the demo company for a first look at the application. A real company begins with
 * "php artisan company:create".
 */
class DatabaseSeeder extends Seeder
{
    /**
     * A selected company, as in the tests, is filled with the same data and fixed years. Without
     * one, nothing may exist yet: the demo logins would become part of an installation in use.
     */
    public function run(CompanyContext $context, CompanyProvisioner $provisioner, CompanyDefaultsSeeder $defaults): void
    {
        $selected = $context->current();

        if ($selected !== null) {
            $selected->update(['name' => DemoCompanySeeder::PROFILE['company_name']]);
            $defaults->run(DemoCompanySeeder::PROFILE, [2082, 2083]);
            $this->call(DemoCompanySeeder::class);

            return;
        }

        if (Company::exists()) {
            throw new RuntimeException('A company exists already, so the demo company was not created. Use "php artisan company:create" to add a company.');
        }

        $provisioner->create([...DemoCompanySeeder::PROFILE, 'from_year' => 2082], fn () => $this->call(DemoCompanySeeder::class));
    }
}
