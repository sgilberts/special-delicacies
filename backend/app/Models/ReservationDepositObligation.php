<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Stage 5.5 — an immutable deposit obligation on one reservation.
 *
 * The row records what the reservation was calculated to owe under one policy
 * event, together with the policy configuration and calculation inputs that
 * produced it. Changing a policy afterwards never rewrites it.
 *
 * Status is lifecycle only:
 *  - `open`       — the obligation stands;
 *  - `superseded` — replaced by a later calculation for the same reservation;
 *  - `cancelled`  — withdrawn.
 *
 * There is no `paid` status. Whether a deposit has actually been paid is a
 * payment fact owned by the Stage 5.6 payment workflow; an open obligation is
 * never reported as a completed payment.
 */
#[Fillable([
    'reservation_id',
    'policy_id',
    'trigger',
    'status',
    'basis',
    'percentage_basis_points',
    'fixed_amount_minor',
    'minimum_amount_minor',
    'maximum_amount_minor',
    'booking_value_minor',
    'guest_count',
    'required_amount_minor',
    'currency',
    'policy_snapshot',
    'created_by',
    'superseded_at',
    'cancelled_at',
    'cancellation_reason',
])]
class ReservationDepositObligation extends Model
{
    public const STATUS_OPEN = 'open';
    public const STATUS_SUPERSEDED = 'superseded';
    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_SUPERSEDED,
        self::STATUS_CANCELLED,
    ];

    /** Created by an explicit staff action; lifecycle triggers arrive in 5.6. */
    public const TRIGGER_MANUAL = 'manual';

    /** Reserved for the confirmation hook once D-5G is approved. */
    public const TRIGGER_CONFIRMATION = 'confirmation';

    public const TRIGGERS = [
        self::TRIGGER_MANUAL,
        self::TRIGGER_CONFIRMATION,
    ];

    protected function casts(): array
    {
        return [
            'percentage_basis_points' => 'integer',
            'fixed_amount_minor' => 'integer',
            'minimum_amount_minor' => 'integer',
            'maximum_amount_minor' => 'integer',
            'booking_value_minor' => 'integer',
            'guest_count' => 'integer',
            'required_amount_minor' => 'integer',
            'policy_snapshot' => 'array',
            'superseded_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $obligation): void {
            $original = (string) $obligation->getOriginal('status');
            $dirty = array_keys($obligation->getDirty());

            $lifecycleOnly = ['status', 'superseded_at', 'cancelled_at', 'cancellation_reason', 'updated_at'];

            if ($original !== self::STATUS_OPEN
                || array_diff($dirty, $lifecycleOnly) !== []
                || ! in_array((string) $obligation->status, [self::STATUS_SUPERSEDED, self::STATUS_CANCELLED], true)) {
                throw new \DomainException('A deposit obligation is immutable once recorded.');
            }
        });

        static::deleting(function (): void {
            throw new \DomainException('Deposit obligations cannot be deleted.');
        });
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(ReservationDepositPolicy::class, 'policy_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_OPEN);
    }
}
