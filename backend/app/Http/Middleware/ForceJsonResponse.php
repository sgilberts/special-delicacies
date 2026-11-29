<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The API only ever speaks JSON.
 *
 * Without this, a client that omits `Accept: application/json` (a browser tab,
 * an uptime probe, a script) makes the authentication middleware try to build a
 * web login redirect. There is no web login route, so an unauthenticated call
 * surfaced as a 500 instead of the 401 it is. Declaring the expectation here
 * keeps 401/403/404/422 responses JSON for every API request.
 */
class ForceJsonResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->expectsJson()) {
            $request->headers->set('Accept', 'application/json');
        }

        return $next($request);
    }
}
