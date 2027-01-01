<?php

namespace App\Http\Middleware;

use App\Services\Deployment\DeploymentAccessService;
use Closure;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureDeploymentAccess
{
    public function __construct(private readonly DeploymentAccessService $access, private readonly AuthFactory $auth) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->auth->shouldUse('sanctum');
        $user = $this->auth->guard('sanctum')->user();
        $request->setUserResolver(static fn () => $user);

        $credential = $this->access->credentialFor($request);
        $staffAllowed = $user !== null && $user->hasRole('super-admin') && $user->hasEnabledTwoFactor();
        if (! $staffAllowed && $credential === null) {
            $status = $user === null ? 401 : 403;

            return response()->json(['success' => false, 'message' => 'Deployment authorization is required.'], $status);
        }

        if ($credential !== null) {
            $request->attributes->set('deployment_access_credential_id', $credential->id);
            $request->attributes->set('deployment_access_label', $credential->label);
            if (! $request->isMethodSafe() && ! $this->access->originAllowed($request)) {
                return response()->json(['success' => false, 'message' => 'The request origin is not authorized for deployment actions.'], 403);
            }
        }

        return $next($request);
    }
}
