<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Phase 17 (P17.2–P17.10) — the single operational production record.
 *
 * One row per production unit of work: an ordinary order, a confirmed catering
 * order, or one delivery occurrence of a corporate/school meal order. The row
 * keeps a traceable link to its source module and to the canonical `orders`
 * row, and carries the immutable snapshot the kitchen was told to prepare.
 *
 * There is deliberately no financial column here: production can never mark an
 * invoice paid, allocate a payment or change a deposit.
 */
#[Fillable([
    'reference', 'source_type', 'source_id', 'source_order_id', 'source_reference', 'organisation_id',
    'occurrence_key', 'fulfilment_method', 'fulfilment_date', 'required_ready_at', 'service_time',
    'location_label', 'delivery_address', 'delivery_zone_id', 'delivery_instructions',
    'customer_label', 'subject_label', 'preparation_notes', 'priority', 'status', 'kitchen_station', 'kitchen_station_id',
    'assigned_staff_id', 'internal_notes', 'has_safety_warnings', 'safety_critical_count',
    'requires_review', 'review_reason', 'accepted_at', 'preparation_started_at',
    'preparation_completed_at', 'quality_checked_at', 'quality_checked_by', 'packaging_started_at',
    'packaging_started_by', 'packaged_at', 'packaged_by', 'ready_at', 'collected_at', 'collected_by',
    'completed_at', 'cancelled_at', 'cancelled_reason', 'dispatch_status', 'dispatch_assigned_to',
    'dispatch_assigned_at', 'dispatched_at', 'delivery_completed_at', 'delivery_failed_at',
    'delivery_failure_reason', 'driver_profile_id', 'delivery_vehicle_id',
    'driver_accepted_at', 'driver_arrived_at', 'snapshot', 'generated_by',
])]
class ProductionJob extends Model
{
    public const SOURCE_ORDER = 'order';
    public const SOURCE_CATERING = 'catering';
    public const SOURCE_CORPORATE = 'corporate';
    public const SOURCE_SCHOOL = 'school';

    public const SOURCES = [self::SOURCE_ORDER, self::SOURCE_CATERING, self::SOURCE_CORPORATE, self::SOURCE_SCHOOL];

    public const SOURCE_LABELS = [
        self::SOURCE_ORDER => 'Restaurant order',
        self::SOURCE_CATERING => 'Catering order',
        self::SOURCE_CORPORATE => 'Corporate meals',
        self::SOURCE_SCHOOL => 'School meals',
    ];

    public const STATUS_QUEUED = 'queued';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_PREPARING = 'preparing';
    public const STATUS_PREPARATION_COMPLETED = 'preparation_completed';
    public const STATUS_QUALITY_CHECK = 'quality_check';
    public const STATUS_READY_FOR_PACKAGING = 'ready_for_packaging';
    public const STATUS_PACKAGED = 'packaged';
    public const STATUS_READY_FOR_COLLECTION = 'ready_for_collection';
    public const STATUS_READY_FOR_DISPATCH = 'ready_for_dispatch';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_QUEUED, self::STATUS_ACCEPTED, self::STATUS_PREPARING,
        self::STATUS_PREPARATION_COMPLETED, self::STATUS_QUALITY_CHECK,
        self::STATUS_READY_FOR_PACKAGING, self::STATUS_PACKAGED,
        self::STATUS_READY_FOR_COLLECTION, self::STATUS_READY_FOR_DISPATCH,
        self::STATUS_COMPLETED, self::STATUS_CANCELLED,
    ];

    public const ACTIVE_STATUSES = [
        self::STATUS_QUEUED, self::STATUS_ACCEPTED, self::STATUS_PREPARING,
        self::STATUS_PREPARATION_COMPLETED, self::STATUS_QUALITY_CHECK,
        self::STATUS_READY_FOR_PACKAGING, self::STATUS_PACKAGED,
        self::STATUS_READY_FOR_COLLECTION, self::STATUS_READY_FOR_DISPATCH,
    ];

    public const STATUS_LABELS = [
        self::STATUS_QUEUED => 'Queued',
        self::STATUS_ACCEPTED => 'Accepted',
        self::STATUS_PREPARING => 'Preparing',
        self::STATUS_PREPARATION_COMPLETED => 'Preparation completed',
        self::STATUS_QUALITY_CHECK => 'Quality check',
        self::STATUS_READY_FOR_PACKAGING => 'Ready for packaging',
        self::STATUS_PACKAGED => 'Packaged',
        self::STATUS_READY_FOR_COLLECTION => 'Ready for collection',
        self::STATUS_READY_FOR_DISPATCH => 'Ready for dispatch',
        self::STATUS_COMPLETED => 'Completed',
        self::STATUS_CANCELLED => 'Cancelled',
    ];

    /** Backend-enforced production lifecycle. */
    public const TRANSITIONS = [
        self::STATUS_QUEUED => [self::STATUS_ACCEPTED, self::STATUS_CANCELLED],
        self::STATUS_ACCEPTED => [self::STATUS_PREPARING, self::STATUS_CANCELLED],
        self::STATUS_PREPARING => [self::STATUS_PREPARATION_COMPLETED, self::STATUS_CANCELLED],
        self::STATUS_PREPARATION_COMPLETED => [self::STATUS_QUALITY_CHECK, self::STATUS_PREPARING, self::STATUS_CANCELLED],
        self::STATUS_QUALITY_CHECK => [self::STATUS_READY_FOR_PACKAGING, self::STATUS_PREPARING, self::STATUS_CANCELLED],
        self::STATUS_READY_FOR_PACKAGING => [self::STATUS_PACKAGED, self::STATUS_CANCELLED],
        self::STATUS_PACKAGED => [self::STATUS_READY_FOR_COLLECTION, self::STATUS_READY_FOR_DISPATCH, self::STATUS_CANCELLED],
        self::STATUS_READY_FOR_COLLECTION => [self::STATUS_COMPLETED, self::STATUS_CANCELLED],
        self::STATUS_READY_FOR_DISPATCH => [self::STATUS_CANCELLED],
        self::STATUS_COMPLETED => [],
        self::STATUS_CANCELLED => [],
    ];

    public const FULFILMENT_PICKUP = 'pickup';
    public const FULFILMENT_COLLECTION = 'collection';
    public const FULFILMENT_DELIVERY = 'delivery';
    public const FULFILMENT_SERVICE = 'service';

    public const DISPATCH_AWAITING = 'awaiting_dispatch';
    public const DISPATCH_ASSIGNED = 'assigned';
    public const DISPATCH_COLLECTED = 'collected_by_driver';
    public const DISPATCH_IN_TRANSIT = 'in_transit';
    public const DISPATCH_DELIVERED = 'delivered';
    public const DISPATCH_FAILED = 'failed';

    public const DISPATCH_LABELS = [
        self::DISPATCH_AWAITING => 'Awaiting dispatch',
        self::DISPATCH_ASSIGNED => 'Assigned',
        self::DISPATCH_COLLECTED => 'Collected by delivery staff',
        self::DISPATCH_IN_TRANSIT => 'In transit',
        self::DISPATCH_DELIVERED => 'Delivered',
        self::DISPATCH_FAILED => 'Failed delivery',
    ];

    public const DISPATCH_TRANSITIONS = [
        self::DISPATCH_AWAITING => [self::DISPATCH_ASSIGNED, self::DISPATCH_FAILED],
        self::DISPATCH_ASSIGNED => [self::DISPATCH_COLLECTED, self::DISPATCH_AWAITING, self::DISPATCH_FAILED],
        self::DISPATCH_COLLECTED => [self::DISPATCH_IN_TRANSIT, self::DISPATCH_FAILED],
        self::DISPATCH_IN_TRANSIT => [self::DISPATCH_DELIVERED, self::DISPATCH_FAILED],
        self::DISPATCH_DELIVERED => [],
        self::DISPATCH_FAILED => [self::DISPATCH_AWAITING],
    ];

    protected function casts(): array
    {
        return [
            'fulfilment_date' => 'date',
            'required_ready_at' => 'datetime',
            'has_safety_warnings' => 'boolean',
            'requires_review' => 'boolean',
            'safety_critical_count' => 'integer',
            'accepted_at' => 'datetime',
            'preparation_started_at' => 'datetime',
            'preparation_completed_at' => 'datetime',
            'quality_checked_at' => 'datetime',
            'packaging_started_at' => 'datetime',
            'packaged_at' => 'datetime',
            'ready_at' => 'datetime',
            'collected_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'dispatch_assigned_at' => 'datetime',
            'driver_accepted_at' => 'datetime',
            'driver_arrived_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'delivery_completed_at' => 'datetime',
            'delivery_failed_at' => 'datetime',
            'snapshot' => 'array',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(ProductionJobItem::class)->orderBy('position')->orderBy('id');
    }

    public function warnings(): HasMany
    {
        return $this->hasMany(ProductionJobDietaryWarning::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(ProductionJobEvent::class)->latest('id');
    }

    public function packageChecks(): HasMany
    {
        return $this->hasMany(ProductionPackageCheck::class);
    }

    public function sourceOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'source_order_id');
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function deliveryZone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class);
    }

    public function assignedStaff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_staff_id');
    }

    public function dispatchAssignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispatch_assigned_to');
    }

    /** Phase 24: the operational driver record carrying this delivery. */
    public function driverProfile(): BelongsTo
    {
        return $this->belongsTo(DriverProfile::class, 'driver_profile_id');
    }

    /** Phase 24: the vehicle recorded for this delivery, when one was chosen. */
    public function deliveryVehicle(): BelongsTo
    {
        return $this->belongsTo(DeliveryVehicle::class, 'delivery_vehicle_id');
    }

    /** Phase 24: append-only assignment and driver-action history. */
    public function assignmentEvents(): HasMany
    {
        return $this->hasMany(DeliveryAssignmentEvent::class)->orderBy('created_at')->orderBy('id');
    }

    /** Phase 24: the evidence recorded when the delivery was completed. */
    public function deliveryProof(): HasOne
    {
        return $this->hasOne(DeliveryProof::class);
    }

    /** Phase 24: problems reported against this delivery. */
    public function deliveryExceptions(): HasMany
    {
        return $this->hasMany(DeliveryException::class)->latest('reported_at');
    }

    /** An assignment is active until the delivery reaches a terminal state. */
    public function hasActiveAssignment(): bool
    {
        return in_array($this->dispatch_status, [
            self::DISPATCH_ASSIGNED, self::DISPATCH_COLLECTED, self::DISPATCH_IN_TRANSIT,
        ], true);
    }

    /** Phase 23: the configured station this job is assigned to, when one exists. */
    public function kitchenStation(): BelongsTo
    {
        return $this->belongsTo(KitchenStation::class, 'kitchen_station_id');
    }

    /** Phase 23: batch allocations that reference this job. */
    public function batchAllocations(): HasMany
    {
        return $this->hasMany(ProductionBatchJob::class);
    }

    public function isDelivery(): bool
    {
        return in_array($this->fulfilment_method, [self::FULFILMENT_DELIVERY], true);
    }

    public function isCollectable(): bool
    {
        return in_array($this->fulfilment_method, [self::FULFILMENT_PICKUP, self::FULFILMENT_COLLECTION, self::FULFILMENT_SERVICE], true);
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_CANCELLED], true);
    }

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    public function canTransitionDispatchTo(string $status): bool
    {
        return in_array($status, self::DISPATCH_TRANSITIONS[$this->dispatch_status] ?? [], true);
    }

    /**
     * A job is overdue once the fulfilment time it actually carries has passed
     * and the work is not ready. No lead time, opening hour or capacity rule is
     * invented: only the source module's own date/time is used.
     */
    public function isOverdue(): bool
    {
        if ($this->isTerminal() || in_array($this->status, [
            self::STATUS_PACKAGED, self::STATUS_READY_FOR_COLLECTION, self::STATUS_READY_FOR_DISPATCH,
        ], true)) {
            return false;
        }

        if ($this->required_ready_at) {
            return $this->required_ready_at->isPast();
        }

        return $this->fulfilment_date !== null
            && $this->fulfilment_date->lt(now()->startOfDay());
    }

    public function hasUnacknowledgedCriticalWarnings(): bool
    {
        return $this->warnings()
            ->where('severity', ProductionJobDietaryWarning::SEVERITY_SAFETY_CRITICAL)
            ->whereNull('acknowledged_at')
            ->exists();
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', self::ACTIVE_STATUSES);
    }

    public function scopeForSourceType(Builder $query, string $sourceType): Builder
    {
        return $query->where('source_type', $sourceType);
    }
}
