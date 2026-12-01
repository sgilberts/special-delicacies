<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 21 — one counted line. `system_quantity` is the snapshot taken when the
 * count was created; `variance` is always calculated on the backend.
 */
#[Fillable([
    'stock_count_session_id',
    'stock_item_id',
    'stock_batch_id',
    'batch_key',
    'system_quantity',
    'physical_quantity',
    'variance',
    'unit_id',
    'notes',
    'counted_by',
    'counted_at',
])]
class StockCountLine extends Model
{
    protected function casts(): array
    {
        return [
            'system_quantity' => 'decimal:3',
            'physical_quantity' => 'decimal:3',
            'variance' => 'decimal:3',
            'counted_at' => 'datetime',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(StockCountSession::class, 'stock_count_session_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'stock_item_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'stock_batch_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(StockUnit::class, 'unit_id');
    }
}
