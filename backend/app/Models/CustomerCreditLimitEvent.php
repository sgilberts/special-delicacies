<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 25 — append-only history for a customer credit limit.
 *
 * The proposer and the approver are both recorded, so an independent approval
 * stays provable after the limit changes again.
 */
#[Fillable([
    'customer_credit_limit_id',
    'user_id',
    'action',
    'from_status',
    'to_status',
    'limit_amount',
    'reason',
])]
class CustomerCreditLimitEvent extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'limit_amount' => 'decimal:2',
        ];
    }

    public function limit(): BelongsTo
    {
        return $this->belongsTo(CustomerCreditLimit::class, 'customer_credit_limit_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
