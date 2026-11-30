<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 15 — the buffered period for which one resource is allocated.
 *
 * Whole-venue exclusivity is a single allocation row with resource_type
 * `venue`; it therefore conflicts with every table, area and venue allocation.
 */
#[Fillable([
    'reservation_id', 'resource_type', 'restaurant_table_id', 'seating_area_id',
    'starts_at', 'ends_at', 'buffer_before_minutes', 'buffer_after_minutes',
])]
class ReservationAllocation extends Model
{
    use HasFactory;

    public const TYPE_TABLE = 'table';
    public const TYPE_AREA = 'seating_area';
    public const TYPE_VENUE = 'venue';

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'buffer_before_minutes' => 'integer',
            'buffer_after_minutes' => 'integer',
        ];
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(RestaurantTable::class, 'restaurant_table_id');
    }

    public function seatingArea(): BelongsTo
    {
        return $this->belongsTo(SeatingArea::class, 'seating_area_id');
    }
}
