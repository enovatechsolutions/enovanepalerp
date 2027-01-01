<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CompanyInvitation;
use App\Models\Role;
use App\Services\MembershipService;
use App\Support\CompanyContext;
use Illuminate\Http\JsonResponse;

class InvitationController extends Controller
{
    public function __construct(
        private readonly CompanyContext $context,
        private readonly MembershipService $memberships,
    ) {}

    public function index(): JsonResponse
    {
        $roleNames = Role::pluck('name', 'id');

        $invitations = $this->context->currentOrFail()->invitations()
            ->open()
            ->with('inviter:id,name')
            ->orderBy('expires_at')
            ->get()
            ->map(fn (CompanyInvitation $invitation): array => [
                'id' => $invitation->id,
                'email' => $invitation->email,
                'roles' => $roleNames->only($invitation->role_ids)->values(),
                'designation' => $invitation->designation,
                'expires_at' => $invitation->expires_at,
                'invited_by' => $invitation->inviter?->only(['id', 'name']),
            ]);

        return response()->json(['data' => $invitations]);
    }

    public function destroy(CompanyInvitation $companyInvitation): JsonResponse
    {
        $this->memberships->cancelInvitation($companyInvitation);

        return response()->json(['message' => 'Invitation cancelled.']);
    }
}
