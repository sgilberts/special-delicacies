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
            // Context for a follow-up. Only the visible turns are carried: the
            // culinary workspace uses the dish ids, and a reporting follow-up
            // uses the tool, period and figures the previous answer reported.
            // Never another user's data.
            'dish_id' => ['nullable', 'string', 'max:80'],
            'cuisine' => ['nullable', 'string', 'max:60'],
            'meal_type' => ['nullable', 'string', 'max:40'],
            'history' => ['nullable', 'array', 'max:12'],
            'history.*.role' => ['nullable', 'in:user,assistant'],
            'history.*.content' => ['nullable', 'string', 'max:2000'],
            'history.*.dish_ids' => ['nullable', 'array', 'max:6'],
            'history.*.dish_ids.*' => ['string', 'max:80'],
            'history.*.tool' => ['nullable', 'string', 'max:80'],
            'history.*.question' => ['nullable', 'string', 'max:500'],
            'history.*.answer' => ['nullable', 'string', 'max:4000'],
            // The whole period block a reporting tool returned is carried, so a
            // follow-up reports the same period rather than a re-derived one.
            'history.*.period' => ['nullable', 'array'],
            'history.*.period.preset' => ['nullable', 'string', 'max:40'],
            'history.*.period.label' => ['nullable', 'string', 'max:120'],
            'history.*.period.from' => ['nullable', 'string', 'max:40'],
            'history.*.period.to' => ['nullable', 'string', 'max:40'],
            'history.*.period.days' => ['nullable', 'integer'],
            'history.*.period.timezone' => ['nullable', 'string', 'max:64'],
            'history.*.period.previous' => ['nullable', 'array'],
            'history.*.period.previous.from' => ['nullable', 'string', 'max:40'],
            'history.*.period.previous.to' => ['nullable', 'string', 'max:40'],
            'history.*.period.previous.label' => ['nullable', 'string', 'max:120'],
            'history.*.figures' => ['nullable', 'array'],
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
