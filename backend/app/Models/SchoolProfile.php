<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 14 — operational profile of a school organisation.
 *
 * A school is an `Organisation` with `type = 'school'`; this row carries only
 * the data that is school-specific. It holds no student information: student
 * and dietary records are separate, deliberately minimal tables (P14.3).
 */
#[Fillable([
    'organisation_id', 'registration_reference', 'student_population',
    'meal_coordinator_name', 'meal_coordinator_email', 'meal_coordinator_phone',
    'meal_service_notes', 'packaging_instructions', 'operational_preferences',
])]
class SchoolProfile extends Model
{
    protected function casts(): array
    {
        return [
            'student_population' => 'integer',
            'operational_preferences' => 'array',
        ];
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }
}
