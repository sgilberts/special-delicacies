<?php

namespace App\Services;

use App\Models\WeeklyMenu;
use App\Models\WeeklyMenuItem;

/** Phase 13/14 — safe presentation of weekly menus for staff, corporate and school customers. */
class WeeklyMenuPresenter
{
    /**
     * @return array<string, mixed>
     */
    public function present(WeeklyMenu $menu, string $audience): array
    {
        $menu->loadMissing(['items.category', 'organisations:id,name,reference']);

        return [
            'id' => $menu->id,
            'reference' => $menu->reference,
            'title' => $menu->title,
            'programme' => $menu->programme,
            'week_start' => $menu->week_start?->toDateString(),
            'week_end' => $menu->week_end?->toDateString(),
            'service_dates' => $menu->serviceDateList(),
            'status' => $menu->status,
            'visibility' => $menu->visibility,
            'order_cutoff_at' => $menu->order_cutoff_at?->toIso8601String(),
            'cutoff_passed' => $menu->cutoffPassed(),
            'notes' => $menu->notes,
            'publication_notes' => $audience === 'staff' ? $menu->publication_notes : $menu->publication_notes,
            'published_at' => $menu->published_at?->toIso8601String(),
            'organisations' => $audience === 'staff'
                ? $menu->organisations->map(fn ($organisation) => ['id' => $organisation->id, 'name' => $organisation->name])->values()->all()
                : [],
            'items' => $menu->items->map(fn (WeeklyMenuItem $item) => [
                'id' => $item->id,
                'menu_item_id' => $item->menu_item_id,
                'category_id' => $item->category_id,
                'category' => $item->category?->name,
                'name' => $item->name,
                'description' => $item->description,
                'ingredients' => $item->ingredients,
                'image_path' => $item->image_path,
                'unit_price' => (string) $item->unit_price,
                'is_enabled' => (bool) $item->is_enabled,
                'capacity' => $item->capacity,
                'dietary_tags' => array_values($item->dietary_tags ?? []),
                'available_days' => array_map('intval', $item->available_days ?? []),
                'position' => $item->position,
            ])->values()->all(),
        ];
    }
}
