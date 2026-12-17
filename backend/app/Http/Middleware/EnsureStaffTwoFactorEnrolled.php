<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Staff accounts must complete authenticator enrollment before they can use the
 * staff console. Super Administrators are not exempt. Only the endpoints needed
 * to see the session, enroll, or sign out remain reachable while unenrolled.
 */
class EnsureStaffTwoFactorEnrolled
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        if ($user->hasEnabledTwoFactor()) {
            return $next($request);
        }

        $allowed = [
            'api/v1/auth/me',
            'api/v1/auth/logout',
            'api/v1/auth/profile',
            'api/v1/auth/two-factor',
            'api/v1/auth/two-factor/*',
            'api/v1/auth/security/*',
            'api/v1/auth/passkeys',
            'api/v1/auth/passkeys/*',
            'api/v1/auth/verification/*',
        ];

        if ($request->is(...$allowed)) {
            return $next($request);
        }

        return response()->json([
            'success' => false,
            'code' => 'two_factor_enrollment_required',
            'message' => 'Two-factor authentication enrollment is required before using the staff console.',
        ], Response::HTTP_FORBIDDEN);
    }
}
