<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 14 (P14.6) — one actual delivery occurrence inside a school meal order:
 * a service date plus its fulfilment arrangement (a delivery location, or
 * collection). Several rows may share a service date when the school is served
 * at different locations on that date; each row keeps its own existing
 * delivery-zone fee, so the delivery charge follows the actual trip.
 */
#[Fillable([
    'school_meal_order_id', 'service_date', 'fulfilment_method', 'school_delivery_location_id',
    'delivery_zone_id', 'delivery_address', 'delivery_fee', 'delivery_instructions', 'status',
    'dispatched_at', 'completed_at', 'position', 'occurrence_key',
])]
class SchoolMealOrderDay extends Model
{
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_DISPATCHED = 'dispatched';
    public const STATUS_COMPLETED = 'completed';

    public const STATUSES = [self::STATUS_SCHEDULED, self::STATUS_DISPATCHED, self::STATUS_COMPLETED];

    protected function casts(): array
    {
        return [
            'service_date' => 'date',
            'delivery_fee' => 'decimal:2',
            'dispatched_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * Stable identity of one delivery occurrence: service date + fulfilment
     * method + delivery location + delivery zone + normalised address.
     * Collection occurrences carry no location, so one collection per date.
     */
    public static function occurrenceKey(string $date, string $fulfilment, ?int $locationId, ?int $zoneId, ?string $address): string
    {
        $normalised = mb_strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $address)));

        return sha1(implode('|', [
            $date,
            $fulfilment,
            (string) ($locationId ?? ''),
            (string) ($zoneId ?? ''),
            $fulfilment === SchoolMealOrder::FULFILMENT_DELIVERY ? $normalised : '',
        ]));
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(SchoolMealOrder::class, 'school_meal_order_id');
    }

    public function deliveryLocation(): BelongsTo
    {
        return $this->belongsTo(SchoolDeliveryLocation::class, 'school_delivery_location_id');
    }

    public function deliveryZone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SchoolMealOrderItem::class, 'school_meal_order_day_id')->orderBy('position')->orderBy('id');
    }

    public function itemsSubtotal(): float
    {
        return (float) $this->items->sum(fn (SchoolMealOrderItem $item) => (float) $item->line_total);
    }
}
