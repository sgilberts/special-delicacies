<?php

use App\Exceptions\AmbiguousDepositPolicyException;
use App\Http\Middleware\EnsureUserHasPermission;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\ForceJsonResponse;
use App\Http\Middleware\ResolveRememberedApiToken;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [ForceJsonResponse::class]);
        $middleware->appendToGroup('api', [ResolveRememberedApiToken::class]);
        $middleware->alias([
            'permission' => EnsureUserHasPermission::class,
            'role' => EnsureUserHasRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // API clients must always receive a JSON error envelope, whatever the
        // Accept header says. Without this an unauthenticated API request is
        // redirected to a non-existent web login route and surfaces as a 500
        // instead of the 401 it is.
        $exceptions->shouldRenderJsonWhen(function (Request $request, \Throwable $exception): bool {
            return $request->is('api/*') || $request->expectsJson();
        });

        // D-5L: an ambiguous deposit policy set is a controlled conflict — not
        // a 500, and never a silently chosen or combined policy. Candidate
        // policies are returned only to a caller who may administer them, so
        // policy administration detail is not exposed to other staff.
        $exceptions->render(function (AmbiguousDepositPolicyException $exception, Request $request) {
            $user = $request->user();

            $canSeeDiagnostics = $user !== null && $user->hasAnyPermission([
                'reservations.deposits.policy.view',
                'reservations.deposits.policy.manage',
            ]);

            return response()->json([
                'success' => false,
                'code' => AmbiguousDepositPolicyException::CODE,
                'message' => $exception->getMessage(),
                'diagnostics' => [
                    'candidates' => $canSeeDiagnostics ? $exception->candidates() : [],
                ],
            ], Response::HTTP_CONFLICT);
        });
    })->create();
