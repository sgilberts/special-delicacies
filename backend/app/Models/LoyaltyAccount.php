<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer's loyalty balance. Derived from the append-only ledger: the balance
 * is maintained inside the same transaction as the ledger entry that changed it.
 */
#[Fillable(['customer_id', 'points_balance', 'lifetime_earned', 'lifetime_reversed', 'lifetime_redeemed', 'status'])]
class LoyaltyAccount extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_CLOSED = 'closed';

    protected function casts(): array
    {
        return [
            'points_balance' => 'integer',
            'lifetime_earned' => 'integer',
            'lifetime_reversed' => 'integer',
            'lifetime_redeemed' => 'integer',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LoyaltyLedgerEntry::class);
    }
}
