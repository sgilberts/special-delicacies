<?php

namespace App\Http\Middleware;

use App\Models\Organisation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 14 — school-only endpoints must not exist on a corporate organisation.
 *
 * Returns 404 (never 403) so a corporate account cannot discover that a school
 * endpoint is there. Runs before EnsureOrganisationPermission, which still
 * enforces membership and the specific school permission.
 */
class EnsureSchoolOrganisation
{
    public function handle(Request $request, Closure $next): Response
    {
        $routeOrganisation = $request->route('organisation');
        $organisation = $routeOrganisation instanceof Organisation
            ? $routeOrganisation
            : Organisation::query()->find($routeOrganisation);

        if (! $organisation || ! $organisation->isSchool()) {
            return response()->json(['success' => false, 'message' => 'Organisation not found.'], 404);
        }

        return $next($request);
    }
}
