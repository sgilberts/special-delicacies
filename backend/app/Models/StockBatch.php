<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 21 — an ingredient batch (S10).
 *
 * Nothing selects a batch automatically (S9); the operator always supplies it.
 */
#[Fillable([
    'stock_item_id',
    'stock_location_id',
    'batch_reference',
    'supplier_id',
    'goods_receipt_id',
    'received_quantity',
    'remaining_quantity',
    'received_at',
    'expiry_date',
    'status',
    'created_by',
])]
class StockBatch extends Model
{
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_QUARANTINED = 'quarantined';

    protected function casts(): array
    {
        return [
            'received_quantity' => 'decimal:3',
            'remaining_quantity' => 'decimal:3',
            'received_at' => 'date',
            'expiry_date' => 'date',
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

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function scopeExpired(Builder $query): Builder
    {
        return $query->whereNotNull('expiry_date')->whereDate('expiry_date', '<', now()->toDateString());
    }

    public function scopeExpiringBefore(Builder $query, string $date): Builder
    {
        return $query->whereNotNull('expiry_date')->whereDate('expiry_date', '<=', $date);
    }

    public function isExpired(): bool
    {
        return $this->expiry_date !== null && $this->expiry_date->lt(now()->startOfDay());
    }
}
