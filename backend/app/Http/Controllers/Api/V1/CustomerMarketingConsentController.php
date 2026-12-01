<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\Marketing\MarketingConsentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 20 — the customer's own marketing consent.
 *
 * Deliberately separate from the transactional notification preferences exposed
 * by `CustomerNotificationController`: turning marketing off never stops order,
 * delivery or receipt messages, and receiving those messages never grants
 * marketing consent.
 */
class CustomerMarketingConsentController extends Controller
{
    public function __construct(private readonly MarketingConsentService $consent) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => [
            'channels' => $this->consent->summary($this->customer($request)),
            'transactional_preferences_are_separate' => true,
            'statement' => 'Marketing consent is separate from order and delivery notifications. Changing it never stops messages about your orders.',
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        $rules = [];
        foreach ($this->consent->channels() as $channel) {
            $rules[$channel] = ['sometimes', 'boolean'];
        }

        $validated = $request->validate($rules);

        return response()->json([
            'success' => true,
            'message' => 'Marketing preferences updated.',
            'data' => [
                'channels' => $this->consent->updateFromPortal($this->customer($request), $validated, $request),
                'transactional_preferences_are_separate' => true,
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
