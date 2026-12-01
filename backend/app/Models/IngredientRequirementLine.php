<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Phase 22 — per-item, per-location availability inside a requirement run. */
#[Fillable([
    'requirement_run_id',
    'stock_item_id',
    'stock_location_id',
    'required_base_quantity',
    'available_quantity',
    'shortage_quantity',
    'minimum_quantity',
    'sources',
])]
class IngredientRequirementLine extends Model
{
    protected function casts(): array
    {
        return [
            'required_base_quantity' => 'decimal:3',
            'available_quantity' => 'decimal:3',
            'shortage_quantity' => 'decimal:3',
            'minimum_quantity' => 'decimal:3',
            'sources' => 'array',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(IngredientRequirementRun::class, 'requirement_run_id');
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
