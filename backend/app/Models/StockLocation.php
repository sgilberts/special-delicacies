<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 21 — a physical stock location (S1: Main Store and Kitchen Store).
 *
 * A location is deactivated, never hard deleted, once it holds history.
 */
#[Fillable(['code', 'name', 'description', 'is_active'])]
class StockLocation extends Model
{
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function itemSettings(): HasMany
    {
        return $this->hasMany(StockItemLocation::class);
    }

    public function balances(): HasMany
    {
        return $this->hasMany(StockBalance::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function batches(): HasMany
    {
        return $this->hasMany(StockBatch::class);
    }
}
