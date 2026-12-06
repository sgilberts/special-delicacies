<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A customer-owned delivery address. Addresses never belong to organisations,
 * memberships or staff records; ownership is always the customer account.
 */
#[Fillable([
    'customer_id', 'label', 'contact_name', 'contact_phone', 'address_line',
    'area', 'city', 'region', 'delivery_zone_id', 'delivery_instructions', 'is_default', 'is_active',
])]
class CustomerAddress extends Model
{
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function deliveryZone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class, 'delivery_zone_id');
    }
}
