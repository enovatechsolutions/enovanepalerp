<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\CloudPlan;
use App\Services\CompanyProvisioner;
use App\Services\PasswordCheck;
use App\Services\SessionPayload;
use App\Services\SignupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Works without a session: first the request for a link, then the page that the link opens.
 */
class PublicSignupController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly CloudPlan $cloudPlan,
        private readonly SessionPayload $sessionPayload,
        private readonly SignupService $signup,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $this->refuseUnlessOpen();
        $validated = $request->validate(['email' => ['required', 'string', 'email', 'max:150']]);

        $this->signup->sendLink($validated['email']);

        return response()->json(['message' => 'An email is on its way.'], 202);
    }

    public function show(Request $request): JsonResponse
    {
        $email = $this->provenEmail($request);

        return response()->json(['data' => [
            'email' => $email,
            'has_login' => $this->signup->hasLogin($email),
        ]]);
    }

    public function confirm(Request $request): JsonResponse
    {
        $email = $this->provenEmail($request);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'password' => ['required', ...PasswordCheck::NEW_PASSWORD_RULES, 'confirmed'],
            ...CompanyProvisioner::PROFILE_RULES,
            ...$this->cloudPlan->termsRules(),
        ]);

        ['person' => $person, 'company' => $company, 'token' => $token] = $this->signup->complete($email, $validated);

        $this->auditLogger->logSignIn($person, $company, $token->accessToken);

        return response()->json([
            'token' => $token->plainTextToken,
            ...$this->sessionPayload->for($person, $company),
        ], 201);
    }

    /**
     * Read from the query only. The signature does not cover the body, which could name another email.
     */
    private function provenEmail(Request $request): string
    {
        $this->refuseUnlessOpen();
        abort_unless($request->hasValidRelativeSignature(), 403, 'This link is not complete or has expired. Ask for a new one.');

        return $request->query('email');
    }

    private function refuseUnlessOpen(): void
    {
        abort_unless(config('companies.allow_signup'), 403, 'Nobody can sign up on this server. Ask the server operator for a login.');
    }
}
