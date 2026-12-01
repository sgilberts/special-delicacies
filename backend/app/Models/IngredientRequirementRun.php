<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 22 — one read-only ingredient requirement calculation.
 *
 * The run stores the exact recipe versions its source lines used, so a later
 * recipe change cannot restate a past requirement.
 */
#[Fillable([
    'reference',
    'requested_by',
    'window_from',
    'window_to',
    'summary',
    'unresolved',
    'excluded',
])]
class IngredientRequirementRun extends Model
{
    protected function casts(): array
    {
        return [
            'window_from' => 'datetime',
            'window_to' => 'datetime',
            'summary' => 'array',
            'unresolved' => 'array',
            'excluded' => 'array',
        ];
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(IngredientRequirementLine::class, 'requirement_run_id')->orderBy('stock_item_id');
    }
}
