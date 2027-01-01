<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CompanyInvitation;
use App\Services\AuditLogger;
use App\Services\MembershipService;
use App\Services\PasswordCheck;
use App\Services\SessionPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Works without a session. The company comes from the link, never from the request header.
 */
class PublicInvitationController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly MembershipService $memberships,
        private readonly SessionPayload $sessionPayload,
    ) {}

    public function show(string $token): JsonResponse
    {
        $invitation = $this->find($token);

        return response()->json(['data' => [
            'company_name' => $invitation->company->name,
            'email' => $invitation->email,
            'designation' => $invitation->designation,
            'status' => $this->memberships->invitationStatus($invitation),
            'expires_at' => $invitation->expires_at,
        ]]);
    }

    public function accept(Request $request, string $token): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string'],
            'new_password' => ['required', ...PasswordCheck::NEW_PASSWORD_RULES, 'confirmed'],
        ]);

        ['person' => $person, 'company' => $company, 'token' => $session] = $this->memberships->acceptInvitation(
            $this->find($token),
            $validated['password'],
            $validated['new_password'],
        );

        $this->auditLogger->logSignIn($person, $company, $session->accessToken);

        return response()->json([
            'token' => $session->plainTextToken,
            ...$this->sessionPayload->for($person, $company),
        ]);
    }

    private function find(string $token): CompanyInvitation
    {
        return CompanyInvitation::where('token_hash', CompanyInvitation::hashToken($token))->first()
            ?? abort(404, 'This invitation link is not valid.');
    }
}
