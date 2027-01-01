<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    public function index(): JsonResponse
    {
        $users = User::with('roles:id,name,slug')
            ->orderBy('name')
            ->get()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'phone' => $u->phone,
                'designation' => $u->designation,
                'is_active' => $u->is_active,
                'roles' => $u->roles->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'slug' => $r->slug]),
                'created_at' => $u->created_at,
            ]);

        return response()->json(['data' => $users]);
    }

    public function roles(): JsonResponse
    {
        $roles = Role::with('permissions:id,slug,name,module')->orderBy('id')->get();

        return response()->json(['data' => $roles]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:150', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:30'],
            'designation' => ['nullable', 'string', 'max:100'],
            'password' => ['required', 'string', 'min:8'],
            'is_active' => ['boolean'],
            'role_ids' => ['required', 'array', 'min:1'],
            'role_ids.*' => ['integer', 'exists:roles,id'],
        ]);

        $user = DB::transaction(function () use ($validated) {
            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
                'designation' => $validated['designation'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
                'password' => Hash::make($validated['password']),
            ]);

            $user->roles()->sync($validated['role_ids']);

            $this->auditLogger->log('user.created', $user, null, [
                'email' => $user->email,
                'role_ids' => $validated['role_ids'],
            ]);

            return $user->load('roles:id,name,slug');
        });

        return response()->json(['data' => $user], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'email' => ['sometimes', 'required', 'email', 'max:150', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'max:30'],
            'designation' => ['nullable', 'string', 'max:100'],
            'password' => ['nullable', 'string', 'min:8'],
            'is_active' => ['sometimes', 'boolean'],
            'role_ids' => ['sometimes', 'array', 'min:1'],
            'role_ids.*' => ['integer', 'exists:roles,id'],
        ]);

        $old = $user->only(['name', 'email', 'phone', 'designation', 'is_active']);

        $currentToken = $request->user()->currentAccessToken();

        DB::transaction(function () use ($user, $validated, $old, $currentToken) {
            $updates = collect($validated)->except(['password', 'role_ids'])->all();
            if (! empty($validated['password'])) {
                $updates['password'] = Hash::make($validated['password']);
            }
            $user->update($updates);

            if (array_key_exists('role_ids', $validated)) {
                $user->roles()->sync($validated['role_ids']);
            }

            if (! $user->is_active) {
                $user->revokeTokens();
            } elseif (isset($updates['password'])) {
                $user->revokeTokens(except: $currentToken);
            }

            $this->auditLogger->log('user.updated', $user, $old, $user->only(['name', 'email', 'phone', 'designation', 'is_active']));
        });

        return response()->json(['data' => $user->fresh('roles:id,name,slug')]);
    }
}
