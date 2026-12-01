<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 27 — management acknowledgement of an operational anomaly indicator.
 *
 * An acknowledgement records that a human reviewed an indicator. It never
 * changes the underlying operational record and never asserts wrongdoing.
 */
#[Fillable([
    'anomaly_key',
    'module',
    'severity',
    'acknowledged_by',
    'note',
    'acknowledged_at',
])]
class IntelligenceAnomalyAcknowledgement extends Model
{
    protected function casts(): array
    {
        return [
            'acknowledged_at' => 'datetime',
        ];
    }

    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }
}
