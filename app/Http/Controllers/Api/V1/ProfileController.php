<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\CompanyAccess;
use App\Services\SessionPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly CompanyAccess $access,
        private readonly SessionPayload $sessionPayload,
    ) {}

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
        ]);

        $user = $request->user();
        $old = $user->only(['name']);
        $user->update($validated);

        $this->auditLogger->logForPerson('user.updated', $user, $user->only(['name']), $user->id, $old);

        return response()->json($this->sessionPayload->for($user, $this->access->resolveLeniently($user, $request)));
    }
}
