<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\AddsAdministrator;
use App\Console\Commands\Concerns\FindsCompany;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class InviteCompanyAdminCommand extends Command
{
    use AddsAdministrator, FindsCompany;

    protected $signature = 'company:invite-admin
        {company : Id or exact name of the company}
        {email : Email of the new administrator}
        {--admin-name= : Name of the administrator, needed for a new login}
        {--admin-password= : Password of a new login. Leave it out to type it unseen or to have one generated}';

    protected $description = 'Give a company a further administrator. Somebody who has a login gets an invitation link, anybody else a new login.';

    public function handle(): int
    {
        $company = $this->findCompany();

        if ($company === null) {
            return self::FAILURE;
        }

        if (! $company->is_active) {
            $this->error('This company is deactivated. Run "php artisan company:activate" first.');

            return self::FAILURE;
        }

        $administrator = $this->chooseAdministrator(trim((string) $this->argument('email')));

        if ($administrator === null) {
            return self::FAILURE;
        }

        try {
            $invited = $this->addAdministrator($company, $administrator);
        } catch (ValidationException $exception) {
            $this->error($exception->getMessage());

            if ($administrator['person']?->memberships()->where('company_id', $company->id)->exists()) {
                $this->line('An administrator of the company can change the role of a member under Users. If none can sign in, run "php artisan user:reset-password" for one of them.');
            }

            return self::FAILURE;
        }

        $this->showAdministrator($administrator, $invited);

        return self::SUCCESS;
    }
}
