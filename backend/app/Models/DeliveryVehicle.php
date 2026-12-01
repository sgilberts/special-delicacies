<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 24 — a delivery vehicle. Optional operational record only: no
 * inspection, insurance or licensing policy is modelled here.
 */
#[Fillable([
    'reference', 'vehicle_type', 'registration_number', 'description',
    'is_active', 'operational_status', 'assigned_driver_id', 'notes',
])]
class DeliveryVehicle extends Model
{
    use HasFactory;

    public const STATUS_AVAILABLE = 'available';
    public const STATUS_IN_USE = 'in_use';
    public const STATUS_MAINTENANCE = 'maintenance';
    public const STATUS_RETIRED = 'retired';

    public const STATUSES = [
        self::STATUS_AVAILABLE, self::STATUS_IN_USE, self::STATUS_MAINTENANCE, self::STATUS_RETIRED,
    ];

    public const STATUS_LABELS = [
        self::STATUS_AVAILABLE => 'Available',
        self::STATUS_IN_USE => 'In use',
        self::STATUS_MAINTENANCE => 'Maintenance',
        self::STATUS_RETIRED => 'Retired',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function assignedDriver(): BelongsTo
    {
        return $this->belongsTo(DriverProfile::class, 'assigned_driver_id');
    }

    /** A vehicle may carry a delivery only when it is active and not out of service. */
    public function isDispatchable(): bool
    {
        return $this->is_active
            && in_array($this->operational_status, [self::STATUS_AVAILABLE, self::STATUS_IN_USE], true);
    }

    public function scopeDispatchable(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->whereIn('operational_status', [self::STATUS_AVAILABLE, self::STATUS_IN_USE]);
    }
}
