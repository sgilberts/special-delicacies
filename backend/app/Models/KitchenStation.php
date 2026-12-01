<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 23 (P23.3) — a restaurant-configured kitchen preparation station.
 *
 * Stations are configured, never seeded: the application does not assume that a
 * menu category is a station. A station groups work for the kitchen display and
 * carries an explicit, auditable menu-category mapping plus an explicit staff
 * membership list.
 */
#[Fillable(['name', 'code', 'description', 'display_order', 'is_active', 'created_by'])]
class KitchenStation extends Model
{
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'display_order' => 'integer',
        ];
    }

    public function menuCategories(): BelongsToMany
    {
        return $this->belongsToMany(MenuCategory::class, 'kitchen_station_menu_category', 'kitchen_station_id', 'menu_category_id');
    }

    public function staff(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'kitchen_station_user', 'kitchen_station_id', 'user_id');
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(ProductionJob::class, 'kitchen_station_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('display_order')->orderBy('name');
    }
}
