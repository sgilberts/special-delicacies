<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Deployment\DeploymentAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class DeploymentAccessController extends Controller
{
    public function __construct(private readonly DeploymentAccessService $access) {}

    public function status(Request $request): JsonResponse
    {
        $credential = $this->access->credentialFor($request);
        $staff = $request->user()?->hasRole('super-admin') && $request->user()?->hasEnabledTwoFactor();

        return response()->json([
            'success' => true,
            'data' => [
                'authorized' => $staff || $credential !== null,
                'expires_at' => $credential?->session_expires_at?->toIso8601String(),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    /** Pair with a one-time code created by `php artisan deployment:access-pair`. */
    public function pair(Request $request): RedirectResponse
    {
        $validated = $request->validate(['pairing_code' => ['required', 'string', 'max:200']]);
        $paired = $this->access->pair($validated['pairing_code']);
        if ($paired === null) {
            return redirect(rtrim((string) config('app.frontend_url'), '/').'/deployment-settings?deployment-access=invalid')
                ->withCookie($this->access->clearCookie($request));
        }

        [, $session, $expiresAt] = $paired;

        return redirect(rtrim((string) config('app.frontend_url'), '/').'/deployment-settings')
            ->withCookie($this->access->protectCookie($request, $session, $expiresAt));
    }

    public function logout(Request $request): JsonResponse
    {
        $this->access->revokeSession($request);

        return response()->json(['success' => true])->withCookie($this->access->clearCookie($request));
    }
}
