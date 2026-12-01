<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 24 — the operational driver record for an existing staff account.
 *
 * Authentication, roles and permissions stay on `users`; this model only adds
 * dispatch-operational state (availability, reference, contact for delivery).
 */
#[Fillable([
    'user_id', 'reference', 'display_name', 'contact_phone',
    'status', 'availability', 'notes', 'archived_at',
])]
class DriverProfile extends Model
{
    use HasFactory;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_INACTIVE = 'inactive';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [
        self::STATUS_ACTIVE, self::STATUS_INACTIVE, self::STATUS_SUSPENDED, self::STATUS_ARCHIVED,
    ];

    public const AVAILABILITY_AVAILABLE = 'available';
    public const AVAILABILITY_ASSIGNED = 'assigned';
    public const AVAILABILITY_ON_DELIVERY = 'on_delivery';
    public const AVAILABILITY_ON_BREAK = 'on_break';
    public const AVAILABILITY_UNAVAILABLE = 'unavailable';

    public const AVAILABILITIES = [
        self::AVAILABILITY_AVAILABLE, self::AVAILABILITY_ASSIGNED,
        self::AVAILABILITY_ON_DELIVERY, self::AVAILABILITY_ON_BREAK, self::AVAILABILITY_UNAVAILABLE,
    ];

    public const STATUS_LABELS = [
        self::STATUS_ACTIVE => 'Active',
        self::STATUS_INACTIVE => 'Inactive',
        self::STATUS_SUSPENDED => 'Suspended',
        self::STATUS_ARCHIVED => 'Archived',
    ];

    public const AVAILABILITY_LABELS = [
        self::AVAILABILITY_AVAILABLE => 'Available',
        self::AVAILABILITY_ASSIGNED => 'Assigned',
        self::AVAILABILITY_ON_DELIVERY => 'On delivery',
        self::AVAILABILITY_ON_BREAK => 'On break',
        self::AVAILABILITY_UNAVAILABLE => 'Unavailable',
    ];

    protected function casts(): array
    {
        return ['archived_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(DeliveryVehicle::class, 'assigned_driver_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(ProductionJob::class, 'driver_profile_id');
    }

    /** A driver may take new work only when the account and the shift allow it. */
    public function canReceiveDeliveries(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && in_array($this->availability, [self::AVAILABILITY_AVAILABLE, self::AVAILABILITY_ASSIGNED], true);
    }

    public function scopeOperational(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE)
            ->whereIn('availability', [self::AVAILABILITY_AVAILABLE, self::AVAILABILITY_ASSIGNED]);
    }
}
