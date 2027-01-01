<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\AddsAdministrator;
use App\Models\Company;
use App\Services\CompanyProvisioner;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class CreateCompanyCommand extends Command
{
    use AddsAdministrator;

    protected $signature = 'company:create
        {--name= : Name of the company}
        {--legal-name= : Registered name, by default the name}
        {--pan= : PAN with 9 digits}
        {--city= : City of the registered address}
        {--province= : Province of the registered address}
        {--admin-name= : Name of the administrator, needed for a new login}
        {--admin-email= : Email of the administrator}
        {--admin-password= : Password of a new login. Leave it out to type it unseen or to have one generated}
        {--from-year= : BS year in which the first fiscal year starts, by default the current one}';

    protected $description = 'Create a company with its accounts, tax rates, current fiscal year and first administrator. Asks for what is missing.';

    public function handle(CompanyProvisioner $provisioner): int
    {
        $name = $this->optionOrAnswer('name', 'Company name');
        $profile = [
            'name' => $name,
            'legal_name' => $this->optionOrAnswer('legal-name', 'Legal name', $name),
            'pan' => $this->optionOrAnswer('pan', 'PAN (9 digits, may stay empty)'),
            'city' => $this->optionOrAnswer('city', 'City'),
            'province' => $this->optionOrAnswer('province', 'Province'),
            'from_year' => $this->option('from-year'),
        ];

        if (! $this->isUsable($profile, [
            'name' => ['required', 'string', 'max:200'],
            'legal_name' => ['nullable', 'string', 'max:200'],
            'pan' => ['nullable', 'regex:/^\d{9}$/D'],
            'city' => ['required', 'string', 'max:100'],
            'province' => ['required', 'string', 'max:100'],
            'from_year' => ['nullable', 'integer'],
        ])) {
            return self::FAILURE;
        }

        $administrator = $this->chooseAdministrator($this->optionOrAnswer('admin-email', 'Email of the administrator'));

        if ($administrator === null) {
            return self::FAILURE;
        }

        $invited = null;

        try {
            $company = $provisioner->create([
                'company_name' => $profile['name'],
                'legal_name' => $profile['legal_name'],
                'pan_number' => $profile['pan'],
                'city' => $profile['city'],
                'province' => $profile['province'],
                'from_year' => $profile['from_year'] === null ? null : (int) $profile['from_year'],
            ], function (Company $company) use ($administrator, &$invited): void {
                $invited = $this->addAdministrator($company, $administrator);
            });
        } catch (InvalidArgumentException|ValidationException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("The company \"{$company->name}\" was created with the id {$company->ulid}.");
        $this->showAdministrator($administrator, $invited);

        return self::SUCCESS;
    }

    private function optionOrAnswer(string $option, string $question, ?string $default = null): ?string
    {
        $value = trim((string) ($this->option($option) ?? $this->ask($question, $default)));

        return $value === '' ? null : $value;
    }
}
