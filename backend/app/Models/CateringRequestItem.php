<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Phase 12 — an item snapshot on a catering request. Prices are resolved on the server. */
#[Fillable([
    'catering_request_id', 'menu_item_id', 'description', 'unit_price', 'quantity', 'notes',
    'special_instructions', 'position',
])]
class CateringRequestItem extends Model
{
    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'quantity' => 'decimal:3',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(CateringRequest::class, 'catering_request_id');
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }
}
