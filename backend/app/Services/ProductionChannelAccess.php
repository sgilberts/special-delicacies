<?php

namespace App\Services;

use App\Models\ProductionJob;
use App\Models\User;

/**
 * Phase 17 (P17.12) — real-time channel authorization.
 *
 * The private broadcast channels call exactly these checks, so the rules can be
 * verified directly instead of only through the WebSocket handshake. They mirror
 * the API route permissions: a kitchen worker receives no school financial
 * record, a delivery worker receives no dietary or customer detail, and a
 * customer never subscribes to an operational channel.
 */
class ProductionChannelAccess
{
    public function kitchen(User $user): bool
    {
        // `production.view` alone is a read-only queue permission that delivery
        // staff also hold; it must never grant the kitchen channel, whose
        // payloads and follow-up reads cover school and organisation work.
        return $user->is_active && (
            $user->hasRole('super-admin')
            || $user->hasPermission('production.update_status')
            || $user->hasPermission('production.manage')
            || $user->hasPermission('production.view_dietary_warnings')
            || $user->hasPermission('production.packaging.view')
            || $user->hasPermission('orders.prepare')
            || $user->hasPermission('orders.ready')
        );
    }

    public function packaging(User $user): bool
    {
        return $user->is_active && (
            $user->hasRole('super-admin')
            || $user->hasPermission('production.packaging.view')
            || $user->hasPermission('production.packaging.manage')
            || $user->hasPermission('production.labels.generate')
        );
    }

    public function dispatch(User $user): bool
    {
        return $user->is_active && (
            $user->hasRole('super-admin')
            || $user->hasPermission('delivery.dispatch.view')
            || $user->hasPermission('delivery.dispatch.assign')
            || $user->hasPermission('delivery.orders.dispatch')
        );
    }

    /**
     * Phase 23: a station-scoped kitchen channel. The subscriber needs kitchen
     * access and either supervisor scope or an explicit station membership.
     */
    public function station(User $user, int $stationId): bool
    {
        if (! $this->kitchen($user)) {
            return false;
        }

        if ($user->hasRole('super-admin')
            || $user->hasPermission('production.view_all')
            || $user->hasPermission('kitchen.stations.manage')) {
            return true;
        }

        return \App\Models\KitchenStation::query()
            ->whereKey($stationId)
            ->whereHas('staff', fn ($query) => $query->where('users.id', $user->id))
            ->exists();
    }

    public function job(User $user, ProductionJob $job): bool
    {
        if (! $user->is_active) {
            return false;
        }

        if ($user->hasRole('super-admin') || $user->hasPermission('production.view_all')) {
            return true;
        }

        $sourceAllowed = match ($job->source_type) {
            ProductionJob::SOURCE_ORDER => $user->hasPermission('orders.prepare')
                || $user->hasPermission('orders.ready')
                || $user->hasPermission('orders.status.update'),
            ProductionJob::SOURCE_CATERING => $user->hasPermission('catering.production.view')
                || $user->hasPermission('catering.fulfilment.manage'),
            ProductionJob::SOURCE_CORPORATE => $user->hasPermission('corporate_orders.view'),
            ProductionJob::SOURCE_SCHOOL => $user->hasPermission('school_orders.production.view'),
            default => false,
        };

        return $sourceAllowed
            || ($job->fulfilment_method === ProductionJob::FULFILMENT_DELIVERY
                && $user->hasPermission('delivery.dispatch.view'));
    }
}
