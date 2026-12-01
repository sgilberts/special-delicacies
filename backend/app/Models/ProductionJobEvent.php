<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 17 (P17.13) — append-only production and dispatch audit trail.
 *
 * Rows are never updated or deleted by the application. They record who did
 * what, when, and why, including the previous and new status.
 */
#[Fillable([
    'production_job_id', 'event_type', 'previous_status', 'new_status', 'actor_type', 'actor_id',
    'actor_label', 'note', 'metadata',
])]
class ProductionJobEvent extends Model
{
    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(ProductionJob::class, 'production_job_id');
    }
}
