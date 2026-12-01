<?php

/*
|--------------------------------------------------------------------------
| Loyalty policy
|--------------------------------------------------------------------------
|
| Phase 20. The loyalty ledger is completely separate from the customer credit
| ledger: points are never money, never a payment transaction and never an
| invoice allocation.
|
| Owner decision L2 is approved: 10 points per GHS 1.00 of eligible, verified
| receipts, changeable by authorised staff through the application. The active
| value lives in `loyalty_programme_settings`; the values below are the
| defaults used when that row is first created, never a second source of truth.
|
| Decisions L1, L3, L4, L5, L6, L7 and L8 remain open. Where a value would be
| an invented business rule the code fails closed (no award, no redemption).
|
*/

return [

    // Master switch. The programme is active because L2 is approved; an
    // administrator can switch awarding off without a deploy.
    'enabled' => env('LOYALTY_ENABLED', true),

    'currency' => 'GHS',

    'earning' => [
        // L2 approved basis: the eligible amount of a successfully verified
        // receipt — never an invoice value or an unverified order total.
        'basis' => 'verified_receipt',

        // L2 approved rate. Seeds the settings row only.
        'points_per_unit' => 10.0,

        // L3 (open) restrictive default: floor to whole points.
        'rounding' => 'floor',

        // L1 (open) restrictive default: restaurant orders only. Catering,
        // reservations, corporate and school receipts earn nothing until each
        // has an approved qualifying record.
        'scope' => ['order'],

        // L1 (open) default: the delivery fee is not eligible spend.
        'include_delivery_fee' => false,

        // L11 (open) default: points require a signed-in, attributable customer.
        'require_authenticated_customer' => true,

        'minimum_qualifying_amount' => null,
        'maximum_points_per_source' => null,
    ],

    'reversal' => [
        // L5 (open) default: a confirmed refund reverses the award
        // proportionally, as a new ledger entry — the original award is never
        // edited or deleted.
        'enabled' => true,
    ],

    'redemption' => [
        // L8 approved: no reward catalogue, so customer redemption stays off.
        // The backend rejects every redemption attempt while this is false.
        'enabled' => false,
        'max_per_transaction' => 1,
        'combine_with_vouchers' => false,
    ],

    'expiry' => [
        // L6 (open) default: points never expire.
        'months' => null,
    ],

    'adjustments' => [
        // L7 (open): manual adjustments are not exposed at all; the permission
        // exists for a future approved workflow with an independent approver.
        'enabled' => false,
        'require_independent_approval' => true,
    ],
];
