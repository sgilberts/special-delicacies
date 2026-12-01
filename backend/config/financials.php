<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Customer credit-limit enforcement
    |--------------------------------------------------------------------------
    |
    | Recording a credit limit is safe: it stores an approved ceiling and
    | reports exposure. *Enforcing* that ceiling changes what the application
    | allows, so it stays off until the owner approves the policy
    | (docs/PHASE-25-OWNER-DECISIONS.md, D25-06). Turning it on is a deliberate
    | configuration change, never a side effect of creating a limit.
    |
    */

    'credit_limit_enforcement' => filter_var(
        env('FINANCIAL_CREDIT_LIMIT_ENFORCEMENT', false),
        FILTER_VALIDATE_BOOLEAN
    ),

    /*
    |--------------------------------------------------------------------------
    | Ageing buckets (days past the invoice due date)
    |--------------------------------------------------------------------------
    |
    | Fixed reporting definitions, not policy. An invoice without a due date is
    | always "current" and is never classified as overdue.
    |
    */

    'ageing_buckets' => [
        ['key' => 'current', 'label' => 'Current', 'from' => null, 'to' => 0],
        ['key' => 'days_1_30', 'label' => '1–30 days overdue', 'from' => 1, 'to' => 30],
        ['key' => 'days_31_60', 'label' => '31–60 days overdue', 'from' => 31, 'to' => 60],
        ['key' => 'days_61_90', 'label' => '61–90 days overdue', 'from' => 61, 'to' => 90],
        ['key' => 'over_90', 'label' => 'Over 90 days overdue', 'from' => 91, 'to' => null],
    ],

];
