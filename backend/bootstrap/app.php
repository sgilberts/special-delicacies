<?php

use App\Exceptions\AmbiguousDepositPolicyException;
use App\Http\Middleware\EnsureUserHasPermission;
use App\Http\Middleware\EnsureUserHasRole;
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
        $middleware->appendToGroup('api', [ResolveRememberedApiToken::class]);
        $middleware->alias([
            'permission' => EnsureUserHasPermission::class,
            'role' => EnsureUserHasRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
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
