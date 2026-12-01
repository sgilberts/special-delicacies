<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 21 — a stockable item.
 *
 * A menu item is never assumed to be a stock item; `menu_item_id` is an optional
 * informational reference only (Phase 22 defines recipe relationships).
 */
#[Fillable([
    'sku',
    'name',
    'description',
    'stock_category_id',
    'base_unit_id',
    'tracks_batches',
    'tracks_expiry',
    'minimum_stock_quantity',
    'menu_item_id',
    'notes',
    'is_active',
    'created_by',
])]
class StockItem extends Model
{
    protected function casts(): array
    {
        return [
            'tracks_batches' => 'boolean',
            'tracks_expiry' => 'boolean',
            'is_active' => 'boolean',
            'minimum_stock_quantity' => 'decimal:3',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(StockCategory::class, 'stock_category_id');
    }

    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(StockUnit::class, 'base_unit_id');
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class, 'menu_item_id');
    }

    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(StockLocation::class, 'stock_item_location')
            ->withPivot(['minimum_stock_quantity', 'is_active'])
            ->withTimestamps();
    }

    public function locationSettings(): HasMany
    {
        return $this->hasMany(StockItemLocation::class);
    }

    public function conversions(): HasMany
    {
        return $this->hasMany(StockUnitConversion::class);
    }

    public function batches(): HasMany
    {
        return $this->hasMany(StockBatch::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function balances(): HasMany
    {
        return $this->hasMany(StockBalance::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function isEligibleAt(int $locationId): bool
    {
        return $this->locationSettings()
            ->where('stock_location_id', $locationId)
            ->where('is_active', true)
            ->exists();
    }

    public function minimumAt(?int $locationId): ?string
    {
        if ($locationId !== null) {
            $setting = $this->locationSettings()->where('stock_location_id', $locationId)->first();
            if ($setting && $setting->minimum_stock_quantity !== null) {
                return (string) $setting->minimum_stock_quantity;
            }
        }

        return $this->minimum_stock_quantity === null ? null : (string) $this->minimum_stock_quantity;
    }
}
