<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A voucher. V3 (owner approved): applying one records a redemption and never
 * changes `orders.total` or the amount charged by the payment gateway.
 */
#[Fillable([
    'code', 'name', 'description', 'discount_type', 'discount_value', 'currency',
    'minimum_order_value', 'maximum_discount', 'starts_at', 'ends_at',
    'usage_limit_total', 'usage_limit_per_customer', 'eligibility', 'service_scope',
    'is_active', 'created_by',
])]
class Voucher extends Model
{
    public const DISCOUNT_FIXED = 'fixed';
    public const DISCOUNT_PERCENT = 'percent';

    public const ELIGIBILITY_SPECIFIC_CUSTOMERS = 'specific_customers';
    public const ELIGIBILITY_ALL = 'all';

    public const SCOPE_ORDER = 'order';

    protected function casts(): array
    {
        return [
            'discount_value' => 'decimal:2',
            'minimum_order_value' => 'decimal:2',
            'maximum_discount' => 'decimal:2',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'usage_limit_total' => 'integer',
            'usage_limit_per_customer' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function issuances(): HasMany
    {
        return $this->hasMany(VoucherIssuance::class);
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(VoucherRedemption::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
