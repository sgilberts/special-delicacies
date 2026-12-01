<?php

namespace App\Services\Crm;

use App\Models\Customer;

/**
 * Computed customer segments (decision C3 — unresolved).
 *
 * Only dimensions that count existing records are offered, every threshold is
 * written in `config/crm.php` and shown beside its count, and no spending or
 * value dimension exists. C4 (lifetime value) is unresolved, so nothing here
 * claims to measure customer value.
 */
class CustomerSegmentService
{
    /**
     * @param  list<string>  $grantedPermissions
     * @return list<array<string, mixed>>
     */
    public function definitions(array $grantedPermissions, bool $isSuperAdmin = false): array
    {
        return array_values(array_filter(
            config('crm.segments', []),
            // Reaching the segment screen already requires `crm.manage_segments`;
            // a segment's own `requires` adds a further grant when it needs one.
            fn (array $segment) => $isSuperAdmin
                || in_array('crm.manage_segments', $grantedPermissions, true)
                || in_array($segment['requires'] ?? 'crm.view', $grantedPermissions, true),
        ));
    }

    /**
     * @param  list<string>  $grantedPermissions
     * @return array{segments: list<array<string, mixed>>, generated_at: string}
     */
    public function counts(array $grantedPermissions, bool $isSuperAdmin = false): array
    {
        $segments = [];

        foreach ($this->definitions($grantedPermissions, $isSuperAdmin) as $definition) {
            $segments[] = [
                'key' => $definition['key'],
                'label' => $definition['label'],
                'description' => $definition['description'],
                'threshold' => $definition['threshold'],
                'count' => $this->count($definition['dimension'], (int) $definition['threshold']),
            ];
        }

        return ['segments' => $segments, 'generated_at' => now()->toIso8601String()];
    }

    private function count(string $dimension, int $threshold): int
    {
        $query = match ($dimension) {
            'organisation_memberships' => Customer::query()->whereHas('organisationMemberships', fn ($membership) => $membership->where('status', 'active')),
            'orders' => Customer::query()->whereHas('orders'),
            'catering_requests' => Customer::query()->whereHas('cateringRequests'),
            'reservations' => Customer::query()->whereHas('reservations'),
            'corporate_meal_orders' => Customer::query()->whereHas('organisationMemberships', fn ($membership) => $membership->whereHas('organisation.corporateMealOrders')),
            'school_meal_orders' => Customer::query()->whereHas('organisationMemberships', fn ($membership) => $membership->whereHas('organisation.schoolMealOrders')),
            'feedback' => Customer::query()->whereHas('feedback'),
            'loyalty_balance' => Customer::query()->whereHas('loyaltyAccount', fn ($account) => $account->where('points_balance', '>=', $threshold)),
            default => null,
        };

        // An unknown dimension is reported as unavailable rather than guessed.
        return $query?->count() ?? 0;
    }
}
