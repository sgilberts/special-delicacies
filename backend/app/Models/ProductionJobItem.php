<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 17 — one frozen production line inside a production job.
 *
 * The line copies the accepted order's item name and quantity at generation
 * time. It carries no price: production quantities are operational, never
 * financial.
 */
#[Fillable([
    'production_job_id', 'source_item_type', 'source_item_id', 'position', 'item_name', 'meal_type',
    'quantity', 'student_label', 'meal_group_label', 'dietary_profile', 'notes', 'packaging_required',
    'packaged_at', 'packaged_by', 'package_verified_at', 'package_verified_by', 'label_code',
    'label_issued_at', 'label_issue_count',
])]
class ProductionJobItem extends Model
{
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'packaging_required' => 'boolean',
            'packaged_at' => 'datetime',
            'package_verified_at' => 'datetime',
            'label_issued_at' => 'datetime',
            'label_issue_count' => 'integer',
        ];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(ProductionJob::class, 'production_job_id');
    }

    public function warnings(): HasMany
    {
        return $this->hasMany(ProductionJobDietaryWarning::class);
    }

    public function isVerified(): bool
    {
        return $this->package_verified_at !== null;
    }
}
