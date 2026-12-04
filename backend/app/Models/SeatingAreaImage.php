<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['seating_area_id', 'path', 'display_order'])]
class SeatingAreaImage extends Model
{
    protected function casts(): array
    {
        return [
            'display_order' => 'integer',
        ];
    }

    public function seatingArea(): BelongsTo
    {
        return $this->belongsTo(SeatingArea::class, 'seating_area_id');
    }

    /** Publicly accessible URL for the stored image path. */
    public function getUrlAttribute(): string
    {
        $path = (string) $this->path;
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return asset('storage/'.ltrim($path, '/'));
    }
}
