<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\CompanyAccess;
use App\Services\PasswordCheck;
use App\Services\SessionPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\NewAccessToken;

class AuthController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly CompanyAccess $access,
        private readonly PasswordCheck $passwordCheck,
        private readonly SessionPayload $sessionPayload,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $user = $this->passwordCheck->verify($credentials['email'], $credentials['password']);

        $token = DB::transaction(function () use ($user, $credentials): ?NewAccessToken {
            $user = $this->passwordCheck->lock($user);

            return $user->canSignIn() ? $user->createToken($credentials['device_name'] ?? 'web-spa') : null;
        }, attempts: 3);

        if (! $token) {
            $this->passwordCheck->refuseInactive($user);
        }

        $company = $this->access->resolveLeniently($user, $request);
        $this->auditLogger->logSignIn($user, $company, $token->accessToken);

        return response()->json([
            'token' => $token->plainTextToken,
            ...$this->sessionPayload->for($user, $company),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        $company = $this->access->resolveLeniently($user, $request);

        $user->currentAccessToken()?->delete();
        $this->auditLogger->logSignOut($user, $company);

        return response()->json(['message' => 'Logged out successfully.']);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $company = $this->access->resolveLeniently($user, $request);

        $this->auditLogger->logSignIn($user, $company, $user->currentAccessToken());

        return response()->json($this->sessionPayload->for($user, $company));
    }

    public function changePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', ...PasswordCheck::NEW_PASSWORD_RULES, 'confirmed'],
        ]);

        $user = $request->user();
        if (! Hash::check($validated['current_password'], $user->password)) {
            return response()->json(['message' => 'Current password is incorrect.'], 422);
        }

        $passwordHash = Hash::make($validated['password']);

        DB::transaction(function () use ($user, $passwordHash): void {
            $person = $this->passwordCheck->lock($user, 'Current password is incorrect.');
            $person->update(['password' => $passwordHash]);
            $person->revokeTokens(except: $user->currentAccessToken());
        }, attempts: 3);

        $this->auditLogger->logForPerson('auth.password_changed', $user, ['email' => $user->email], $user->id);

        return response()->json(['message' => 'Password updated successfully.']);
    }
}
