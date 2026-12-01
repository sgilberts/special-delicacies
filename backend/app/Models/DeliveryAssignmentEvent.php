<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 24 — append-only delivery assignment history.
 *
 * Every assignment, reassignment, cancellation and driver action is written
 * here so a delivery's operational history survives driver and vehicle changes.
 */
#[Fillable([
    'production_job_id', 'event', 'from_dispatch_status', 'to_dispatch_status',
    'driver_profile_id', 'vehicle_id', 'actor_id', 'reason', 'meta', 'created_at',
])]
class DeliveryAssignmentEvent extends Model
{
    public const EVENT_ASSIGNED = 'assigned';
    public const EVENT_REASSIGNED = 'reassigned';
    public const EVENT_UNASSIGNED = 'unassigned';
    public const EVENT_ACCEPTED = 'accepted';
    public const EVENT_ARRIVED = 'arrived';
    public const EVENT_PROGRESS = 'progress';
    public const EVENT_EXCEPTION = 'exception';
    public const EVENT_CANCELLED = 'cancelled';
    public const EVENT_STATUS = 'status';

    protected $casts = ['meta' => 'array', 'created_at' => 'datetime'];

    public $timestamps = false;

    protected static function booted(): void
    {
        static::creating(function (self $event): void {
            $event->created_at ??= now();
        });
    }

    public function productionJob(): BelongsTo
    {
        return $this->belongsTo(ProductionJob::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(DriverProfile::class, 'driver_profile_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(DeliveryVehicle::class, 'vehicle_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
