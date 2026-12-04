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
            // The previous answer, so a follow-up can refer to it. The assistant
            // only re-reads it; it is never treated as measured data.
            'history' => ['nullable', 'array', 'max:6'],
            'history.*.tool' => ['nullable', 'string', 'max:80'],
            'history.*.question' => ['nullable', 'string', 'max:500'],
            'history.*.answer' => ['nullable', 'string', 'max:2000'],
            'history.*.period' => ['nullable'],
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
