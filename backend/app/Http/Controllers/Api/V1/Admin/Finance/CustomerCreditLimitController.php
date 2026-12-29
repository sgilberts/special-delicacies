<?php

namespace App\Http\Controllers\Api\V1\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Models\CustomerCreditLimit;
use App\Services\Finance\CustomerCreditLimitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 25 — customer and organisation credit limits.
 *
 * A limit is recorded and reported. It does not block any order or invoice
 * while enforcement is disabled (D25-06), and it never touches prepaid credit.
 */
class CustomerCreditLimitController extends Controller
{
    use FinanceResponses;

    public function __construct(private readonly CustomerCreditLimitService $limits) {}

    public function index(Request $request): JsonResponse
    {
        return $this->paginated($this->limits->list($request->query(), $this->requestedSort($request, CustomerCreditLimitService::SORTS)), [
            'enforcement' => $this->limits->enforcement(),
            'definitions' => $this->limits->definitions(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'organisation_id' => ['nullable', 'integer', 'exists:organisations,id'],
            'currency' => ['nullable', 'string', 'size:3'],
            'limit_amount' => ['required', 'numeric', 'min:0.01', 'max:999999999999.99'],
            'effective_date' => ['nullable', 'date_format:Y-m-d'],
            'expiry_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_date'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $limit = $this->limits->propose($request->user(), $validated);

        return response()->json(['success' => true, 'data' => $this->limits->presentOne($limit)], 201);
    }

    public function show(CustomerCreditLimit $creditLimit): JsonResponse
    {
        return $this->ok(['data' => $this->limits->show($creditLimit)]);
    }

    public function approve(Request $request, CustomerCreditLimit $creditLimit): JsonResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        return $this->ok(['data' => $this->limits->presentOne($this->limits->approve($request->user(), $creditLimit, $validated['reason'] ?? null))]);
    }

    public function reject(Request $request, CustomerCreditLimit $creditLimit): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        return $this->ok(['data' => $this->limits->presentOne($this->limits->reject($request->user(), $creditLimit, $validated['reason']))]);
    }

    public function suspend(Request $request, CustomerCreditLimit $creditLimit): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        return $this->ok(['data' => $this->limits->presentOne($this->limits->suspend($request->user(), $creditLimit, $validated['reason']))]);
    }

    public function remove(Request $request, CustomerCreditLimit $creditLimit): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        return $this->ok(['data' => $this->limits->presentOne($this->limits->remove($request->user(), $creditLimit, $validated['reason']))]);
    }
}
