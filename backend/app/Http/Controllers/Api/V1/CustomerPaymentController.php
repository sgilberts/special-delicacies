<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\CustomerPaymentHistoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 16 — a customer's own verified payment history and receipts.
 *
 * Every figure is read from the canonical payment transactions and their
 * allocations; nothing is recalculated in the browser and no receipt is stored.
 */
class CustomerPaymentController extends Controller
{
    public function __construct(private readonly CustomerPaymentHistoryService $payments) {}

    public function index(Request $request): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();

        $payments = $this->payments->list($customer, [
            'search' => $request->query('search'),
            'provider' => $request->query('provider'),
            'from' => $request->query('from'),
            'to' => $request->query('to'),
            'per_page' => $request->query('per_page'),
        ]);

        return response()->json([
            'success' => true,
            'data' => $payments->items(),
            'meta' => [
                'current_page' => $payments->currentPage(),
                'last_page' => $payments->lastPage(),
                'per_page' => $payments->perPage(),
                'total' => $payments->total(),
            ],
        ]);
    }

    public function receipt(Request $request, int $payment): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();

        $receipt = $this->payments->receipt($customer, $payment);
        abort_if($receipt === null, 404);

        return response()->json(['success' => true, 'data' => $receipt]);
    }
}
