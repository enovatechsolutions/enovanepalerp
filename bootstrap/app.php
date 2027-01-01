<?php

use App\Http\Middleware\EnsureBooksOpen;
use App\Http\Middleware\EnsureOperator;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\ResolveCompany;
use App\Models\BillShareLink;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'books' => EnsureBooksOpen::class,
            'company' => ResolveCompany::class,
            'operator' => EnsureOperator::class,
            'permission' => EnsurePermission::class,
        ]);

        // Every place that checks a password sees it exactly as typed, so these must be saved that way.
        $middleware->trimStrings(except: ['new_password', 'new_password_confirmation']);

        // The list holds this contract, not the class. An unknown name would silently put the
        // company last, after the models of the route were already read.
        $middleware->appendToPriorityList(
            after: AuthenticatesRequests::class,
            append: ResolveCompany::class,
        );
    })
    ->booted(function (Application $app): void {
        // Set up when a request first needs it: the limiter opens the database, and Composer starts
        // the application before a database is configured.
        $app->afterResolving(RateLimiter::class, function (RateLimiter $limiter): void {
            // One busy link must not block the others opened from the same office. Links that do not
            // exist share one limit, so that guessing them stays slow.
            foreach (['show' => 30, 'request-otp' => 5, 'unlock' => 8, 'stream' => 30] as $action => $perMinute) {
                $limiter->for("bill-share-{$action}", function (Request $request) use ($perMinute): Limit {
                    $token = (string) $request->route('token');
                    $link = BillShareLink::activeCompany($token) ? BillShareLink::hashToken($token) : 'unknown';

                    return Limit::perMinute($perMinute)->by("{$link}|{$request->ip()}");
                });
            }
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
