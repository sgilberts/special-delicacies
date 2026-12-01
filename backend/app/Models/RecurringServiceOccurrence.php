<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 26 — one planned service event under a recurring plan.
 *
 * The occurrence is the idempotency boundary: `occurrence_key` is unique, so
 * repeated or concurrent scheduler runs can never create the same event twice.
 * The occurrence keeps its own price and quantity snapshot even after the plan
 * is amended, and links to the ordinary order that fulfils it.
 */
#[Fillable([
    'reference', 'occurrence_key', 'service_contract_id', 'recurring_service_plan_id',
    'organisation_id', 'service_contract_location_id', 'service_date', 'meal_type',
    'menu_item_id', 'menu_name', 'planned_quantity', 'requested_quantity', 'confirmed_quantity',
    'dietary_breakdown', 'unit_price', 'price_version', 'currency', 'confirmation_status',
    'confirmation_deadline', 'operational_status', 'confirmed_by_user_id',
    'confirmed_by_customer_id', 'confirmed_at', 'order_id', 'order_generated_at',
    'production_job_id', 'commercial_document_id', 'cancelled_at', 'cancellation_reason',
    'exception_note',
])]
class RecurringServiceOccurrence extends Model
{
    public const CONFIRMATION_PENDING = 'pending';
    public const CONFIRMATION_CONFIRMED = 'confirmed';

    public const OPERATIONAL_SCHEDULED = 'scheduled';
    public const OPERATIONAL_CONFIRMED = 'confirmed';
    public const OPERATIONAL_ORDER_GENERATED = 'order_generated';
    public const OPERATIONAL_CANCELLED = 'cancelled';
    public const OPERATIONAL_MISSED = 'missed';
    public const OPERATIONAL_EXCEPTION = 'exception';

    protected function casts(): array
    {
        return [
            'service_date' => 'date',
            'dietary_breakdown' => 'array',
            'unit_price' => 'decimal:2',
            'planned_quantity' => 'integer',
            'requested_quantity' => 'integer',
            'confirmed_quantity' => 'integer',
            'price_version' => 'integer',
            'confirmation_deadline' => 'datetime',
            'confirmed_at' => 'datetime',
            'order_generated_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(ServiceContract::class, 'service_contract_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(RecurringServicePlan::class, 'recurring_service_plan_id');
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(ServiceContractLocation::class, 'service_contract_location_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(RecurringServiceOccurrenceEvent::class);
    }

    public function effectiveQuantity(): int
    {
        return (int) ($this->confirmed_quantity ?? $this->requested_quantity ?? $this->planned_quantity);
    }

    public function isConfirmed(): bool
    {
        return $this->confirmation_status === self::CONFIRMATION_CONFIRMED;
    }
}
