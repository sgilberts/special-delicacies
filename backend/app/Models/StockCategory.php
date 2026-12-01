<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 21 — a stock category (S2: Ingredients, Packaging, Consumables,
 * Finished Goods).
 */
#[Fillable(['slug', 'name', 'description', 'is_active', 'sort_order'])]
class StockCategory extends Model
{
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockItem::class);
    }
}
