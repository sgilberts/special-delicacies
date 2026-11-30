<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 14 — a delivery point belonging to a school organisation.
 *
 * A school may have several (junior block, senior block, annex). The delivery
 * fee is never stored here: it always comes from the existing `DeliveryZone`
 * the location is assigned to.
 */
#[Fillable([
    'organisation_id', 'label', 'contact_name', 'contact_phone', 'address_line',
    'area', 'city', 'region', 'delivery_zone_id', 'delivery_instructions',
    'is_default', 'is_active',
])]
class SchoolDeliveryLocation extends Model
{
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function deliveryZone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class);
    }
}
