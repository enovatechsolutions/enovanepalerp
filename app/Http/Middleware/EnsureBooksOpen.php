<?php

namespace App\Http\Middleware;

use App\Models\CompanyPlan;
use App\Services\CloudPlan;
use App\Support\CompanyContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On a cloud server, keeps the books closed until the company is approved, and unchanged after its
 * plan has ended. It must run after the company was selected.
 */
class EnsureBooksOpen
{
    public function __construct(
        private readonly CompanyContext $context,
        private readonly CloudPlan $cloudPlan,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $plan = $this->cloudPlan->of($this->context->currentOrFail());
        $state = $plan?->state();

        $problem = match (true) {
            $state === CompanyPlan::STATUS_WAITING => 'This company waits for approval.',
            $state === CompanyPlan::STATUS_REFUSED => 'This company was not approved.',
            $state === CompanyPlan::STATE_ENDED && ! $request->isMethodSafe() => "The plan of this company ended on {$plan->ends_on->toDateString()}. You can read and export everything, but not change it. An administrator can pay under Billing.",
            default => null,
        };

        if ($problem !== null) {
            return response()->json(['message' => $problem, 'code' => "plan_{$state}"], 403);
        }

        return $next($request);
    }
}
