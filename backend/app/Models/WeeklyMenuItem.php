<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'weekly_menu_id', 'menu_item_id', 'category_id', 'name', 'description', 'ingredients', 'image_path',
    'unit_price', 'is_enabled', 'capacity', 'dietary_tags', 'available_days', 'position',
])]
class WeeklyMenuItem extends Model
{
    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'is_enabled' => 'boolean',
            'capacity' => 'integer',
            'dietary_tags' => 'array',
            'available_days' => 'array',
        ];
    }

    public function weeklyMenu(): BelongsTo
    {
        return $this->belongsTo(WeeklyMenu::class);
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(MenuCategory::class, 'category_id');
    }

    /** Whether the item is served on the given ISO weekday (1 = Monday … 7 = Sunday). */
    public function isAvailableOn(int $isoWeekday): bool
    {
        $days = $this->available_days;

        // No configured days means every day of the service week is allowed.
        if (! is_array($days) || $days === []) {
            return true;
        }

        return in_array($isoWeekday, array_map('intval', $days), true);
    }
}
