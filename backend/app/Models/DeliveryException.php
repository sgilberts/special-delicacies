<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 24 — a reported delivery problem.
 *
 * Recording an exception has no financial consequence of its own: no refund,
 * credit or cancellation is created here. Financial outcomes stay with the
 * approved Stage 4A–4D services.
 */
#[Fillable([
    'production_job_id', 'category', 'description', 'reported_by', 'reported_at',
    'delivery_state', 'resolution_status', 'resolved_by', 'resolved_at', 'resolution_notes',
])]
class DeliveryException extends Model
{
    public const CATEGORY_CUSTOMER_UNAVAILABLE = 'customer_unavailable';
    public const CATEGORY_INCORRECT_ADDRESS = 'incorrect_address';
    public const CATEGORY_CUSTOMER_UNREACHABLE = 'customer_unreachable';
    public const CATEGORY_ACCESS_RESTRICTION = 'access_restriction';
    public const CATEGORY_AREA_ISSUE = 'area_issue';
    public const CATEGORY_VEHICLE_ISSUE = 'vehicle_issue';
    public const CATEGORY_ORDER_DAMAGE = 'order_damage';
    public const CATEGORY_CUSTOMER_REFUSAL = 'customer_refusal';
    public const CATEGORY_OTHER = 'other';

    public const CATEGORIES = [
        self::CATEGORY_CUSTOMER_UNAVAILABLE, self::CATEGORY_INCORRECT_ADDRESS,
        self::CATEGORY_CUSTOMER_UNREACHABLE, self::CATEGORY_ACCESS_RESTRICTION,
        self::CATEGORY_AREA_ISSUE, self::CATEGORY_VEHICLE_ISSUE,
        self::CATEGORY_ORDER_DAMAGE, self::CATEGORY_CUSTOMER_REFUSAL, self::CATEGORY_OTHER,
    ];

    public const CATEGORY_LABELS = [
        self::CATEGORY_CUSTOMER_UNAVAILABLE => 'Customer unavailable',
        self::CATEGORY_INCORRECT_ADDRESS => 'Incorrect or incomplete address',
        self::CATEGORY_CUSTOMER_UNREACHABLE => 'Customer unreachable',
        self::CATEGORY_ACCESS_RESTRICTION => 'Access restriction',
        self::CATEGORY_AREA_ISSUE => 'Delivery area issue',
        self::CATEGORY_VEHICLE_ISSUE => 'Vehicle or driver issue',
        self::CATEGORY_ORDER_DAMAGE => 'Order damage',
        self::CATEGORY_CUSTOMER_REFUSAL => 'Customer refusal',
        self::CATEGORY_OTHER => 'Other authorised exception',
    ];

    public const RESOLUTION_OPEN = 'open';
    public const RESOLUTION_RESOLVED = 'resolved';
    public const RESOLUTION_DISMISSED = 'dismissed';

    protected function casts(): array
    {
        return ['reported_at' => 'datetime', 'resolved_at' => 'datetime'];
    }

    public function productionJob(): BelongsTo
    {
        return $this->belongsTo(ProductionJob::class);
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('resolution_status', self::RESOLUTION_OPEN);
    }
}
