<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 26 — one service location covered by a contract. It reuses the existing
 * organisation and delivery-zone architecture; a location never creates a
 * second organisation record.
 */
#[Fillable([
    'service_contract_id', 'label', 'address', 'contact_name', 'contact_phone',
    'delivery_zone_id', 'school_delivery_location_id', 'is_primary', 'is_active',
])]
class ServiceContractLocation extends Model
{
    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(ServiceContract::class, 'service_contract_id');
    }

    public function deliveryZone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class);
    }

    public function schoolDeliveryLocation(): BelongsTo
    {
        return $this->belongsTo(SchoolDeliveryLocation::class);
    }
}
