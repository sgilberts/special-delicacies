<?php

namespace App\Http\Controllers\Api\V1\Admin\Intelligence;

use App\Http\Controllers\Api\V1\Admin\Intelligence\Concerns\IntelligenceResponses;
use App\Http\Controllers\Controller;
use App\Services\Intelligence\Culinary\CulinaryIntelligenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * AI Culinary Intelligence — menu research, recipes and culinary questions.
 *
 * Read-only: no endpoint publishes a menu, edits a recipe or changes stock.
 * Routes carry `business_intelligence.view` for research and
 * `business_intelligence.ai_assistant.use` for questions, so access matches the
 * existing intelligence audience.
 */
class CulinaryIntelligenceController extends Controller
{
    use IntelligenceResponses;

    public function context(CulinaryIntelligenceService $service): JsonResponse
    {
        return $this->ok($service->context());
    }

    public function recommendations(Request $request, CulinaryIntelligenceService $service): JsonResponse
    {
        $validated = $request->validate([
            'query' => ['nullable', 'string', 'max:120'],
            'cuisine' => ['nullable', 'string', 'max:40'],
            'meal_type' => ['nullable', 'string', 'max:20'],
            'occasion' => ['nullable', 'string', 'max:20'],
            'dietary' => ['nullable', 'string', 'max:20'],
            'local_only' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);

        return $this->ok($service->recommendations($validated));
    }

    public function recipe(Request $request, string $slug, CulinaryIntelligenceService $service): JsonResponse
    {
        $validated = $request->validate([
            'servings' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $recipe = $service->recipe($slug, isset($validated['servings']) ? (int) $validated['servings'] : null);

        if ($recipe === null) {
            return response()->json([
                'success' => false,
                'message' => 'That dish is not in the culinary reference set.',
            ], 404);
        }

        return $this->ok($recipe);
    }

    public function ask(Request $request, CulinaryIntelligenceService $service): JsonResponse
    {
        $validated = $request->validate([
            'question' => ['required', 'string', 'min:3', 'max:600'],
            'history' => ['nullable', 'array', 'max:8'],
            'history.*.role' => ['nullable', 'string', 'in:user,assistant'],
            'history.*.text' => ['nullable', 'string', 'max:600'],
            'context' => ['nullable', 'array'],
            'context.dishes' => ['nullable', 'array', 'max:8'],
            'context.dishes.*.slug' => ['nullable', 'string', 'max:80'],
            'context.dishes.*.name' => ['nullable', 'string', 'max:120'],
        ]);

        return $this->ok($service->ask($request->user(), $validated));
    }
}
