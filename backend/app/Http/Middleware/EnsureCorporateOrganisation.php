<?php

namespace App\Http\Middleware;

use App\Models\Organisation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Corporate-only endpoints must not exist on a school organisation, mirroring
 * EnsureSchoolOrganisation. Returns 404 so a school account cannot discover the
 * corporate surface; EnsureOrganisationPermission still enforces membership and
 * the specific permission afterwards.
 */
class EnsureCorporateOrganisation
{
    public function handle(Request $request, Closure $next): Response
    {
        $routeOrganisation = $request->route('organisation');
        $organisation = $routeOrganisation instanceof Organisation
            ? $routeOrganisation
            : Organisation::query()->find($routeOrganisation);

        if (! $organisation || $organisation->type !== Organisation::TYPE_CORPORATE) {
            return response()->json(['success' => false, 'message' => 'Organisation not found.'], 404);
        }

        return $next($request);
    }
}
