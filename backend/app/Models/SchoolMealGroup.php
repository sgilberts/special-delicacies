<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 14 (P14.3) — a class, grade or other meal grouping.
 *
 * A group carries a headcount and an optional dietary summary, so a school can
 * describe its requirements without recording named children at all.
 */
#[Fillable(['organisation_id', 'label', 'grade_level', 'headcount', 'dietary_summary', 'is_active'])]
class SchoolMealGroup extends Model
{
    protected function casts(): array
    {
        return [
            'headcount' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function students(): HasMany
    {
        return $this->hasMany(SchoolStudent::class, 'meal_group_id');
    }
}
