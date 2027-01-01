<?php

namespace App\Http\Middleware;

use App\Services\CloudPlan;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets in only the operator of a cloud server. "php artisan cloud:operator" gives that right.
 */
class EnsureOperator
{
    public function __construct(private readonly CloudPlan $cloudPlan) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->cloudPlan->isOperator($request->user()), 403, 'Only the operator of this server can open this page.');

        return $next($request);
    }
}
