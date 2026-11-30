<?php

use App\Http\Middleware\EnsureUserHasPermission;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\ResolveRememberedApiToken;
use App\Services\ApiTokenSession;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: [
            ApiTokenSession::STAFF_COOKIE,
            ApiTokenSession::CUSTOMER_COOKIE,
        ]);
        $middleware->appendToGroup('api', [ResolveRememberedApiToken::class]);
        // The remembered-session cookie must be turned into a bearer token before
        // Sanctum's Authenticate middleware runs, otherwise persistent sessions
        // are rejected before the cookie can be resolved.
        $middleware->prependToPriorityList(AuthenticatesRequests::class, ResolveRememberedApiToken::class);
        $middleware->alias([
            'permission' => EnsureUserHasPermission::class,
            'role' => EnsureUserHasRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
