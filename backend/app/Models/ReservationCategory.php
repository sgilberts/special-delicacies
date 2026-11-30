<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 15 — a reservation category (table, seating area, whole venue).
 *
 * The deposit percentage here is only the starting default. Each reservation
 * snapshots the percentage and deposit actually applied, so editing a category
 * never rewrites an existing booking.
 */
#[Fillable([
    'code', 'name', 'description', 'pricing_mode', 'price_per_guest',
    'deposit_percentage', 'requires_approval', 'hold_minutes', 'buffer_minutes',
    'is_active', 'display_order',
])]
class ReservationCategory extends Model
{
    use HasFactory;

    public const CODE_TABLE = 'table';
    public const CODE_SEATING_AREA = 'seating_area';
    public const CODE_WHOLE_VENUE = 'whole_venue';

    public const PRICING_PER_GUEST = 'per_guest';
    public const PRICING_QUOTE = 'quote';

    protected function casts(): array
    {
        return [
            'price_per_guest' => 'decimal:2',
            'deposit_percentage' => 'decimal:2',
            'requires_approval' => 'boolean',
            'hold_minutes' => 'integer',
            'buffer_minutes' => 'integer',
            'is_active' => 'boolean',
            'display_order' => 'integer',
        ];
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
