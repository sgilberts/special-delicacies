<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| Here you may register all of the event broadcasting channels that your
| application supports. The given channel authorization callbacks are
| used to check if an authenticated user can listen to the channel.
|
*/

// Register broadcasting auth routes with Sanctum API prefix
Broadcast::routes(['prefix' => 'api/v1', 'middleware' => ['auth:sanctum']]);

// User-specific private channel
Broadcast::channel('App.Models.User.{id}', function (User $user, $id) {
    if (! $user->is_active) {
        return false;
    }

    return (string) $user->id === (string) $id;
});

// Order Oversight channel: any staff member allowed to view orders.
Broadcast::channel('orders.admin', function (User $user) {
    if (! $user->is_active) {
        return false;
    }

    return $user->hasRole('super-admin')
        || $user->hasPermission('orders.view')
        || $user->hasPermission('orders.status.update');
});

// Waiter operational channel: waiters and Super Admin only
Broadcast::channel('orders.waiter', function (User $user) {
    if (! $user->is_active) {
        return false;
    }

    return $user->hasRole('waiter-waitress')
        || $user->hasRole('super-admin')
        || $user->hasPermission('orders.confirm')
        || $user->hasPermission('orders.deliver');
});

// Kitchen operational channel: kitchen staff and Super Admin only
Broadcast::channel('orders.kitchen', function (User $user) {
    if (! $user->is_active) {
        return false;
    }

    return $user->hasRole('kitchen-staff')
        || $user->hasRole('super-admin')
        || $user->hasPermission('orders.prepare')
        || $user->hasPermission('orders.ready');
});

// Order-specific channel with strict operational authorization
Broadcast::channel('orders.{orderId}', function (User $user, int $orderId) {
    if (! $user->is_active) {
        return false;
    }

    $order = \App\Models\Order::find($orderId);
    if (! $order) {
        return false;
    }

    // Super Admin has full operational visibility
    if ($user->hasRole('super-admin')) {
        return true;
    }

    // Waiters can only track active dine-in orders or orders assigned to them
    if ($user->hasRole('waiter-waitress') || $user->hasPermission('orders.deliver')) {
        return $order->order_type === \App\Models\Order::TYPE_DINE_IN && (
            in_array($order->status, [
                \App\Models\Order::STATUS_PENDING,
                \App\Models\Order::STATUS_CONFIRMED,
                \App\Models\Order::STATUS_PREPARING,
                \App\Models\Order::STATUS_READY,
                \App\Models\Order::STATUS_DELIVERED,
            ], true) || (int) $order->waiter_id === (int) $user->id
        );
    }

    // Kitchen staff can only track orders in active kitchen preparation workflow
    if ($user->hasRole('kitchen-staff') || $user->hasPermission('orders.prepare')) {
        return in_array($order->status, [
            \App\Models\Order::STATUS_CONFIRMED,
            \App\Models\Order::STATUS_PREPARING,
            \App\Models\Order::STATUS_READY,
        ], true) || (int) $order->kitchen_staff_id === (int) $user->id;
    }

    // Delivery staff can only track delivery orders assigned to them or unassigned ready orders
    if ($user->hasRole('delivery-staff') || $user->hasPermission('delivery.orders.view')) {
        if ($order->order_type !== \App\Models\Order::TYPE_DELIVERY) {
            return false;
        }
        return (int) $order->delivery_staff_id === (int) $user->id
            || (! $order->delivery_staff_id && in_array($order->status, [
                \App\Models\Order::STATUS_READY,
            ], true));
    }

    return false;
});

// Broadcast monitoring channel for Reverb admin dashboard
Broadcast::channel('reverb.monitor', function (User $user) {
    return $user->is_active && ($user->hasRole('super-admin') || $user->hasPermission('reverb.monitor'));
});

Broadcast::channel('financials', function (User $user) {
    return $user->is_active && $user->hasPermission('financials.view');
});

// Customer-scoped financial channel. Only the signed-in customer may listen to
// their own document and wallet updates; staff use the `financials` channel and
// an anonymous visitor is never authorised.
Broadcast::channel('customer.{id}', function ($user, int $id) {
    return $user instanceof \App\Models\Customer
        && $user->is_active
        && (int) $user->id === $id;
});

Broadcast::channel('orders', function (User $user) {
    return $user->is_active && $user->hasPermission('orders.view');
});

Broadcast::channel('chat.staff.{userId}', function (User $user, int $userId) {
    return $user->is_active && (int) $user->id === $userId
        && ($user->hasPermission('chat.receive') || $user->hasPermission('chat.view_assigned') || $user->hasPermission('chat.view_all'));
});

Broadcast::channel('chat.conversation.{conversationId}', function (User $user, int $conversationId) {
    if (! $user->is_active || ! ($user->hasPermission('chat.view_assigned') || $user->hasPermission('chat.view_all'))) return false;
    $conversation = \App\Models\ChatConversation::find($conversationId);
    return $conversation && ($user->hasPermission('chat.view_all') || (int) $conversation->assigned_to === (int) $user->id);
});

// Phase 17: production operational channels. Authorisation mirrors the route
// permissions through ProductionChannelAccess, so a kitchen worker receives no
// school financial record and a delivery worker receives no dietary detail.
Broadcast::channel('production.kitchen', fn (User $user) => app(\App\Services\ProductionChannelAccess::class)->kitchen($user));

Broadcast::channel('production.packaging', fn (User $user) => app(\App\Services\ProductionChannelAccess::class)->packaging($user));

Broadcast::channel('production.dispatch', fn (User $user) => app(\App\Services\ProductionChannelAccess::class)->dispatch($user));

Broadcast::channel('production.job.{jobId}', function (User $user, int $jobId) {
    $job = \App\Models\ProductionJob::find($jobId);

    return $job !== null && app(\App\Services\ProductionChannelAccess::class)->job($user, $job);
});

// Phase 21: inventory and procurement operational channels. Both are private
// and authorised by the same permissions that guard their API routes, so stock
// or purchasing detail never reaches an unentitled subscriber.
Broadcast::channel('inventory.operations', function (User $user) {
    return $user->is_active && $user->hasAnyPermission([
        'inventory.view',
        'inventory.view_movements',
        'inventory.view_reports',
    ]);
});

Broadcast::channel('procurement.operations', function (User $user) {
    return $user->is_active && $user->hasAnyPermission([
        'procurement.view',
        'procurement.view_reports',
        'suppliers.view',
    ]);
});

// Phase 23: kitchen display operational channel. Authorisation mirrors the KDS
// API permissions and reuses the Phase 17 kitchen channel check.
Broadcast::channel('kitchen.operations', fn (User $user) => app(\App\Services\ProductionChannelAccess::class)->kitchen($user));

// Phase 23: a single station's private queue channel. Supervisors and the
// station's own rostered staff only.
Broadcast::channel('kitchen.station.{stationId}', function (User $user, int $stationId) {
    return app(\App\Services\ProductionChannelAccess::class)->station($user, $stationId);
});

// Delivery operational channel: delivery staff and Super Admin only
Broadcast::channel('orders.delivery', function (User $user) {
    if (! $user->is_active) {
        return false;
    }

    return $user->hasRole('delivery-staff')
        || $user->hasRole('super-admin')
        || $user->hasPermission('delivery.orders.view')
        || $user->hasPermission('delivery.orders.dispatch');
});

// Phase 24: the dispatch board's private operational channel. Only staff who
// already hold delivery dispatch, delivery operations or fleet visibility.
Broadcast::channel('delivery.operations', function (User $user) {
    return app(\App\Services\Delivery\DeliveryChannelAccess::class)->operations($user);
});

// Phase 24: a driver's own delivery channel. The signed-in driver only, plus
// Super Admin. A driver can never subscribe to another driver's channel.
Broadcast::channel('delivery.driver.{userId}', function (User $user, int $userId) {
    return app(\App\Services\Delivery\DeliveryChannelAccess::class)->driver($user, $userId);
});

// Notification centres. Each recipient has a private channel of their own: the
// signed-in staff member or customer, and nobody else. Only an identifier and an
// unread count are broadcast on it.
Broadcast::channel('staff.notifications.{userId}', function (User $user, int $userId) {
    return $user->is_active && (int) $user->id === $userId;
});

Broadcast::channel('customer.notifications.{customerId}', function ($user, int $customerId) {
    return $user instanceof \App\Models\Customer
        && $user->is_active
        && (int) $user->id === $customerId;
});

// Customer account synchronisation. A signed-in customer may only subscribe to
// their own account channel; the payload carries a resource name, never figures.
Broadcast::channel('customer.account.{customerId}', function ($user, int $customerId) {
    return $user instanceof \App\Models\Customer
        && $user->is_active
        && (int) $user->id === $customerId;
});

// Staff customer and staff-account lists. The permission that opens the page is
// the one that opens the channel, and only a record id is broadcast.
Broadcast::channel('profiles.customers', fn ($user) => $user instanceof User
    && $user->is_active
    && ($user->hasRole('super-admin') || $user->hasPermission('customers.view')));
Broadcast::channel('profiles.staff', fn ($user) => $user instanceof User
    && $user->is_active
    && ($user->hasRole('super-admin') || $user->hasPermission('staff.view')));

// Login-security channels. Only the account the channel names may subscribe, so
// a device list, session list or alert never reaches another account. The
// payload carries a resource name and a record id — never an IP or a location.
Broadcast::channel('customer.security.{customerId}', function ($user, int $customerId) {
    return $user instanceof \App\Models\Customer
        && $user->is_active
        && (int) $user->id === $customerId;
});

Broadcast::channel('staff.security.{userId}', function (User $user, int $userId) {
    return $user->is_active && (int) $user->id === $userId;
});
