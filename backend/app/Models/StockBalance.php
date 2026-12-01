<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 21 — the derived operational balance for an item at a location (and a
 * batch where the item is batch tracked).
 *
 * This is a cache of the ledger, written only inside the ledger transaction.
 * The movement ledger remains the single source of truth.
 */
#[Fillable([
    'stock_item_id',
    'stock_location_id',
    'stock_batch_id',
    'batch_key',
    'quantity',
    'last_movement_at',
])]
class StockBalance extends Model
{
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'last_movement_at' => 'datetime',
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

    public function batch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'stock_batch_id');
    }
}
