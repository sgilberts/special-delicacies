<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A recorded voucher redemption.
 *
 * `discount_amount` is an audit figure only: it is never subtracted from
 * `orders.total`, never changes an invoice balance and never changes the amount
 * the payment gateway is asked for (V3 owner approved).
 */
#[Fillable([
    'voucher_id', 'customer_id', 'subject_type', 'subject_id', 'discount_amount',
    'currency', 'status', 'idempotency_key', 'applied_at', 'applied_by',
    'reversed_at', 'reversed_by', 'reversal_reason',
])]
class VoucherRedemption extends Model
{
    public const STATUS_APPLIED = 'applied';
    public const STATUS_REVERSED = 'reversed';

    protected function casts(): array
    {
        return [
            'discount_amount' => 'decimal:2',
            'applied_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
