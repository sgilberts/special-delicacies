<?php

namespace App\Services\Delivery;

use App\Models\User;

/**
 * Phase 24 — private channel authorization for delivery operations.
 *
 * Dispatch channels are restricted to staff who already hold delivery
 * operational authority; a driver's own channel is restricted to that driver.
 */
class DeliveryChannelAccess
{
    public function operations(User $user): bool
    {
        if (! $user->is_active) {
            return false;
        }

        return $user->hasRole('super-admin')
            || $user->hasPermission('delivery.dispatch.view')
            || $user->hasPermission('deliveries.view')
            || $user->hasPermission('fleet.view');
    }

    public function driver(User $user, int $driverUserId): bool
    {
        if (! $user->is_active) {
            return false;
        }

        return $user->hasRole('super-admin') || (int) $user->id === $driverUserId;
    }
}
