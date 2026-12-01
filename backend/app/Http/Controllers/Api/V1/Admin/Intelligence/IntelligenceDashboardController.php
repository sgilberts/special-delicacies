<?php

namespace App\Http\Controllers\Api\V1\Admin\Intelligence;

use App\Http\Controllers\Api\V1\Admin\Intelligence\Concerns\IntelligenceResponses;
use App\Http\Controllers\Controller;
use App\Services\Intelligence\IntelligenceDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 27 — management intelligence dashboard. Each section is included only
 * when the signed-in user holds the matching permission.
 */
class IntelligenceDashboardController extends Controller
{
    use IntelligenceResponses;

    public function show(Request $request, IntelligenceDashboardService $service): JsonResponse
    {
        return $this->ok($service->build($request->user()));
    }
}
