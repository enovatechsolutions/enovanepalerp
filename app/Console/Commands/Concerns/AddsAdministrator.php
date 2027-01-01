<?php

namespace App\Console\Commands\Concerns;

use App\Models\Company;
use App\Models\CompanyInvitation;
use App\Models\Role;
use App\Models\User;
use App\Services\MembershipService;
use App\Support\CompanyContext;
use Illuminate\Support\Facades\Validator;
use SensitiveParameter;

/**
 * Gives a company an administrator. A new person gets a login. A person who has one is only invited,
 * because even the server operator cannot put somebody into a company without their consent.
 */
trait AddsAdministrator
{
    use AsksForPassword;

    /**
     * Checks the data of the administrator and asks for what is missing. Null means that the reason
     * is already on the screen.
     *
     * @return array{email: string, person: ?User, name: ?string, login: array{password: string, is_generated: bool}|null}|null
     */
    private function chooseAdministrator(?string $email): ?array
    {
        $person = $email === null ? null : User::findByEmail($email);
        $name = $this->option('admin-name');

        if ($email !== null && $person === null) {
            $name ??= $this->ask('Name of the administrator');
        }

        if (! $this->isUsable(
            ['admin_email' => $email, 'admin_name' => $name],
            ['admin_email' => ['required', 'email', 'max:150'], 'admin_name' => [$person === null ? 'required' : 'nullable', 'string', 'max:150']],
        )) {
            return null;
        }

        $login = $person === null ? $this->choosePassword(User::normalizeEmail($email), $this->option('admin-password')) : null;

        if ($person === null && $login === null) {
            return null;
        }

        return ['email' => User::normalizeEmail($email), 'person' => $person, 'name' => $name, 'login' => $login];
    }

    /**
     * Writes only to the database, so it can be part of the transaction that creates the company.
     *
     * @param  array{email: string, person: ?User, name: ?string, login: array{password: string, is_generated: bool}|null}  $administrator
     * @return array{invitation: CompanyInvitation, token: string, url: string}|null null when the person got a login
     */
    private function addAdministrator(Company $company, #[SensitiveParameter] array $administrator): ?array
    {
        $memberships = app(MembershipService::class);
        $roleIds = [app(CompanyContext::class)->run($company, fn (): int => Role::where('slug', 'admin')->valueOrFail('id'))];

        if ($administrator['person'] !== null) {
            return $memberships->invite($company, $administrator['person'], $roleIds, null, null, null);
        }

        $memberships->createLogin($company, [
            'name' => $administrator['name'],
            'email' => $administrator['email'],
            'password' => $administrator['login']['password'],
        ], $roleIds);

        return null;
    }

    /**
     * @param  array{email: string, person: ?User, name: ?string, login: array{password: string, is_generated: bool}|null}  $administrator
     * @param  array{invitation: CompanyInvitation, token: string, url: string}|null  $invited
     */
    private function showAdministrator(#[SensitiveParameter] array $administrator, ?array $invited): void
    {
        if ($invited === null) {
            $this->info("{$administrator['email']} can sign in as administrator.");
            $this->showGeneratedPassword($administrator['login']);

            return;
        }

        $isSent = app(MembershipService::class)->emailInvitation($invited['invitation'], $invited['url']);

        $this->info("{$administrator['email']} has a login already and becomes administrator by accepting this invitation until {$invited['invitation']->expires_at->toDateString()}:");
        $this->line($invited['url']);
        $this->line($isSent ? 'The link was also sent by email.' : 'The link was not sent by email. Pass it on yourself.');
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, array<int, string>>  $rules
     */
    private function isUsable(array $values, array $rules): bool
    {
        $errors = Validator::make($values, $rules, ['pan.regex' => 'The PAN must have 9 digits.'])->errors();

        foreach ($errors->all() as $message) {
            $this->error($message);
        }

        return $errors->isEmpty();
    }
}
