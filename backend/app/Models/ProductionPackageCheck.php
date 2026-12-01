<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 17 (P17.6) — one recorded package verification check.
 *
 * `check_type` is one of meal, subject, quantity, label, dietary, batch. A job
 * cannot be marked packaged while a required check is missing or failed.
 */
#[Fillable(['production_job_id', 'production_job_item_id', 'check_type', 'passed', 'note', 'verified_by'])]
class ProductionPackageCheck extends Model
{
    public const CHECK_MEAL = 'meal';
    public const CHECK_SUBJECT = 'subject';
    public const CHECK_QUANTITY = 'quantity';
    public const CHECK_LABEL = 'label';
    public const CHECK_DIETARY = 'dietary';
    public const CHECK_BATCH = 'batch';

    public const TYPES = [
        self::CHECK_MEAL, self::CHECK_SUBJECT, self::CHECK_QUANTITY,
        self::CHECK_LABEL, self::CHECK_DIETARY, self::CHECK_BATCH,
    ];

    protected function casts(): array
    {
        return ['passed' => 'boolean'];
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
