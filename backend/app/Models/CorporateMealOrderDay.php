<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 13 — one actual delivery occurrence inside a corporate weekly meal
 * order: a service date plus its fulfilment arrangement (a delivery location,
 * or collection). Several rows may share a service date when the organisation
 * is served at different locations on that date; each row keeps its own
 * existing delivery-zone fee and its own recipients.
 */
#[Fillable([
    'corporate_meal_order_id', 'service_date', 'fulfilment_method', 'delivery_zone_id',
    'delivery_address', 'delivery_fee', 'position', 'occurrence_key',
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

    /**
     * Stable identity of one delivery occurrence: service date + fulfilment
     * method + delivery zone + normalised address. Collection occurrences carry
     * no zone or address, so one collection per service date.
     */
    public static function occurrenceKey(string $date, string $fulfilment, ?int $zoneId, ?string $address): string
    {
        $normalised = mb_strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $address)));

        return sha1(implode('|', [
            $date,
            $fulfilment,
            (string) ($zoneId ?? ''),
            $fulfilment === CorporateMealOrder::FULFILMENT_DELIVERY ? $normalised : '',
        ]));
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
