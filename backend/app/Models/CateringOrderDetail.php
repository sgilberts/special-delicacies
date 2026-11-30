<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 12 — catering production and fulfilment detail for a confirmed order.
 *
 * The order's own status remains canonical for operational views; this row
 * carries the finer catering stage and its audited milestones.
 */
#[Fillable([
    'catering_request_id', 'order_id', 'stage', 'assigned_staff_id', 'prep_notes',
    'quality_checked_at', 'quality_checked_by', 'packed_at', 'packed_by', 'dispatch_notes',
    'dispatched_at', 'delivered_at', 'collected_at', 'completed_at', 'cancelled_reason',
])]
class CateringOrderDetail extends Model
{
    public const STAGE_PLANNING = 'production_planning';
    public const STAGE_SCHEDULED = 'scheduled_for_preparation';
    public const STAGE_PREPARING = 'preparing';
    public const STAGE_QUALITY_CHECK = 'quality_check';
    public const STAGE_PACKED = 'packed';
    public const STAGE_READY_COLLECTION = 'ready_for_collection';
    public const STAGE_READY_DISPATCH = 'ready_for_dispatch';
    public const STAGE_DISPATCHED = 'dispatched';
    public const STAGE_DELIVERED = 'delivered';
    public const STAGE_COLLECTED = 'collected';
    public const STAGE_COMPLETED = 'completed';
    public const STAGE_CANCELLED = 'cancelled';

    public const TRANSITIONS = [
        self::STAGE_PLANNING => [self::STAGE_SCHEDULED, self::STAGE_CANCELLED],
        self::STAGE_SCHEDULED => [self::STAGE_PREPARING, self::STAGE_CANCELLED],
        self::STAGE_PREPARING => [self::STAGE_QUALITY_CHECK, self::STAGE_CANCELLED],
        self::STAGE_QUALITY_CHECK => [self::STAGE_PACKED, self::STAGE_PREPARING, self::STAGE_CANCELLED],
        self::STAGE_PACKED => [self::STAGE_READY_COLLECTION, self::STAGE_READY_DISPATCH, self::STAGE_CANCELLED],
        self::STAGE_READY_COLLECTION => [self::STAGE_COLLECTED, self::STAGE_CANCELLED],
        self::STAGE_READY_DISPATCH => [self::STAGE_DISPATCHED, self::STAGE_CANCELLED],
        self::STAGE_DISPATCHED => [self::STAGE_DELIVERED, self::STAGE_CANCELLED],
        self::STAGE_DELIVERED => [self::STAGE_COMPLETED],
        self::STAGE_COLLECTED => [self::STAGE_COMPLETED],
        self::STAGE_COMPLETED => [],
        self::STAGE_CANCELLED => [],
    ];

    protected function casts(): array
    {
        return [
            'quality_checked_at' => 'datetime',
            'packed_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'delivered_at' => 'datetime',
            'collected_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(CateringRequest::class, 'catering_request_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function assignedStaff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_staff_id');
    }

    public function canTransitionTo(string $stage): bool
    {
        return in_array($stage, self::TRANSITIONS[$this->stage] ?? [], true);
    }
}
