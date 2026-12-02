<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        if (! $user || ! $user->is_active) {
            return response()->json(['message' => 'Unauthenticated or inactive account.'], 401);
        }

        $allowed = collect(explode('|', $permission))
            ->contains(fn (string $perm) => $user->hasPermission(trim($perm)));

        if (! $allowed) {
            return response()->json([
                'message' => "Forbidden: missing required permission [{$permission}].",
            ], 403);
        }

        return $next($request);
    }
}
