<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Concerns\SortsListings;
use App\Http\Controllers\Controller;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use App\Services\CustomerManagementService;
use App\Services\Marketing\VoucherService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 20 — voucher administration.
 *
 * V3 (owner approved): a redemption is recorded and never changes `orders.total`
 * or the amount charged by the payment gateway. The payload states this
 * explicitly so the interface cannot imply a discount was taken.
 */
class VoucherController extends Controller
{
    use SortsListings;

    public function __construct(
        private readonly VoucherService $vouchers,
        private readonly CustomerManagementService $customers,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'string', 'in:active,inactive'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Voucher::query();

        if (filled($validated['search'] ?? null)) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $validated['search']).'%';
            $query->where(fn ($where) => $where->where('code', 'like', $term)->orWhere('name', 'like', $term));
        }

        if (($validated['status'] ?? '') === 'active') {
            $query->where('is_active', true);
        }
        if (($validated['status'] ?? '') === 'inactive') {
            $query->where('is_active', false);
        }

        $this->applySort($query, $request, [
            'code' => 'code',
            'value' => 'discount_value',
            'limits' => 'usage_limit_total',
            'status' => 'is_active',
        ], 'created_at');

        $page = $query->paginate(max(1, min((int) ($validated['per_page'] ?? 20), 100)));

        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn (Voucher $voucher) => $this->vouchers->present($voucher))->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            'policy' => [
                'apply_to_order_total' => false,
                'message' => 'A voucher redemption is recorded against the order. The order total and the amount charged by the payment gateway are never changed (decision V3).',
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40'],
            'name' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'discount_type' => ['nullable', 'string', 'in:fixed,percent'],
            'discount_value' => ['required', 'numeric', 'min:0.01'],
            'minimum_order_value' => ['nullable', 'numeric', 'min:0'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'usage_limit_total' => ['required', 'integer', 'min:1'],
            'usage_limit_per_customer' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $voucher = $this->vouchers->create($validated, $request->user(), $request);

        return response()->json([
            'success' => true,
            'message' => 'Voucher created. It does not change any order total.',
            'data' => $this->vouchers->present($voucher),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $voucher = Voucher::query()->findOrFail($id);

        $validated = $request->validate([
            'code' => ['sometimes', 'string', 'max:40'],
            'name' => ['sometimes', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'discount_type' => ['sometimes', 'string', 'in:fixed,percent'],
            'discount_value' => ['sometimes', 'numeric', 'min:0.01'],
            'minimum_order_value' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
            'usage_limit_total' => ['sometimes', 'integer', 'min:1'],
            'usage_limit_per_customer' => ['sometimes', 'integer', 'min:1'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $voucher = $this->vouchers->update($voucher, $validated, $request->user(), $request);

        return response()->json(['success' => true, 'message' => 'Voucher updated.', 'data' => $this->vouchers->present($voucher)]);
    }

    public function issue(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
        ]);

        $voucher = Voucher::query()->findOrFail($id);
        $customer = $this->customers->findOrFail((int) $validated['customer_id']);
        $this->vouchers->issue($voucher, $customer, $request->user(), $request);

        return response()->json(['success' => true, 'message' => 'Voucher issued to '.$customer->name.'.']);
    }

    public function redemptions(Request $request, int $id): JsonResponse
    {
        $voucher = Voucher::query()->findOrFail($id);

        $page = VoucherRedemption::query()
            ->with('customer:id,name,phone')
            ->where('voucher_id', $voucher->id)
            ->orderByDesc('applied_at')->orderByDesc('id')
            ->paginate(max(1, min((int) $request->query('per_page', 20), 100)));

        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn (VoucherRedemption $redemption) => [
                'id' => $redemption->id,
                'customer' => $redemption->customer ? ['id' => $redemption->customer->id, 'name' => $redemption->customer->name] : null,
                'subject_type' => $redemption->subject_type,
                'subject_id' => $redemption->subject_id,
                'discount_amount' => (string) $redemption->discount_amount,
                'currency' => $redemption->currency,
                'status' => $redemption->status,
                'applied_at' => $redemption->applied_at,
                'reversed_at' => $redemption->reversed_at,
                'reversal_reason' => $redemption->reversal_reason,
            ])->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function reverseRedemption(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $redemption = VoucherRedemption::query()->findOrFail($id);

        try {
            $redemption = $this->vouchers->reverse($redemption, $request->user(), $validated['reason']);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'message' => 'Voucher redemption reversed.', 'data' => ['status' => $redemption->status]]);
    }
}
