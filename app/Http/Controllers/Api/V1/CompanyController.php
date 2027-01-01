<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Role;
use App\Services\AuditLogger;
use App\Services\CompanyAccess;
use App\Services\CompanyProvisioner;
use App\Services\MembershipService;
use App\Services\PasswordCheck;
use App\Services\SessionPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class CompanyController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly CompanyAccess $access,
        private readonly CompanyProvisioner $provisioner,
        private readonly MembershipService $memberships,
        private readonly PasswordCheck $passwordCheck,
        private readonly SessionPayload $sessionPayload,
    ) {}

    /**
     * The creator becomes the administrator, and needs a new password for the same reason as somebody
     * who accepts an invitation: the administrator of another company may know the current one.
     */
    public function store(Request $request): JsonResponse
    {
        abort_unless(config('companies.allow_creation'), 403, 'Only the server operator can create a company.');

        $validated = $request->validate([
            'company_name' => ['required', 'string', 'max:200'],
            'legal_name' => ['nullable', 'string', 'max:200'],
            'pan_number' => ['nullable', 'regex:/^\d{9}$/'],
            'city' => ['required', 'string', 'max:100'],
            'province' => ['required', 'string', 'max:100'],
            'current_password' => ['required', 'string'],
            'new_password' => ['required', ...PasswordCheck::NEW_PASSWORD_RULES, 'confirmed'],
        ]);

        $user = $request->user();
        if (! Hash::check($validated['current_password'], $user->password)) {
            return response()->json(['message' => 'Current password is incorrect.'], 422);
        }

        $passwordHash = $this->passwordCheck->hashOfDifferent($validated['new_password'], $user);

        [$person, $company, $token] = DB::transaction(function () use ($user, $validated, $passwordHash): array {
            $person = $this->passwordCheck->lock($user, 'Current password is incorrect.');
            abort_unless($this->access->canCreateCompany($person), 422, 'You cannot create more companies. Ask the server operator.');
            $token = null;

            $company = $this->provisioner->create(
                Arr::only($validated, ['company_name', 'legal_name', 'pan_number', 'city', 'province']),
                function (Company $company) use ($person, $passwordHash, &$token): void {
                    $token = $this->memberships->joinWithNewPassword($person, $company, Role::where('slug', 'admin')->pluck('id')->all(), $passwordHash);
                },
            );

            return [$person, $company, $token];
        }, attempts: 3);

        $this->auditLogger->logForPerson('auth.password_changed', $person, ['email' => $person->email], $person->id);
        $this->auditLogger->logSignIn($person, $company, $token->accessToken);

        return response()->json([
            'token' => $token->plainTextToken,
            ...$this->sessionPayload->for($person, $company),
        ], 201);
    }
}
