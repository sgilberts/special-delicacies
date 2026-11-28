<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Stage 5.5 — one reservation deposit policy.
 *
 * A policy is configuration, not an obligation. It is created as a draft, is
 * editable only while a draft, and becomes read-only the moment it is
 * activated: an approved financial policy is never rewritten in place, so the
 * snapshot taken on an obligation can always be traced back to exactly the
 * configuration that produced it.
 *
 * No row is seeded. Until the owner approves D-5E to D-5I, this table is empty
 * and reservations continue to carry no deposit.
 */
#[Fillable([
    'name',
    'description',
    'status',
    'basis',
    'percentage_basis_points',
    'fixed_amount_minor',
    'minimum_amount_minor',
    'maximum_amount_minor',
    'currency',
    'category',
    'venue_id',
    'effective_from',
    'effective_to',
    'created_by',
    'updated_by',
    'activated_at',
    'deactivated_at',
])]
class ReservationDepositPolicy extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_INACTIVE = 'inactive';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_ACTIVE,
        self::STATUS_INACTIVE,
    ];

    /** Percentage of the reservation's booking value. */
    public const BASIS_PERCENTAGE = 'percentage';

    /** A fixed amount per reservation. */
    public const BASIS_FIXED_AMOUNT = 'fixed_amount';

    public const BASES = [
        self::BASIS_PERCENTAGE,
        self::BASIS_FIXED_AMOUNT,
    ];

    public const CURRENCY_GHS = 'GHS';

    /** Fields that describe the policy itself, as opposed to its lifecycle. */
    public const CONFIGURATION_FIELDS = [
        'name',
        'description',
        'basis',
        'percentage_basis_points',
        'fixed_amount_minor',
        'minimum_amount_minor',
        'maximum_amount_minor',
        'currency',
        'category',
        'venue_id',
        'effective_from',
        'effective_to',
    ];

    protected function casts(): array
    {
        return [
            'percentage_basis_points' => 'integer',
            'fixed_amount_minor' => 'integer',
            'minimum_amount_minor' => 'integer',
            'maximum_amount_minor' => 'integer',
            'effective_from' => 'date',
            'effective_to' => 'date',
            'activated_at' => 'datetime',
            'deactivated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $policy): void {
            if ($policy->getOriginal('status') === self::STATUS_DRAFT) {
                return;
            }

            // Only the lifecycle may move once a policy leaves draft.
            $dirty = array_keys($policy->getDirty());

            if (array_diff($dirty, ['status', 'activated_at', 'deactivated_at', 'updated_by', 'updated_at']) !== []) {
                throw new \DomainException('An activated deposit policy is immutable; create a new policy instead.');
            }
        });

        static::deleting(function (): void {
            throw new \DomainException('Deposit policies are never deleted; deactivate them instead.');
        });
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function obligations(): HasMany
    {
        return $this->hasMany(ReservationDepositObligation::class, 'policy_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }
}
