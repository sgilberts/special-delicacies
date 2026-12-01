<?php

namespace App\Http\Controllers\Api\V1\Admin\Intelligence;

use App\Http\Controllers\Api\V1\Admin\Intelligence\Concerns\IntelligenceResponses;
use App\Http\Controllers\Controller;
use App\Services\Intelligence\AnomalyDetectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnomalyController extends Controller
{
    use IntelligenceResponses;

    public function index(AnomalyDetectionService $service): JsonResponse
    {
        return $this->ok($service->build());
    }

    public function acknowledge(Request $request, string $key, AnomalyDetectionService $service): JsonResponse
    {
        $validated = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return $this->ok($service->acknowledge($request->user(), $key, $validated['note'] ?? null));
    }
}
