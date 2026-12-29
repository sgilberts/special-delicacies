<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\RestaurantSetting;
use App\Services\DeploymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The Deployment Management visibility switch.
 *
 * It lives on the normal Settings page and is registered outside the
 * "deployment enabled" middleware on purpose: switching the feature off must
 * never remove the administrator's ability to switch it back on.
 */
class DeploymentManagementController extends Controller
{
    public function __construct(private readonly DeploymentService $deployment) {}

    public function show(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'enabled' => $this->deployment->managementEnabled(),
                'initialized' => $this->deployment->initialized(),
                'initialized_at' => RestaurantSetting::getValue(DeploymentService::SETTING_INITIALIZED),
            ],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        $this->deployment->setManagementEnabled((bool) $validated['enabled'], $request->user());

        return response()->json([
            'success' => true,
            'message' => $validated['enabled']
                ? 'Deployment Management is enabled. The deployment page is now available to Super Administrators.'
                : 'Deployment Management is disabled. The deployment page and its API are no longer reachable.',
            'data' => [
                'enabled' => $this->deployment->managementEnabled(),
                'initialized' => $this->deployment->initialized(),
            ],
        ]);
    }
}
