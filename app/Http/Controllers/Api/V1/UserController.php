<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Role;
use App\Models\User;
use App\Services\MembershipService;
use App\Services\PasswordCheck;
use App\Support\CompanyContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    public function __construct(
        private readonly CompanyContext $context,
        private readonly MembershipService $memberships,
    ) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->people($this->context->currentOrFail())]);
    }

    public function roles(): JsonResponse
    {
        $roles = Role::with('permissions:id,slug,name,module')->orderBy('id')->get();

        return response()->json(['data' => $roles]);
    }

    /**
     * Adds a person without a login at once. Somebody who already has one gets an invitation instead,
     * because only they may decide that their login opens another company.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'designation' => ['nullable', 'string', 'max:100'],
            'password' => ['nullable', 'string'],
            'role_ids' => ['required', 'array', 'min:1'],
            'role_ids.*' => ['integer', 'exists:roles,id'],
        ]);

        $company = $this->context->currentOrFail();
        $person = User::findByEmail($validated['email']) ?? $this->createLogin($request, $company, $validated);

        if ($person->wasRecentlyCreated) {
            return response()->json(['data' => $this->people($company, $person)[0], 'invitation' => null], 201);
        }

        ['invitation' => $invitation, 'url' => $url] = $this->memberships->invite(
            $company,
            $person,
            $validated['role_ids'],
            $validated['designation'] ?? null,
            $validated['phone'] ?? null,
            $request->user(),
        );

        return response()->json([
            'data' => null,
            'invitation' => [
                'id' => $invitation->id,
                'email' => $invitation->email,
                'url' => $url,
                'expires_at' => $invitation->expires_at,
                'email_sent' => $this->memberships->emailInvitation($invitation, $url),
            ],
        ], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'email' => ['sometimes', 'required', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'designation' => ['nullable', 'string', 'max:100'],
            'password' => ['nullable', ...PasswordCheck::NEW_PASSWORD_RULES],
            'is_active' => ['sometimes', 'boolean'],
            'role_ids' => ['sometimes', 'array', 'min:1'],
            'role_ids.*' => ['integer', 'exists:roles,id'],
        ]);

        $company = $this->context->currentOrFail();
        $this->memberships->update($company, $user, $validated, $request->user()->currentAccessToken());

        return response()->json(['data' => $this->people($company, $user)[0]]);
    }

    /**
     * Gives the existing login when somebody else created it a moment ago.
     *
     * @param  array{name: string, email: string, phone?: ?string, designation?: ?string, role_ids: array<int, int>}  $validated
     */
    private function createLogin(Request $request, Company $company, array $validated): User
    {
        $password = $request->validate(['password' => ['required', ...PasswordCheck::NEW_PASSWORD_RULES]]);

        try {
            return $this->memberships->createLogin($company, [...$validated, ...$password], $validated['role_ids']);
        } catch (UniqueConstraintViolationException) {
            return User::findByEmail($validated['email'])
                ?? throw ValidationException::withMessages(['email' => 'This email cannot be used.']);
        }
    }

    /**
     * Phone, designation and access belong to the company. The email of somebody who left and works
     * elsewhere is no longer the business of this company.
     *
     * @return array<int, array<string, mixed>>
     */
    private function people(Company $company, ?User $only = null): array
    {
        return $company->memberships()
            ->when($only, fn (Builder $query) => $query->where('user_id', $only->id))
            ->with(['user' => fn ($query) => $query
                ->with('roles:id,name,slug')
                ->withExists(['memberships as is_elsewhere' => fn (Builder $query) => $query->where('company_id', '!=', $company->id)])])
            ->get()
            ->sortBy('user.name')
            ->map(fn (CompanyMembership $membership): array => [
                'id' => $membership->user->id,
                'name' => $membership->user->name,
                'email' => $membership->is_active || ! $membership->user->is_elsewhere ? $membership->user->email : null,
                'phone' => $membership->phone,
                'designation' => $membership->designation,
                'is_active' => $membership->is_active,
                'can_manage_login' => ! $membership->user->is_elsewhere,
                'roles' => $membership->user->roles->map(fn (Role $role): array => $role->only(['id', 'name', 'slug'])),
                'created_at' => $membership->created_at,
            ])
            ->values()
            ->all();
    }
}
