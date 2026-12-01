<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 27 — a stored forecast run.
 *
 * The run records what was calculated, with which method and over which
 * sources, so the interface can explain a forecast and a later run can be
 * compared with it. It never stores a transaction or an inventory balance.
 */
#[Fillable([
    'reference',
    'domain',
    'method',
    'horizon_days',
    'generated_by',
    'parameters',
    'summary',
    'warnings',
    'accuracy',
    'data_freshness',
])]
class IntelligenceForecastRun extends Model
{
    public const DOMAIN_INGREDIENT = 'ingredient';
    public const DOMAIN_PRODUCTION = 'production';
    public const DOMAIN_PURCHASING = 'purchasing';
    public const DOMAIN_EVENT = 'event';

    public const DOMAINS = [
        self::DOMAIN_INGREDIENT,
        self::DOMAIN_PRODUCTION,
        self::DOMAIN_PURCHASING,
        self::DOMAIN_EVENT,
    ];

    protected function casts(): array
    {
        return [
            'horizon_days' => 'integer',
            'parameters' => 'array',
            'summary' => 'array',
            'warnings' => 'array',
            'accuracy' => 'array',
            'data_freshness' => 'array',
        ];
    }

    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }
}
