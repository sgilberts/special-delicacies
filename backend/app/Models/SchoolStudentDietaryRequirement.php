<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 14 (P14.3) — an individual student dietary or allergy record.
 *
 * Allergy is structurally distinct from preference: a dedicated
 * `restriction_type` plus `severity`, never a boolean or a free note. A
 * `safety_critical` record is an allergy warning; `advisory` is a preference.
 * The application never asserts that a meal is allergy-safe.
 */
#[Fillable([
    'organisation_id', 'student_id', 'restriction_type', 'allergen',
    'ingredients_to_avoid', 'preparation_instructions', 'packaging_instructions',
    'cross_contact_instructions', 'severity', 'notes', 'is_active',
])]
class SchoolStudentDietaryRequirement extends Model
{
    public const TYPE_ALLERGY = 'allergy';
    public const TYPE_INTOLERANCE = 'intolerance';
    public const TYPE_PREFERENCE = 'preference';
    public const TYPE_RELIGIOUS = 'religious';
    public const TYPE_MEDICAL = 'medical';

    public const RESTRICTION_TYPES = [
        self::TYPE_ALLERGY,
        self::TYPE_INTOLERANCE,
        self::TYPE_PREFERENCE,
        self::TYPE_RELIGIOUS,
        self::TYPE_MEDICAL,
    ];

    public const SEVERITY_SAFETY_CRITICAL = 'safety_critical';
    public const SEVERITY_ADVISORY = 'advisory';

    public const SEVERITIES = [self::SEVERITY_SAFETY_CRITICAL, self::SEVERITY_ADVISORY];

    /** Controlled allergen vocabulary; `other` requires the notes field. */
    public const ALLERGENS = [
        'peanuts', 'tree_nuts', 'milk', 'eggs', 'fish', 'shellfish',
        'wheat_gluten', 'soy', 'sesame', 'other',
    ];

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

    public function student(): BelongsTo
    {
        return $this->belongsTo(SchoolStudent::class, 'student_id');
    }
}
