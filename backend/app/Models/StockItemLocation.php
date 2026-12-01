<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 21 — where an item may be held and its location-specific minimum.
 */
#[Fillable(['stock_item_id', 'stock_location_id', 'minimum_stock_quantity', 'is_active'])]
class StockItemLocation extends Model
{
    protected $table = 'stock_item_location';

    protected function casts(): array
    {
        return [
            'minimum_stock_quantity' => 'decimal:3',
            'is_active' => 'boolean',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'stock_item_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'stock_location_id');
    }
}
