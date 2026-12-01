<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\LoyaltyAccount;
use App\Services\CustomerManagementService;
use App\Services\Loyalty\LoyaltyLedgerService;
use App\Services\Loyalty\LoyaltyRedemptionService;
use App\Services\Loyalty\LoyaltySettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 20 — loyalty programme administration.
 *
 * The earning rate is read and written here, never supplied by the caller when
 * points are awarded. Changing it is audited and prospective: no historical
 * ledger entry is recalculated.
 */
class AdminLoyaltyController extends Controller
{
    public function __construct(
        private readonly LoyaltySettingsService $settings,
        private readonly LoyaltyLedgerService $ledger,
        private readonly LoyaltyRedemptionService $redemption,
        private readonly CustomerManagementService $customers,
    ) {}

    public function settings(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->settings->present() + [
                'redemption' => [
                    'enabled' => $this->redemption->isEnabled(),
                    'message' => $this->redemption->isEnabled()
                        ? null
                        : 'Reward redemption is not available. The reward catalogue has not been approved (decision L8).',
                ],
            ],
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'is_enabled' => ['sometimes', 'boolean'],
            'points_per_unit' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            'include_delivery_fee' => ['sometimes', 'boolean'],
            'earning_basis' => ['sometimes', 'string'],
        ]);

        $this->settings->update($validated, $request->user(), $request);

        return response()->json([
            'success' => true,
            'message' => 'Loyalty configuration updated. Existing points are unchanged; the new rate applies to future receipts.',
            'data' => $this->settings->present(),
        ]);
    }

    public function accounts(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = LoyaltyAccount::query()->with('customer:id,name,phone,email')->orderByDesc('points_balance');

        if (filled($validated['search'] ?? null)) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $validated['search']).'%';
            $query->whereHas('customer', fn ($customer) => $customer->where('name', 'like', $term)
                ->orWhere('phone', 'like', $term)->orWhere('email', 'like', $term));
        }

        $page = $query->paginate(max(1, min((int) ($validated['per_page'] ?? 20), 100)));

        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn (LoyaltyAccount $account) => [
                'customer_id' => $account->customer_id,
                'customer' => $account->customer ? [
                    'id' => $account->customer->id,
                    'name' => $account->customer->name,
                    'phone' => $account->customer->phone,
                    'email' => $account->customer->email,
                ] : null,
                'points_balance' => (int) $account->points_balance,
                'lifetime_earned' => (int) $account->lifetime_earned,
                'lifetime_reversed' => (int) $account->lifetime_reversed,
                'status' => $account->status,
            ])->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function account(Request $request, int $customerId): JsonResponse
    {
        $customer = $this->customers->findOrFail($customerId);
        $history = $this->ledger->history($customer, (int) $request->query('per_page', 20));

        return response()->json([
            'success' => true,
            'data' => [
                'customer' => ['id' => $customer->id, 'name' => $customer->name, 'phone' => $customer->phone],
                'summary' => $this->ledger->summary($customer),
                'entries' => $history->items(),
                'meta' => [
                    'current_page' => $history->currentPage(),
                    'last_page' => $history->lastPage(),
                    'total' => $history->total(),
                ],
            ],
        ]);
    }
}
