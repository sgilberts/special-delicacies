<?php

/*
|--------------------------------------------------------------------------
| Marketing, voucher and campaign policy
|--------------------------------------------------------------------------
|
| Phase 20. Marketing consent is separate from the transactional notification
| preferences in `notification_preferences`: receiving an order confirmation is
| never consent to marketing.
|
*/

return [

    'consent' => [
        // M1 (open) default: explicit opt-in per channel, append-only events,
        // absence of an event means no consent.
        'model' => 'explicit_opt_in',

        // M2 (open) default: email only. SMS delivery is unavailable in this
        // environment, so SMS marketing stays disabled rather than recorded as
        // "sent".
        'channels' => ['email'],

        // M6 (open) default: only a verified channel may receive marketing.
        'require_verified_channel' => true,

        'sources' => ['portal', 'staff', 'import', 'form'],
    ],

    'vouchers' => [
        // V3 owner approved: a redemption is recorded, and `orders.total` and
        // the amount charged by the payment gateway are never changed.
        'apply_to_order_total' => false,

        // V1 (open) default: fixed amount only. Percentage vouchers are
        // rejected by validation until a maximum-discount rule is approved.
        'allowed_discount_types' => ['fixed'],

        // V2 (open) default: no stacking — one voucher per order.
        'allow_stacking' => false,

        // V4 (open) default: targeted issuance to named customers only, no
        // public codes.
        'default_eligibility' => 'specific_customers',

        // V6 (open) default: restaurant orders only.
        'default_service_scope' => 'order',

        // V5 (open) default: a total usage limit is mandatory, and one
        // redemption per customer unless the voucher says otherwise.
        'default_usage_limit_per_customer' => 1,
    ],

    'campaigns' => [
        // M3/M4 (open): drafting is available, sending is not. The backend
        // rejects every send attempt while this is false, so no live marketing
        // message can be produced during implementation or testing.
        'sending_enabled' => false,

        'require_independent_sender' => true,

        // M5 (open) default: only these outcomes may be reported.
        'recipient_statuses' => ['queued', 'sent', 'failed', 'skipped_no_consent', 'skipped_invalid_channel'],
    ],

    'promotions' => [
        // V7 (open) default: no promotion appears on the public website.
        'public_visible' => false,
    ],

    // R1–R4 (open): no referral programme.
    'referrals' => ['enabled' => false],

    // B1–B3 (open): no birthday/anniversary collection or offer.
    'important_dates' => ['enabled' => false],
];
