<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\CustomerFeedback;
use App\Services\Crm\CustomerFeedbackService;
use App\Services\Crm\CustomerProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 20 — internal customer feedback moderation.
 *
 * There is deliberately no public endpoint and no public listing: feedback is for
 * internal restaurant use (decision C2), and `config('crm.feedback.public_publication')`
 * is false.
 */
class CustomerFeedbackController extends Controller
{
    public function __construct(
        private readonly CustomerFeedbackService $feedback,
        private readonly CustomerProfileService $profile,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:'.implode(',', config('crm.feedback.statuses', ['pending']))],
            'search' => ['nullable', 'string', 'max:150'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = $this->feedback->queue($validated);

        return response()->json([
            'success' => true,
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            'counts' => $this->profile->feedbackStatusCounts(),
            'publication' => ['public' => (bool) config('crm.feedback.public_publication', false)],
        ]);
    }

    public function moderate(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', config('crm.feedback.statuses', ['pending']))],
            'moderation_note' => ['nullable', 'string', 'max:500'],
            'response_body' => ['nullable', 'string', 'max:2000'],
        ]);

        $feedback = CustomerFeedback::query()->findOrFail($id);
        $feedback = $this->feedback->moderate($feedback, $validated, $request->user(), $request);

        return response()->json([
            'success' => true,
            'message' => 'Feedback updated.',
            'data' => $this->feedback->present($feedback, true),
        ]);
    }
}
