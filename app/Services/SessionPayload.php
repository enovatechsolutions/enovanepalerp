<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanySetting;
use App\Models\Role;
use App\Models\User;
use App\Support\CompanyContext;
use Illuminate\Database\Eloquent\Collection;

/**
 * What the app needs to know about the signed-in person and the open company. Signing in, opening
 * the app, accepting an invitation and creating a company all answer with it.
 */
class SessionPayload
{
    public function __construct(
        private readonly CompanyContext $context,
        private readonly CompanyAccess $access,
        private readonly CloudPlan $cloudPlan,
    ) {}

    /**
     * @return array{user: array<string, mixed>, company: array<string, mixed>|null, companies: array<int, array{id: string, name: string, designation: ?string}>, can_create_company: bool, is_operator: bool}
     */
    public function for(User $user, ?Company $company): array
    {
        $membership = $company ? $user->memberships()->where('company_id', $company->id)->first() : null;

        /** @var Collection<int, Role> $roles */
        $roles = $company
            ? $this->context->run($company, fn () => $user->roles()->with('permissions:id,slug')->get())
            : new Collection;

        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $membership?->phone,
                'designation' => $membership?->designation,
                'is_active' => $user->is_active,
                'roles' => $roles->map(fn (Role $role): array => $role->only(['id', 'name', 'slug']))->all(),
                'permissions' => $roles->flatMap(fn (Role $role) => $role->permissions->pluck('slug'))->unique()->values()->all(),
            ],
            'company' => $company ? $this->context->run($company, fn (): array => $this->company($company)) : null,
            'companies' => $user->activeCompanies()->get()->map(fn (Company $company): array => [
                'id' => $company->ulid,
                'name' => $company->name,
                'designation' => $company->pivot->designation,
            ])->all(),
            'can_create_company' => $this->access->canCreateCompany($user),
            'is_operator' => $this->cloudPlan->isOperator($user),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function company(Company $company): array
    {
        $settings = CompanySetting::with('activeFiscalYear')->first();
        $year = $settings?->activeFiscalYear;

        return [
            'id' => $company->ulid,
            'company_name' => $settings->company_name ?? $company->name,
            'legal_name' => $settings?->legal_name,
            'pan_number' => $settings?->pan_number,
            'vat_number' => $settings?->vat_number,
            'active_fiscal_year' => $year ? [
                'id' => $year->id,
                'code' => $year->code,
                'start_date' => $year->start_date->toDateString(),
                'end_date' => $year->end_date->toDateString(),
            ] : null,
            'plan' => $this->cloudPlan->summary($company),
        ];
    }
}
