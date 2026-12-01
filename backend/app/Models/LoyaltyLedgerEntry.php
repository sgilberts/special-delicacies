<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One append-only loyalty ledger entry.
 *
 * There is no update or delete path: a correction is a new `reverse` or `adjust`
 * entry. `eligible_amount`, `currency` and `earning_rate` record the calculation
 * basis so a later configuration change cannot rewrite history.
 */
#[Fillable([
    'loyalty_account_id', 'entry_type', 'points', 'balance_before', 'balance_after',
    'source_type', 'source_id', 'idempotency_key', 'eligible_amount', 'currency',
    'earning_rate', 'calculation', 'reason', 'actor_user_id',
])]
class LoyaltyLedgerEntry extends Model
{
    public const TYPE_EARN = 'earn';
    public const TYPE_REVERSE = 'reverse';
    public const TYPE_ADJUST = 'adjust';
    public const TYPE_REDEEM = 'redeem';
    public const TYPE_EXPIRE = 'expire';

    public const SOURCE_PAYMENT_TRANSACTION = 'payment_transaction';
    public const SOURCE_REFUND_REQUEST = 'refund_request';

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'points' => 'integer',
            'balance_before' => 'integer',
            'balance_after' => 'integer',
            'eligible_amount' => 'decimal:2',
            'earning_rate' => 'decimal:4',
            'calculation' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(LoyaltyAccount::class, 'loyalty_account_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
