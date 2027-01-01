<?php

namespace App\Console\Commands;

use App\Models\Company;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class ListCompaniesCommand extends Command
{
    protected $signature = 'company:list';

    protected $description = 'Show all companies of this installation with their ids.';

    public function handle(): int
    {
        $companies = Company::query()
            ->withCount(['memberships' => fn (Builder $query) => $query->where('is_active', true)])
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        if ($companies->isEmpty()) {
            $this->info('There is no company yet. Create one with "php artisan company:create".');

            return self::SUCCESS;
        }

        $this->table(['Id', 'Name', 'Status', 'Active people', 'Created'], $companies->map(fn (Company $company): array => [
            $company->ulid,
            $company->name,
            $company->is_active ? 'active' : 'deactivated',
            $company->memberships_count,
            $company->created_at->toDateString(),
        ]));

        return self::SUCCESS;
    }
}
