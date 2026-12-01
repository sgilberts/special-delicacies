<?php

/*
|--------------------------------------------------------------------------
| CRM policy
|--------------------------------------------------------------------------
|
| Phase 20. Every value here is a *policy* value that the services read at
| runtime; nothing is hardcoded in a controller or a React component. Where the
| owner decision register (docs/PHASE-20-OWNER-DECISIONS.md) is still open the
| value below is the restrictive default recorded in that register, and the
| service that would need an approved rule fails closed instead of guessing.
|
*/

return [

    /*
    | Customer categories (decision C1 — owner approved: several categories per
    | customer, and `individual` is stored explicitly rather than implied).
    | Labels are editable; slugs are the stable identifiers used by the API.
    */
    'categories' => [
        'individual' => 'Individual',
        'corporate' => 'Corporate',
        'school' => 'School',
        'event' => 'Event',
        'vip' => 'VIP',
    ],

    /*
    | Feedback (decision C2 — owner approved: authenticated customers only, for
    | internal restaurant use, never published).
    */
    'feedback' => [
        'require_authenticated_customer' => true,
        'public_publication' => false,
        'statuses' => ['pending', 'approved', 'rejected', 'hidden'],
        'default_status' => 'pending',
        'max_comment_length' => 2000,
        'min_rating' => 1,
        'max_rating' => 5,
    ],

    /*
    | Order attribution (decision C6 — unresolved; the restrictive default is no
    | phone-number matching, so a guest order is never merged into an account).
    */
    'attribution' => [
        'guest_phone_matching' => false,
    ],

    /*
    | Computed segments (decision C3 — unresolved). Only dimensions that count
    | existing records are enabled; every threshold is explicit and shown in the
    | interface. No spending or value dimension exists until C4 is approved.
    */
    'segments' => [
        [
            'key' => 'has_organisation',
            'label' => 'Has an organisation relationship',
            'description' => 'Customer holds at least 1 active organisation membership.',
            'dimension' => 'organisation_memberships',
            'threshold' => 1,
            'requires' => 'crm.view',
        ],
        [
            'key' => 'restaurant_orders',
            'label' => 'Placed a restaurant order',
            'description' => 'At least 1 restaurant order recorded against the customer account (guest orders are never matched).',
            'dimension' => 'orders',
            'threshold' => 1,
            'requires' => 'crm.view',
        ],
        [
            'key' => 'catering',
            'label' => 'Event catering customer',
            'description' => 'At least 1 catering request submitted by or for the customer.',
            'dimension' => 'catering_requests',
            'threshold' => 1,
            'requires' => 'crm.view',
        ],
        [
            'key' => 'reservations',
            'label' => 'Has booked a reservation',
            'description' => 'At least 1 reservation recorded against the customer account.',
            'dimension' => 'reservations',
            'threshold' => 1,
            'requires' => 'crm.view',
        ],
        [
            'key' => 'corporate_programmes',
            'label' => 'Corporate meal programme',
            'description' => 'At least 1 corporate weekly meal order on an organisation the customer belongs to.',
            'dimension' => 'corporate_meal_orders',
            'threshold' => 1,
            'requires' => 'crm.view',
        ],
        [
            'key' => 'school_programmes',
            'label' => 'School meal programme',
            'description' => 'At least 1 school meal order on an organisation the customer belongs to.',
            'dimension' => 'school_meal_orders',
            'threshold' => 1,
            'requires' => 'crm.view',
        ],
        [
            'key' => 'feedback_on_file',
            'label' => 'Feedback on file',
            'description' => 'At least 1 feedback record submitted by the customer.',
            'dimension' => 'feedback',
            'threshold' => 1,
            'requires' => 'crm.view',
        ],
        [
            'key' => 'loyalty_member',
            'label' => 'Loyalty member with a points balance',
            'description' => 'Loyalty account balance greater than 0 points.',
            'dimension' => 'loyalty_balance',
            'threshold' => 1,
            'requires' => 'crm.view',
        ],
    ],

    /*
    | Customer lifetime value (decision C4 — unresolved). The basis is null, so
    | the value metric is not computed at all and the interface says so rather
    | than presenting invoice value as customer value.
    */
    'customer_value' => [
        'basis' => null,
    ],
];
