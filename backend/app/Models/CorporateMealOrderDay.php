<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 13 — one service date inside a corporate weekly meal order. Each date
 * preserves its own fulfilment arrangement and delivery fee so multi-day orders
 * stay accurate.
 */
#[Fillable([
    'corporate_meal_order_id', 'service_date', 'fulfilment_method', 'delivery_zone_id',
    'delivery_address', 'delivery_fee', 'position',
])]
class CorporateMealOrderDay extends Model
{
    protected function casts(): array
    {
        return [
            'service_date' => 'date',
            'delivery_fee' => 'decimal:2',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(CorporateMealOrder::class, 'corporate_meal_order_id');
    }

    public function deliveryZone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(CorporateMealOrderItem::class, 'corporate_meal_order_day_id')->orderBy('position')->orderBy('id');
    }

    public function itemsSubtotal(): float
    {
        return (float) $this->items->sum(fn (CorporateMealOrderItem $item) => (float) $item->line_total);
    }
}
