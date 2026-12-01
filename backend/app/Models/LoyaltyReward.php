<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reward definition. L8 (owner approved): no reward is activated and no
 * customer may redeem until the owner approves the catalogue, so every reward
 * starts inactive and redemption is refused by the backend.
 */
#[Fillable([
    'name', 'description', 'points_cost', 'is_active', 'available_from', 'available_until',
    'service_scope', 'minimum_spend', 'max_redemptions_per_customer', 'created_by',
])]
class LoyaltyReward extends Model
{
    protected function casts(): array
    {
        return [
            'points_cost' => 'integer',
            'is_active' => 'boolean',
            'available_from' => 'datetime',
            'available_until' => 'datetime',
            'minimum_spend' => 'decimal:2',
            'max_redemptions_per_customer' => 'integer',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
