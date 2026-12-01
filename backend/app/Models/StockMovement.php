<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * Phase 21 — one line of the append-only stock movement ledger.
 *
 * Every quantity change is a movement. A posted movement is never updated or
 * deleted; a correction is a new compensating movement. The model blocks both
 * operations so an accidental `save()` cannot rewrite history.
 */
#[Fillable([
    'reference',
    'stock_item_id',
    'stock_location_id',
    'stock_batch_id',
    'batch_key',
    'movement_type',
    'direction',
    'quantity',
    'base_quantity',
    'unit_id',
    'unit_cost',
    'source_type',
    'source_id',
    'source_reference',
    'reason',
    'actor_id',
    'idempotency_key',
    'occurred_at',
])]
class StockMovement extends Model
{
    public const TYPE_OPENING_BALANCE = 'opening_balance';
    public const TYPE_GOODS_RECEIPT = 'goods_receipt';
    public const TYPE_MANUAL_ISSUE = 'manual_issue';
    public const TYPE_TRANSFER_OUT = 'transfer_out';
    public const TYPE_TRANSFER_IN = 'transfer_in';
    public const TYPE_ADJUSTMENT_INCREASE = 'adjustment_increase';
    public const TYPE_ADJUSTMENT_DECREASE = 'adjustment_decrease';
    public const TYPE_WASTAGE = 'wastage';
    public const TYPE_SPOILAGE = 'spoilage';
    public const TYPE_STOCK_COUNT_RECONCILIATION = 'stock_count_reconciliation';

    public const DIRECTION_IN = 'in';
    public const DIRECTION_OUT = 'out';

    public const LABELS = [
        self::TYPE_OPENING_BALANCE => 'Opening balance',
        self::TYPE_GOODS_RECEIPT => 'Goods receipt',
        self::TYPE_MANUAL_ISSUE => 'Manual issue',
        self::TYPE_TRANSFER_OUT => 'Transfer out',
        self::TYPE_TRANSFER_IN => 'Transfer in',
        self::TYPE_ADJUSTMENT_INCREASE => 'Adjustment increase',
        self::TYPE_ADJUSTMENT_DECREASE => 'Adjustment decrease',
        self::TYPE_WASTAGE => 'Wastage',
        self::TYPE_SPOILAGE => 'Spoilage',
        self::TYPE_STOCK_COUNT_RECONCILIATION => 'Stock-count reconciliation',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'base_quantity' => 'decimal:3',
            'unit_cost' => 'decimal:4',
            'occurred_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new RuntimeException('Posted stock movements are append-only. Record a compensating movement instead.');
        });

        static::deleting(function (): void {
            throw new RuntimeException('Posted stock movements are append-only and cannot be deleted.');
        });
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

    public function unit(): BelongsTo
    {
        return $this->belongsTo(StockUnit::class, 'unit_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function signedBaseQuantity(): string
    {
        return $this->direction === self::DIRECTION_IN
            ? (string) $this->base_quantity
            : '-'.(string) $this->base_quantity;
    }

    public function scopeForLocation(Builder $query, int $locationId): Builder
    {
        return $query->where('stock_location_id', $locationId);
    }

    public function scopeForItem(Builder $query, int $itemId): Builder
    {
        return $query->where('stock_item_id', $itemId);
    }
}
