<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The single loyalty programme configuration row.
 *
 * The active earning rate lives here, never in a controller or a component. A
 * change applies prospectively only: historical ledger entries keep the rate
 * they were calculated with.
 */
#[Fillable([
    'is_enabled', 'currency', 'earning_basis', 'points_per_unit', 'rounding_mode',
    'minimum_qualifying_amount', 'maximum_points_per_source', 'award_trigger',
    'expiry_months', 'include_delivery_fee', 'updated_by',
])]
class LoyaltyProgrammeSetting extends Model
{
    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'points_per_unit' => 'decimal:4',
            'minimum_qualifying_amount' => 'decimal:2',
            'maximum_points_per_source' => 'integer',
            'expiry_months' => 'integer',
            'include_delivery_fee' => 'boolean',
        ];
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
