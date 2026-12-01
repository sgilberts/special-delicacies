<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 17 (P17.5) — the dietary and allergen snapshot frozen onto a production
 * job at generation time.
 *
 * Rows are copied from the accepted order's own snapshot and are never rewritten
 * by a later customer, student, school or menu edit. A post-acceptance change
 * adds a new row with `requires_review = true`; the job is held until an
 * authorised decision is recorded. A missing row means "nothing was recorded",
 * never "safe".
 */
#[Fillable([
    'production_job_id', 'production_job_item_id', 'source_type', 'source_id', 'subject_label',
    'restriction_type', 'allergen', 'severity', 'ingredients_to_avoid', 'preparation_instructions',
    'packaging_instructions', 'cross_contact_instructions', 'notes', 'requires_review',
    'acknowledged_at', 'acknowledged_by',
])]
class ProductionJobDietaryWarning extends Model
{
    public const SEVERITY_SAFETY_CRITICAL = 'safety_critical';
    public const SEVERITY_ADVISORY = 'advisory';

    protected function casts(): array
    {
        return [
            'requires_review' => 'boolean',
            'acknowledged_at' => 'datetime',
        ];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(ProductionJob::class, 'production_job_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(ProductionJobItem::class, 'production_job_item_id');
    }

    public function isSafetyCritical(): bool
    {
        return $this->severity === self::SEVERITY_SAFETY_CRITICAL;
    }
}
