<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 25 — an approved ceiling on a customer's or organisation's outstanding
 * exposure.
 *
 * This is NOT prepaid customer credit. Prepaid credit is money the customer
 * already holds and lives in the append-only customer credit ledger. A credit
 * limit never changes that ledger, is never netted against it, and never makes
 * an invoice balance smaller.
 */
#[Fillable([
    'customer_id',
    'organisation_id',
    'currency',
    'status',
    'limit_amount',
    'effective_date',
    'expiry_date',
    'reason',
    'proposed_by',
    'proposed_at',
    'decided_by',
    'decided_at',
    'decision_reason',
])]
class CustomerCreditLimit extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_REMOVED = 'removed';

    /** Statuses that represent a live ceiling on exposure. */
    public const LIVE_STATUSES = [self::STATUS_APPROVED, self::STATUS_SUSPENDED];

    protected function casts(): array
    {
        return [
            'limit_amount' => 'decimal:2',
            'effective_date' => 'date',
            'expiry_date' => 'date',
            'proposed_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(CustomerCreditLimitEvent::class)->orderBy('created_at')->orderBy('id');
    }

    /** Limits still occupying the payer's single live slot. */
    public function scopeLive(Builder $query): Builder
    {
        return $query->whereIn('status', self::LIVE_STATUSES);
    }

    public function scopeAwaitingDecision(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }
}
