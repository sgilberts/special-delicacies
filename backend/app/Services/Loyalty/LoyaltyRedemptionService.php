<?php

namespace App\Services\Loyalty;

use App\Models\Customer;
use App\Models\LoyaltyReward;
use App\Models\User;
use DomainException;

/**
 * Loyalty redemption (decision L8 — owner approved: no redeemable rewards until
 * the reward catalogue is approved).
 *
 * The restriction is enforced on the backend, not by hiding a button: every
 * redemption attempt is refused here, whatever the caller sends, and only an
 * *active* reward on an approved catalogue could ever pass.
 */
class LoyaltyRedemptionService
{
    public function isEnabled(): bool
    {
        return (bool) config('loyalty.redemption.enabled', false);
    }

    /**
     * Rewards a customer may currently see. Empty while L8 is in force.
     *
     * @return list<array<string, mixed>>
     */
    public function availableRewards(): array
    {
        if (! $this->isEnabled()) {
            return [];
        }

        return LoyaltyReward::query()
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('available_from')->orWhere('available_from', '<=', now()))
            ->where(fn ($query) => $query->whereNull('available_until')->orWhere('available_until', '>=', now()))
            ->orderBy('points_cost')
            ->get()
            ->map(fn (LoyaltyReward $reward) => [
                'id' => $reward->id,
                'name' => $reward->name,
                'description' => $reward->description,
                'points_cost' => (int) $reward->points_cost,
                'service_scope' => $reward->service_scope,
            ])->all();
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function redeem(Customer $customer, LoyaltyReward $reward, array $context = [], ?User $actor = null): never
    {
        if (! $this->isEnabled()) {
            throw new DomainException('Loyalty reward redemption is not available yet. The reward catalogue has not been approved.');
        }

        if (! $reward->is_active) {
            throw new DomainException('That reward is not active.');
        }

        // Reached only after the owner approves the catalogue and redemption
        // rules (L8–L10); the ledger and account locking already exist for it.
        throw new DomainException('Loyalty reward redemption rules have not been approved.');
    }
}
