<?php

use App\Exceptions\ContractRuleException;
use App\Exceptions\FinanceRuleException;
use App\Exceptions\InventoryRuleException;
use App\Http\Middleware\ApplyCommunicationSettings;
use App\Http\Middleware\EnsureDeploymentAccess;
use App\Http\Middleware\EnsureDeploymentManagementEnabled;
use App\Http\Middleware\EnsureUserHasPermission;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\ResolveRememberedApiToken;
use App\Http\Middleware\TrackAccountSessionActivity;
use App\Services\Deployment\DeploymentAccessService;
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
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: [DeploymentAccessService::COOKIE]);
        $middleware->appendToGroup('api', [
            ResolveRememberedApiToken::class,
            ApplyCommunicationSettings::class,
            TrackAccountSessionActivity::class,
        ]);
        // Route middleware is priority sorted: without this the auth middleware
        // runs before the remembered-session cookie can be turned into a bearer
        // token, so a "remember me" session was rejected as unauthenticated.
        $middleware->prependToPriorityList(AuthenticatesRequests::class, ResolveRememberedApiToken::class);
        $middleware->alias([
            'permission' => EnsureUserHasPermission::class,
            'role' => EnsureUserHasRole::class,
            // Deployment management is a feature an administrator can switch
            // off; while off its pages and API answer 404.
            'deployment.enabled' => EnsureDeploymentManagementEnabled::class,
            'deployment.authorized' => EnsureDeploymentAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Phase 21: a violated stock or procurement rule is a validation
        // failure, not a server error, so it is answered with 422 and — like a
        // validation error — is not written to the error log. Only unexpected
        // failures should reach the log.
        $exceptions->dontReport([InventoryRuleException::class]);
        // Phase 25: a violated financial-management rule (duplicate category,
        // self-approval, invalid credit-limit transition) is a validation
        // failure answered with 422, not a server error.
        $exceptions->dontReport([FinanceRuleException::class]);
        // Phase 21: a violated stock or procurement rule is a validation
        // failure, not a server error. The context carries supporting detail
        // (for example the intervening movements that blocked a count approval).
        $exceptions->render(function (InventoryRuleException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => $exception->getMessage(),
                    'context' => $exception->context,
                ], 422);
            }
        });

        $exceptions->render(function (FinanceRuleException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => $exception->getMessage(),
                    'context' => $exception->context,
                ], 422);
            }
        });

        // Phase 26: a violated contract or recurring-service rule (approval by
        // the submitter, overlapping active contract, quantity outside the
        // agreed range) is a validation failure answered with 422.
        $exceptions->dontReport([ContractRuleException::class]);
        $exceptions->render(function (ContractRuleException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => $exception->getMessage(),
                    'context' => $exception->context,
                ], 422);
            }
        });
    })->create();
