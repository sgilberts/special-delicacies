<?php

namespace App\Http\Controllers\Api\V1\Admin\Intelligence;

use App\Http\Controllers\Api\V1\Admin\Intelligence\Concerns\IntelligenceResponses;
use App\Http\Controllers\Controller;
use App\Services\Intelligence\Assistant\ManagementAssistantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 27 — natural-language management assistant.
 *
 * The route requires `business_intelligence.ai_assistant.use`; each reporting
 * tool additionally re-checks its own permission before running.
 */
class ManagementAssistantController extends Controller
{
    use IntelligenceResponses;

    public function ask(Request $request, ManagementAssistantService $service): JsonResponse
    {
        $validated = $request->validate([
            'question' => ['required', 'string', 'min:3', 'max:500'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            // Context for a follow-up in a culinary conversation. Only the
            // dish ids and the visible turns are carried, never other users' data.
            'dish_id' => ['nullable', 'string', 'max:80'],
            'cuisine' => ['nullable', 'string', 'max:60'],
            'meal_type' => ['nullable', 'string', 'max:40'],
            'history' => ['nullable', 'array', 'max:12'],
            'history.*.role' => ['required_with:history', 'in:user,assistant'],
            'history.*.content' => ['required_with:history', 'string', 'max:2000'],
            'history.*.dish_ids' => ['nullable', 'array', 'max:6'],
            'history.*.dish_ids.*' => ['string', 'max:80'],
        ]);

        return $this->ok($service->ask($request->user(), $validated));
    }

    public function history(Request $request, ManagementAssistantService $service): JsonResponse
    {
        return $this->ok(['rows' => $service->history($request->user())]);
    }

    public function status(Request $request, ManagementAssistantService $service): JsonResponse
    {
        return $this->ok($service->status($request->user()));
    }
}
