<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'description', 'capacity', 'is_bookable', 'is_active', 'display_order'])]
class SeatingArea extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'is_bookable' => 'boolean',
            'is_active' => 'boolean',
            'display_order' => 'integer',
        ];
    }

    public function tables(): HasMany
    {
        return $this->hasMany(RestaurantTable::class, 'seating_area_id')->orderBy('display_order')->orderBy('table_number');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(ReservationAllocation::class, 'seating_area_id');
    }

    /** Customer-facing gallery images, ordered for display. */
    public function images(): HasMany
    {
        return $this->hasMany(SeatingAreaImage::class, 'seating_area_id')
            ->orderBy('display_order')->orderBy('id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeBookable(Builder $query): Builder
    {
        return $query->where('is_active', true)->where('is_bookable', true);
    }
}
