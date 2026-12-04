<?php

namespace App\Http\Controllers\Api\V1\Admin\Intelligence;

use App\Http\Controllers\Api\V1\Admin\Intelligence\Concerns\IntelligenceResponses;
use App\Http\Controllers\Controller;
use App\Services\Intelligence\Culinary\CulinaryIntelligenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * AI Culinary Intelligence — menu research, recipe guidance and a culinary
 * question-and-answer workspace.
 *
 * The route requires `business_intelligence.ai_assistant.use`; the service only
 * ever receives the restaurant's own location and menu names, never customer,
 * staff or financial records.
 */
class CulinaryIntelligenceController extends Controller
{
    use IntelligenceResponses;

    public function context(CulinaryIntelligenceService $service): JsonResponse
    {
        return $this->ok($service->context());
    }

    public function recommend(Request $request, CulinaryIntelligenceService $service): JsonResponse
    {
        $validated = $request->validate([
            'cuisine' => ['nullable', 'string', 'max:60'],
            'meal_type' => ['nullable', 'string', 'max:40'],
            'occasion' => ['nullable', 'string', 'max:40'],
            'dietary' => ['nullable', 'string', 'max:40'],
            'ingredient' => ['nullable', 'string', 'max:60'],
            'scope' => ['nullable', 'in:local,international,any'],
            'query' => ['nullable', 'string', 'max:120'],
            'count' => ['nullable', 'integer', 'min:1', 'max:6'],
        ]);

        return $this->ok($service->recommend($validated));
    }

    /**
     * One reference recipe, rescaled to the requested cover count.
     */
    public function recipe(Request $request, string $recipe, CulinaryIntelligenceService $service): JsonResponse
    {
        $validated = $request->validate([
            'servings' => ['nullable', 'integer', 'min:1', 'max:'.CulinaryIntelligenceService::MAX_SERVINGS],
        ]);

        $dish = $service->recipe($recipe, $validated['servings'] ?? null);

        if ($dish === null) {
            return response()->json([
                'success' => false,
                'message' => 'That recipe is not in the culinary reference set.',
            ], 404);
        }

        return $this->ok($dish);
    }

    public function ask(Request $request, CulinaryIntelligenceService $service): JsonResponse
    {
        $validated = $request->validate([
            'question' => ['required', 'string', 'min:3', 'max:500'],
            'dish_id' => ['nullable', 'string', 'max:80'],
            'cuisine' => ['nullable', 'string', 'max:60'],
            'meal_type' => ['nullable', 'string', 'max:40'],
            'history' => ['nullable', 'array', 'max:12'],
            'history.*.role' => ['required_with:history', 'in:user,assistant'],
            'history.*.content' => ['required_with:history', 'string', 'max:2000'],
            'history.*.dish_ids' => ['nullable', 'array', 'max:6'],
            'history.*.dish_ids.*' => ['string', 'max:80'],
        ]);

        return $this->ok($service->ask($validated));
    }
}
