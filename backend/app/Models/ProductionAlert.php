<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 23 (P23.9) — a delayed-preparation alert.
 *
 * The dedupe key guarantees one alert per unchanged delay, so repeated scans
 * update the existing row instead of raising duplicates. Acknowledging an alert
 * records who reviewed it; it never changes the production schedule, the
 * promised delivery time or any commercial commitment.
 */
#[Fillable([
    'production_job_id', 'alert_type', 'dedupe_key', 'status',
    'first_raised_at', 'last_raised_at', 'acknowledged_at', 'acknowledged_by',
    'acknowledgement_note', 'resolved_at', 'metadata',
])]
class ProductionAlert extends Model
{
    public const TYPE_PREPARATION_DELAYED = 'preparation_delayed';

    public const STATUS_OPEN = 'open';
    public const STATUS_ACKNOWLEDGED = 'acknowledged';
    public const STATUS_RESOLVED = 'resolved';

    protected function casts(): array
    {
        return [
            'first_raised_at' => 'datetime',
            'last_raised_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'resolved_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(ProductionJob::class, 'production_job_id');
    }

    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    public function scopeOutstanding(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_OPEN, self::STATUS_ACKNOWLEDGED]);
    }
}
