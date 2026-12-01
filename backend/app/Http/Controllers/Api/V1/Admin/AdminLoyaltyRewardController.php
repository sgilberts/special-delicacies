<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\LoyaltyReward;
use App\Services\Loyalty\LoyaltyRedemptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Reward catalogue foundation (decision L8 — owner approved: no redeemable
 * rewards until the catalogue is approved).
 *
 * Rewards may be recorded for preparation, but every one is created inactive and
 * activation is refused, so nothing unapproved can ever reach a customer.
 */
class AdminLoyaltyRewardController extends Controller
{
    public function __construct(private readonly LoyaltyRedemptionService $redemption) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => LoyaltyReward::query()->orderBy('points_cost')->get(),
            'redemption' => [
                'enabled' => $this->redemption->isEnabled(),
                'message' => 'Reward redemption is not available until the owner approves the reward catalogue and its rules (decision L8).',
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'points_cost' => ['required', 'integer', 'min:1'],
            'service_scope' => ['nullable', 'string', 'in:order,catering,reservation,any'],
        ]);

        if (($request->boolean('is_active')) === true) {
            return response()->json([
                'success' => false,
                'message' => 'A reward cannot be activated: the reward catalogue has not been approved (decision L8).',
            ], 409);
        }

        $reward = LoyaltyReward::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'points_cost' => $validated['points_cost'],
            'service_scope' => $validated['service_scope'] ?? 'order',
            'is_active' => false,
            'created_by' => $request->user()->id,
        ]);

        return response()->json(['success' => true, 'message' => 'Reward recorded as inactive.', 'data' => $reward], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $reward = LoyaltyReward::query()->findOrFail($id);

        if ($request->boolean('is_active') === true) {
            return response()->json([
                'success' => false,
                'message' => 'A reward cannot be activated: the reward catalogue has not been approved (decision L8).',
            ], 409);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'points_cost' => ['sometimes', 'integer', 'min:1'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $reward->fill($validated + ['is_active' => false])->save();

        return response()->json(['success' => true, 'message' => 'Reward updated.', 'data' => $reward->refresh()]);
    }
}
