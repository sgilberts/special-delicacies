<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Phase 12 — a one-off event catering or bulk-order request.
 *
 * The request is the intake record. It never stores money: quotation, invoice,
 * payment schedule and payments all live in the existing commercial document
 * and payment allocation architecture and are linked by id.
 */
#[Fillable([
    'reference', 'access_token_hash', 'request_type', 'status', 'customer_id', 'organisation_id',
    'submitted_by_customer_id', 'event_name', 'event_type', 'event_date', 'service_time', 'guest_count',
    'venue_name', 'venue_address', 'area', 'fulfilment_method', 'delivery_zone_id', 'contact_name',
    'contact_phone', 'contact_email', 'additional_info', 'special_instructions', 'internal_notes',
    'assigned_staff_id', 'clarification_message', 'decline_reason', 'idempotency_key', 'quotation_id',
    'invoice_id', 'order_id', 'submitted_at', 'reviewed_at', 'quoted_at', 'approved_at', 'confirmed_at',
    'completed_at', 'cancelled_at',
])]
class CateringRequest extends Model
{
    public const TYPE_EVENT = 'event';
    public const TYPE_BULK = 'bulk';

    public const FULFILMENT_DELIVERY = 'delivery';
    public const FULFILMENT_COLLECTION = 'collection';

    public const STATUS_RECEIVED = 'received';
    public const STATUS_UNDER_REVIEW = 'under_review';
    public const STATUS_AWAITING_CLARIFICATION = 'awaiting_clarification';
    public const STATUS_QUOTATION_PREPARATION = 'quotation_preparation';
    public const STATUS_QUOTATION_ISSUED = 'quotation_issued';
    public const STATUS_AWAITING_PAYMENT = 'awaiting_payment';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_DECLINED = 'declined';
    public const STATUS_CANCELLED = 'cancelled';

    /** Permitted request-level transitions. Terminal states map to an empty list. */
    public const TRANSITIONS = [
        self::STATUS_RECEIVED => [self::STATUS_UNDER_REVIEW, self::STATUS_CANCELLED],
        self::STATUS_UNDER_REVIEW => [self::STATUS_AWAITING_CLARIFICATION, self::STATUS_QUOTATION_PREPARATION, self::STATUS_DECLINED, self::STATUS_CANCELLED],
        self::STATUS_AWAITING_CLARIFICATION => [self::STATUS_UNDER_REVIEW, self::STATUS_QUOTATION_PREPARATION, self::STATUS_DECLINED, self::STATUS_CANCELLED],
        self::STATUS_QUOTATION_PREPARATION => [self::STATUS_QUOTATION_ISSUED, self::STATUS_DECLINED, self::STATUS_CANCELLED],
        self::STATUS_QUOTATION_ISSUED => [self::STATUS_QUOTATION_PREPARATION, self::STATUS_AWAITING_PAYMENT, self::STATUS_DECLINED, self::STATUS_CANCELLED],
        self::STATUS_AWAITING_PAYMENT => [self::STATUS_QUOTATION_PREPARATION, self::STATUS_CONFIRMED, self::STATUS_DECLINED, self::STATUS_CANCELLED],
        self::STATUS_CONFIRMED => [self::STATUS_IN_PROGRESS, self::STATUS_CANCELLED],
        self::STATUS_IN_PROGRESS => [self::STATUS_COMPLETED, self::STATUS_CANCELLED],
        self::STATUS_COMPLETED => [],
        self::STATUS_DECLINED => [],
        self::STATUS_CANCELLED => [],
    ];

    protected function casts(): array
    {
        return [
            'event_date' => 'date',
            'guest_count' => 'integer',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'quoted_at' => 'datetime',
            'approved_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(CateringRequestItem::class)->orderBy('position')->orderBy('id');
    }

    /** The clarification conversation: the restaurant's questions and the customer's replies. */
    public function clarifications(): HasMany
    {
        return $this->hasMany(CateringClarificationMessage::class, 'catering_request_id')
            ->orderBy('created_at')
            ->orderBy('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(CateringRequestEvent::class)->orderBy('created_at')->orderBy('id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'submitted_by_customer_id');
    }

    public function assignedStaff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_staff_id');
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(CommercialDocument::class, 'quotation_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(CommercialDocument::class, 'invoice_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function detail(): HasOne
    {
        return $this->hasOne(CateringOrderDetail::class);
    }

    /** Every quotation raised for this request, oldest first (revision trail). */
    public function quotations(): HasMany
    {
        return $this->hasMany(CommercialDocument::class, 'catering_request_id')
            ->where('document_type', CommercialDocument::TYPE_QUOTATION)
            ->orderBy('catering_revision')
            ->orderBy('id');
    }

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_DECLINED, self::STATUS_CANCELLED], true);
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNotIn('status', [self::STATUS_COMPLETED, self::STATUS_DECLINED, self::STATUS_CANCELLED]);
    }
}
