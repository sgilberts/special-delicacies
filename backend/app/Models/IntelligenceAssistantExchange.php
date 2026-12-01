<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 27 — one management-assistant exchange.
 *
 * The question is truncated and the response stores only verified figures and
 * source references. Prompt content is never treated as instructions and is
 * not retained beyond the audit needs of the feature.
 */
#[Fillable([
    'reference',
    'user_id',
    'question',
    'tool',
    'status',
    'parameters',
    'sources',
    'response',
    'provider',
    'duration_ms',
])]
class IntelligenceAssistantExchange extends Model
{
    public const STATUS_ANSWERED = 'answered';
    public const STATUS_INSUFFICIENT = 'insufficient_data';
    public const STATUS_DENIED = 'denied';
    public const STATUS_UNSUPPORTED = 'unsupported';
    public const STATUS_PROVIDER_UNAVAILABLE = 'provider_unavailable';

    public const STATUSES = [
        self::STATUS_ANSWERED,
        self::STATUS_INSUFFICIENT,
        self::STATUS_DENIED,
        self::STATUS_UNSUPPORTED,
        self::STATUS_PROVIDER_UNAVAILABLE,
    ];

    protected function casts(): array
    {
        return [
            'parameters' => 'array',
            'sources' => 'array',
            'response' => 'array',
            'duration_ms' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
