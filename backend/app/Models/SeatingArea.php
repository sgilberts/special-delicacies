<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

#[Fillable(['name', 'description', 'image_path', 'capacity', 'is_bookable', 'is_active', 'display_order'])]
class SeatingArea extends Model
{
    use HasFactory;

    /** Public URL of the stored image, or null when the area has none. */
    public function imageUrl(): ?string
    {
        if (! $this->image_path) {
            return null;
        }

        return Storage::disk('public')->url($this->image_path);
    }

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

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeBookable(Builder $query): Builder
    {
        return $query->where('is_active', true)->where('is_bookable', true);
    }
}
