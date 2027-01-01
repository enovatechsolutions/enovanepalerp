<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            SystemSeeder::class,
            ChartOfAccountsSeeder::class,
            PayrollSeeder::class,
            ReimbursementSeeder::class,
            TaxAndAssetComplianceSeeder::class,
            BillShareSeeder::class,
        ]);
    }
}
