<?php

namespace App\Http\Middleware;

use App\Services\Security\AccountSessionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Keep a session's last-activity time current without adding a write to every
 * request: the session row is updated at most once every five minutes.
 *
 * The middleware runs after the request so the authenticated account and its
 * token are already resolved. A failure is reported and never affects the
 * response.
 */
class TrackAccountSessionActivity
{
    public function __construct(private readonly AccountSessionService $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->user() === null) {
            return $response;
        }

        try {
            $this->sessions->touchActivity($request);
        } catch (Throwable $exception) {
            report($exception);
        }

        return $response;
    }
}
