<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    private const MAX_LOGIN_ATTEMPTS_PER_ACCOUNT = 10;

    private const LOGIN_ATTEMPT_WINDOW_SECONDS = 900;

    public function __construct(private readonly AuditLogger $auditLogger) {}

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $user = User::with('roles.permissions')
            ->where('email', $credentials['email'])
            ->first();

        $attemptsKey = $this->loginAttemptsKey($credentials['email']);
        $attempts = RateLimiter::hit($attemptsKey, self::LOGIN_ATTEMPT_WINDOW_SECONDS);

        if ($attempts > self::MAX_LOGIN_ATTEMPTS_PER_ACCOUNT) {
            return $this->loginBlockedResponse($attemptsKey, $attempts, $credentials['email'], $user);
        }

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            $this->auditLogger->log('auth.login_failed', $user, null, ['email' => $credentials['email']]);

            return response()->json(['message' => 'Invalid email or password.'], 422);
        }

        if (! $user->is_active) {
            $this->auditLogger->log('auth.login_failed', $user, null, ['email' => $user->email, 'reason' => 'inactive account']);

            return response()->json(['message' => 'Your account is deactivated. Contact an administrator.'], 403);
        }

        RateLimiter::clear($attemptsKey);

        $token = $user->createToken($credentials['device_name'] ?? 'web-spa')->plainTextToken;

        $this->auditLogger->log('auth.login', $user, null, ['email' => $user->email], $user->id);

        return response()->json([
            'token' => $token,
            'user' => $this->formatUser($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->currentAccessToken()?->delete();

        $this->auditLogger->log('auth.logout', $user, null, null, $user->id);

        return response()->json(['message' => 'Logged out successfully.']);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load('roles.permissions');

        return response()->json([
            'user' => $this->formatUser($user),
        ]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user = $request->user();
        if (! Hash::check($validated['current_password'], $user->password)) {
            return response()->json(['message' => 'Current password is incorrect.'], 422);
        }

        DB::transaction(function () use ($user, $validated): void {
            $user->update(['password' => Hash::make($validated['password'])]);
            $user->revokeTokens(except: $user->currentAccessToken());
            $this->auditLogger->log('auth.password_changed', $user, null, ['email' => $user->email], $user->id);
        });

        return response()->json(['message' => 'Password updated successfully.']);
    }

    /**
     * Counts attempts per email rather than per address, because guesses can come from many addresses.
     * Unknown emails are counted too, so the limit does not reveal which accounts exist.
     */
    private function loginAttemptsKey(string $email): string
    {
        return 'login-account:'.hash('sha256', Str::lower($email));
    }

    /**
     * Only the first blocked attempt is audited, so continued guessing cannot flood the audit log.
     */
    private function loginBlockedResponse(string $attemptsKey, int $attempts, string $email, ?User $user): JsonResponse
    {
        if ($attempts === self::MAX_LOGIN_ATTEMPTS_PER_ACCOUNT + 1) {
            $this->auditLogger->log('auth.login_blocked', $user, null, ['email' => $email]);
        }

        $seconds = max(1, RateLimiter::availableIn($attemptsKey));
        $minutes = (int) ceil($seconds / 60);

        return response()->json(
            ['message' => "Too many failed sign-in attempts. Try again in {$minutes} ".Str::plural('minute', $minutes).'.'],
            429,
            ['Retry-After' => $seconds],
        );
    }

    private function formatUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'designation' => $user->designation,
            'is_active' => $user->is_active,
            'roles' => $user->roles->map(fn ($r) => [
                'id' => $r->id,
                'name' => $r->name,
                'slug' => $r->slug,
            ])->values(),
            'permissions' => $user->permissionSlugs(),
        ];
    }
}
