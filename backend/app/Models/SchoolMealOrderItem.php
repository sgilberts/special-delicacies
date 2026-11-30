<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 14 (P14.5) — one meal line of a school order.
 *
 * The line snapshots the weekly-menu price and name at submission. It may be
 * allocated to a class/meal group (quantity = number of children) or to one
 * individual student. Its dietary instructions are frozen separately in
 * `school_meal_order_item_dietary_instructions` so a later school edit can never
 * rewrite what the kitchen was told.
 */
#[Fillable([
    'school_meal_order_day_id', 'weekly_menu_item_id', 'menu_item_id', 'meal_group_id', 'student_id',
    'item_name', 'meal_type', 'unit_price', 'quantity', 'line_total', 'dietary_profile', 'notes', 'position',
])]
class SchoolMealOrderItem extends Model
{
    public const DIETARY_STANDARD = 'standard';
    public const DIETARY_VEGETARIAN = 'vegetarian';
    public const DIETARY_ALLERGY_SPECIFIC = 'allergy_specific';
    public const DIETARY_CUSTOM = 'custom';

    public const DIETARY_PROFILES = [
        self::DIETARY_STANDARD, self::DIETARY_VEGETARIAN, self::DIETARY_ALLERGY_SPECIFIC, self::DIETARY_CUSTOM,
    ];

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'line_total' => 'decimal:2',
            'quantity' => 'integer',
        ];
    }

    public function day(): BelongsTo
    {
        return $this->belongsTo(SchoolMealOrderDay::class, 'school_meal_order_day_id');
    }

    public function weeklyMenuItem(): BelongsTo
    {
        return $this->belongsTo(WeeklyMenuItem::class);
    }

    public function mealGroup(): BelongsTo
    {
        return $this->belongsTo(SchoolMealGroup::class, 'meal_group_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(SchoolStudent::class, 'student_id');
    }

    public function dietaryInstructions(): HasMany
    {
        return $this->hasMany(SchoolMealOrderItemDietaryInstruction::class, 'school_meal_order_item_id')
            ->orderByRaw("case when severity = 'safety_critical' then 0 else 1 end")
            ->orderBy('id');
    }

    public function hasSafetyCriticalInstructions(): bool
    {
        return $this->dietaryInstructions->contains(
            fn (SchoolMealOrderItemDietaryInstruction $instruction) => $instruction->severity === SchoolMealOrderItemDietaryInstruction::SEVERITY_SAFETY_CRITICAL,
        );
    }
}
