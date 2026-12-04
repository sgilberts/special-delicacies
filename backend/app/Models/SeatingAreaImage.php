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
        $path = trim((string) $this->path);
        if ($path === '') {
            return '';
        }
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        // Rows written before the disk-relative convention may still carry a
        // "public/storage/" or "storage/app/public/" prefix; strip it so the
        // generated URL never doubles the /storage/ segment.
        $path = preg_replace('#^(?:public/)?storage/(?:app/public/)?#i', '', $path) ?? $path;

        return asset('storage/'.ltrim($path, '/'));
    }
}
