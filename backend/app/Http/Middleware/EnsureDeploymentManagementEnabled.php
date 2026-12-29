<?php

namespace App\Http\Middleware;

use App\Services\DeploymentService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Deployment management is a feature an administrator can switch off. While it
 * is off the deployment pages and their API answer 404, exactly as if the
 * feature did not exist, so a direct URL never reveals it. The Settings toggle
 * that re-enables it is registered outside this middleware.
 */
class EnsureDeploymentManagementEnabled
{
    public function __construct(private readonly DeploymentService $deployment) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->deployment->managementEnabled()) {
            abort(404, 'Not found.');
        }

        return $next($request);
    }
}
