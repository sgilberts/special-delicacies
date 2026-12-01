<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 21 — a conversion factor between two units.
 *
 * A null `stock_item_id` is a global conversion, only allowed between units of
 * the same physical dimension (S4). Cross-dimensional conversions are always
 * item-specific.
 */
#[Fillable(['stock_item_id', 'from_unit_id', 'to_unit_id', 'factor'])]
class StockUnitConversion extends Model
{
    protected function casts(): array
    {
        return [
            'factor' => 'decimal:6',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'stock_item_id');
    }

    public function fromUnit(): BelongsTo
    {
        return $this->belongsTo(StockUnit::class, 'from_unit_id');
    }

    public function toUnit(): BelongsTo
    {
        return $this->belongsTo(StockUnit::class, 'to_unit_id');
    }
}
