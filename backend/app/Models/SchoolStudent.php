<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 14 (P14.3) — an individual student record, deliberately minimal.
 *
 * A student is not a customer: no login, no identity, no password, no email.
 * The record holds the school's own reference and a display label (initials or
 * first name + class), never a full legal name by default. Date of birth,
 * gender, address, guardian contact, photographs and national ID are not
 * collected (design §4).
 */
#[Fillable(['organisation_id', 'meal_group_id', 'school_reference', 'display_label', 'grade_level', 'is_active'])]
class SchoolStudent extends Model
{
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function mealGroup(): BelongsTo
    {
        return $this->belongsTo(SchoolMealGroup::class, 'meal_group_id');
    }

    public function dietaryRequirements(): HasMany
    {
        return $this->hasMany(SchoolStudentDietaryRequirement::class, 'student_id');
    }
}
