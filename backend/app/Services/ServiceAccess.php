<?php

namespace App\Services;

use App\Models\User;

/**
 * Who may see each kind of booked service, and who may see its money.
 *
 * These are the permissions that already guard the individual pages, collected
 * so the dashboard and the payment notifications apply exactly the same rules.
 */
class ServiceAccess
{
    public const RESERVATIONS = 'reservations';
    public const BOOKINGS = 'bookings';
    public const BULK = 'bulk';

    public const KINDS = [self::RESERVATIONS, self::BOOKINGS, self::BULK];

    /** Record source => permissions that open it (any one). */
    public const VIEW = [
        'reservation' => ['reservations.view', 'reservations.manage'],
        'catering' => ['catering.requests.view', 'catering.orders.view'],
        'corporate' => ['corporate_orders.view', 'corporate_orders.manage', 'corporate_orders.approve'],
        'school' => ['school_orders.view', 'school_orders.manage', 'school_orders.approve'],
    ];

    /** Record source => permissions that show its amounts (any one). */
    public const MONEY = [
        'reservation' => ['reservations.financials.view'],
        'catering' => ['financials.view', 'commercial_documents.view'],
        'corporate' => ['financials.view', 'commercial_documents.view'],
        'school' => ['financials.view', 'commercial_documents.view'],
    ];

    /** @return array<int, string> the record sources of one dashboard section */
    public static function sources(string $kind): array
    {
        return $kind === self::BULK ? ['catering', 'corporate', 'school'] : ['reservation'];
    }

    public static function canView(User $user, string $source): bool
    {
        return self::any($user, self::VIEW[$source]);
    }

    public static function canViewMoney(User $user, string $source): bool
    {
        return self::canView($user, $source) && self::any($user, self::MONEY[$source]);
    }

    private static function any(User $user, array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($user->hasPermission($permission)) {
                return true;
            }
        }

        return false;
    }
}
