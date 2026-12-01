<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 14 (P14.5) — the dietary snapshot frozen onto a school order line.
 *
 * Rows are written once at submission and never rewritten by a later school
 * edit. `safety_critical` is an allergy/medical warning; `advisory` is a
 * preference. The kitchen surface renders the two separately and never merges
 * a safety-critical instruction into a plain aggregate quantity.
 */
#[Fillable([
    'school_meal_order_item_id', 'source_type', 'source_id', 'student_id', 'subject_label',
    'restriction_type', 'allergen', 'severity', 'ingredients_to_avoid',
    'preparation_instructions', 'packaging_instructions', 'cross_contact_instructions', 'notes',
])]
class SchoolMealOrderItemDietaryInstruction extends Model
{
    public const SOURCE_SCHOOL = 'school';
    public const SOURCE_GROUP = 'group';
    public const SOURCE_STUDENT = 'student';

    public const SEVERITY_SAFETY_CRITICAL = 'safety_critical';
    public const SEVERITY_ADVISORY = 'advisory';

    public function item(): BelongsTo
    {
        return $this->belongsTo(SchoolMealOrderItem::class, 'school_meal_order_item_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(SchoolStudent::class, 'student_id');
    }
}
