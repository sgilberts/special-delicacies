<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 23 (P23.5) — one originating commitment inside a batch.
 *
 * The allocation row is the traceability link: the batch never replaces the
 * production job or its order item, and the allocated quantity is recorded
 * separately from the source line's own quantity.
 */
#[Fillable(['production_batch_id', 'production_job_id', 'production_job_item_id', 'allocated_quantity'])]
class ProductionBatchJob extends Model
{
    protected function casts(): array
    {
        return ['allocated_quantity' => 'decimal:3'];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProductionBatch::class, 'production_batch_id');
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(ProductionJob::class, 'production_job_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(ProductionJobItem::class, 'production_job_item_id');
    }
}
