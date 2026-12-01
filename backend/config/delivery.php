<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Phase 24 — delivery dispatch policy
    |--------------------------------------------------------------------------
    |
    | `driver_active_delivery_limit` is the number of deliveries a single driver
    | may hold at once (assigned, collected or in transit). The approved safe
    | default is 1: the owner has not yet confirmed a multi-drop capacity policy,
    | and silently allowing unlimited concurrent deliveries would let dispatch
    | over-commit a driver. Change it only once the owner approves a policy.
    |
    */
    'driver_active_delivery_limit' => (int) env('DELIVERY_DRIVER_ACTIVE_DELIVERY_LIMIT', 1),

    /*
    | Proof of delivery. Only recipient confirmation is approved for now.
    | Photographs, signatures and one-time codes stay disabled until the owner
    | approves them (see docs/PHASE-24-OWNER-DECISIONS.md).
    */
    'approved_proof_methods' => ['recipient_confirmation'],
];
