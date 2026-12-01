<?php

namespace App\Http\Controllers\Api\V1\Admin\Intelligence;

use App\Http\Controllers\Api\V1\Admin\Intelligence\Concerns\IntelligenceResponses;
use App\Http\Controllers\Controller;
use App\Services\Intelligence\MenuPlanningInsightService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MenuPlanningController extends Controller
{
    use IntelligenceResponses;

    public function show(Request $request, MenuPlanningInsightService $service): JsonResponse
    {
        return $this->ok($service->build($this->periodInput($request)));
    }
}
