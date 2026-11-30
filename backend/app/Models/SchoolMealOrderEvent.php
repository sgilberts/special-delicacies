<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Phase 14 (P14.5) — append-only status and action history for a school order. */
#[Fillable([
    'school_meal_order_id', 'actor_type', 'customer_id', 'user_id', 'action',
    'from_status', 'to_status', 'metadata', 'created_at',
])]
class SchoolMealOrderEvent extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(SchoolMealOrder::class, 'school_meal_order_id');
    }
}
