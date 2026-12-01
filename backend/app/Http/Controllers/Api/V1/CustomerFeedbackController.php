<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\Crm\CustomerFeedbackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 20 — customer feedback submission (decision C2 — owner approved).
 *
 * Only an authenticated customer may submit, the record is always attributed to
 * the session's own account, and the feedback is internal. There is no public
 * listing and no public review surface anywhere in the application.
 */
class CustomerFeedbackController extends Controller
{
    public function __construct(private readonly CustomerFeedbackService $feedback) {}

    public function index(Request $request): JsonResponse
    {
        $page = $this->feedback->forCustomer($this->customer($request), (int) $request->query('per_page', 15));

        return response()->json([
            'success' => true,
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            'publication' => ['public' => (bool) config('crm.feedback.public_publication', false)],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:2000'],
            'order_number' => ['nullable', 'string', 'max:60'],
        ]);

        $feedback = $this->feedback->submit($this->customer($request), $validated, $request);

        return response()->json([
            'success' => true,
            'message' => 'Thank you. Your feedback has been sent to the restaurant team.',
            'data' => $this->feedback->present($feedback, false),
            'publication' => ['public' => (bool) config('crm.feedback.public_publication', false)],
        ], 201);
    }

    private function customer(Request $request): Customer
    {
        /** @var Customer $customer */
        $customer = $request->user();

        return $customer;
    }
}
