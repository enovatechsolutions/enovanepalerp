<?php

namespace App\Http\Middleware;

use App\Services\CompanyAccess;
use App\Support\CompanyContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Selects the company of the request. It must run after the sign-in check and before route model
 * binding, because a binding reads from the books of the selected company.
 */
class ResolveCompany
{
    private const PREVIOUS_COMPANY = 'company.previous';

    public function __construct(
        private readonly CompanyContext $context,
        private readonly CompanyAccess $access,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if ($request->headers->has(CompanyAccess::HEADER)) {
            $company = $this->access->find($user, $request->header(CompanyAccess::HEADER));

            if (! $company) {
                return $this->refuse(403, 'You cannot open this company.', 'company_unavailable');
            }
        } else {
            $company = $this->access->onlyCompany($user);

            if (! $company) {
                return $this->refuse(409, 'Choose a company first.', 'company_required');
            }
        }

        $request->attributes->set(self::PREVIOUS_COMPANY, [$this->context->current()]);
        $this->context->use($company);

        return $next($request);
    }

    /**
     * Runs after the response was sent, so a streamed file is still read from the right company.
     * Laravel calls it on a new instance, which is why the previous company travels with the request.
     */
    public function terminate(Request $request): void
    {
        $previous = $request->attributes->get(self::PREVIOUS_COMPANY);

        if (is_array($previous)) {
            $this->context->use($previous[0]);
        }
    }

    private function refuse(int $status, string $message, string $code): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code], $status);
    }
}
