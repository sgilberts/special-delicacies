<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 14 (P14.3) — a school-wide dietary rule.
 *
 * Used for requirements that need no student record: vegetarian share,
 * preparation, packaging and labelling rules.
 */
#[Fillable(['organisation_id', 'requirement_type', 'description', 'instructions', 'is_active', 'effective_from'])]
class SchoolDietaryRequirement extends Model
{
    public const TYPE_VEGETARIAN = 'vegetarian';
    public const TYPE_RESTRICTION = 'restriction';
    public const TYPE_PREFERENCE = 'preference';
    public const TYPE_PREPARATION = 'preparation';
    public const TYPE_PACKAGING = 'packaging';
    public const TYPE_LABELLING = 'labelling';

    public const TYPES = [
        self::TYPE_VEGETARIAN,
        self::TYPE_RESTRICTION,
        self::TYPE_PREFERENCE,
        self::TYPE_PREPARATION,
        self::TYPE_PACKAGING,
        self::TYPE_LABELLING,
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'effective_from' => 'date',
        ];
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }
}
