<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\Loyalty\LoyaltyLedgerService;
use App\Services\Loyalty\LoyaltyRedemptionService;
use App\Services\Loyalty\LoyaltySettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 20 — a customer's own loyalty view.
 *
 * The customer is always the authenticated account: no customer id is accepted
 * from the request, and only the caller's own balance and ledger are returned.
 */
class CustomerLoyaltyController extends Controller
{
    public function __construct(
        private readonly LoyaltyLedgerService $ledger,
        private readonly LoyaltyRedemptionService $redemption,
        private readonly LoyaltySettingsService $settings,
    ) {}

    public function summary(Request $request): JsonResponse
    {
        $customer = $this->customer($request);
        $programme = $this->settings->current();

        return response()->json(['success' => true, 'data' => [
            'summary' => $this->ledger->summary($customer),
            'programme' => [
                'active' => (bool) $programme->is_enabled,
                'currency' => $programme->currency,
                'points_per_unit' => (string) $programme->points_per_unit,
                'earning_basis' => $programme->earning_basis,
                'earning_scope' => config('loyalty.earning.scope', ['order']),
            ],
            'rewards' => [
                'available' => $this->redemption->isEnabled(),
                'items' => $this->redemption->availableRewards(),
                'message' => $this->redemption->isEnabled()
                    ? null
                    : 'Rewards are not available yet. Points are being collected and will be redeemable once the reward catalogue is approved.',
            ],
        ]]);
    }

    public function history(Request $request): JsonResponse
    {
        $customer = $this->customer($request);
        $page = $this->ledger->history($customer, (int) $request->query('per_page', 20));

        return response()->json([
            'success' => true,
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    private function customer(Request $request): Customer
    {
        /** @var Customer $customer */
        $customer = $request->user();

        return $customer;
    }
}
