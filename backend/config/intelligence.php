<?php

/**
 * Phase 27 — business intelligence configuration.
 *
 * The assistant is deterministic and local by default. No external AI provider
 * is enabled unless the owner explicitly approves one; see
 * docs/PHASE-27-OWNER-DECISIONS.md. Nothing here contains a credential.
 */
return [
    'forecast' => [
        // Daily observations used to build a forecast. Long enough to cover a
        // weekday cycle several times, short enough to stay relevant.
        'history_days' => (int) env('INTELLIGENCE_FORECAST_HISTORY_DAYS', 90),
        'default_horizon_days' => (int) env('INTELLIGENCE_FORECAST_HORIZON_DAYS', 14),
        'max_horizon_days' => 56,
        // Below this many daily observations a statistical forecast is refused
        // and reported as insufficient rather than guessed.
        'min_points' => 14,
        // Reliability thresholds are documented in
        // docs/PHASE-27-FORECASTING-METHODS.md and never presented as a
        // statistical probability.
        'reliability' => [
            'moderate_min_points' => 28,
            'high_mae_ratio' => 0.25,
            'moderate_mae_ratio' => 0.50,
        ],
        'backtest' => [
            'horizon_days' => 7,
            'folds' => 3,
        ],
    ],

    'anomaly' => [
        'window_days' => 7,
        'baseline_days' => 28,
        'z_threshold' => 2.0,
        'ratio_threshold' => 1.75,
        // Rules never accuse anyone. Severity is an indication for review.
        'min_baseline_total' => 5,
    ],

    'assistant' => [
        // "local" is the only supported provider. The value is recorded with
        // every exchange so a future approved provider can be distinguished.
        'provider' => env('INTELLIGENCE_AI_PROVIDER', 'local'),
        'external_enabled' => (bool) env('INTELLIGENCE_AI_EXTERNAL_ENABLED', false),
        'max_question_length' => 500,
        'history_limit' => 50,
        'max_range_days' => 366,
        'throttle_per_minute' => 20,
    ],

    'freshness' => [
        // A source older than this is flagged as stale in the interface.
        'stale_after_hours' => 48,
    ],
];
