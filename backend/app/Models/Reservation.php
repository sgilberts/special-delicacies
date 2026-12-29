<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 15 — a restaurant reservation or venue booking.
 *
 * Reservation status and payment status are deliberately separate: a booking
 * can await a verified deposit while its resource is only temporarily held.
 */
#[Fillable([
    'reference', 'access_token_hash', 'reservation_category_id', 'customer_id', 'organisation_id',
    'created_by_user_id', 'resource_mode', 'status', 'payment_status', 'party_size', 'starts_at', 'ends_at',
    'contact_name', 'contact_phone', 'contact_email', 'special_requests', 'internal_notes',
    'price_total', 'price_breakdown', 'currency', 'deposit_percentage', 'deposit_required', 'amount_paid',
    'hold_expires_at', 'idempotency_key', 'quotation_id', 'submitted_at', 'reviewed_at', 'confirmed_at',
    'cancelled_at', 'completed_at', 'expired_at', 'decision_reason', 'cancellation_reason',
])]
class Reservation extends Model
{
    use HasFactory;

    public const MODE_TABLE = 'table';
    public const MODE_SEATING_AREA = 'seating_area';
    public const MODE_VENUE = 'venue';

    public const STATUS_PENDING = 'pending';
    public const STATUS_AWAITING_PAYMENT = 'awaiting_payment';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_DECLINED = 'declined';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_COMPLETED = 'completed';

    public const PAYMENT_NOT_REQUIRED = 'not_required';
    public const PAYMENT_PENDING = 'pending';
    public const PAYMENT_DEPOSIT_PAID = 'deposit_paid';
    public const PAYMENT_PAID = 'paid';

    /** Statuses whose allocations occupy the resource. */
    public const BLOCKING_STATUSES = [self::STATUS_CONFIRMED, self::STATUS_COMPLETED];

    public const TERMINAL_STATUSES = [self::STATUS_DECLINED, self::STATUS_CANCELLED, self::STATUS_EXPIRED, self::STATUS_COMPLETED];

    /**
     * Outcomes after which no money is due. `completed` is deliberately absent:
     * finishing the service does not settle its invoice.
     */
    public const NOT_PAYABLE_STATUSES = [self::STATUS_DECLINED, self::STATUS_CANCELLED, self::STATUS_EXPIRED];

    /**
     * Allowed lifecycle transitions. `completed` is reachable only from
     * `confirmed`, so a new or merely accepted booking can never be marked
     * completed directly.
     *
     * @var array<string, array<int, string>>
     */
    public const TRANSITIONS = [
        self::STATUS_PENDING => [self::STATUS_AWAITING_PAYMENT, self::STATUS_CONFIRMED, self::STATUS_DECLINED, self::STATUS_CANCELLED, self::STATUS_EXPIRED],
        self::STATUS_AWAITING_PAYMENT => [self::STATUS_CONFIRMED, self::STATUS_DECLINED, self::STATUS_CANCELLED, self::STATUS_EXPIRED],
        self::STATUS_CONFIRMED => [self::STATUS_COMPLETED, self::STATUS_CANCELLED],
        self::STATUS_COMPLETED => [],
        self::STATUS_DECLINED => [],
        self::STATUS_CANCELLED => [],
        self::STATUS_EXPIRED => [],
    ];

    protected function casts(): array
    {
        return [
            'party_size' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'price_total' => 'decimal:2',
            'price_breakdown' => 'array',
            'deposit_percentage' => 'decimal:2',
            'deposit_required' => 'decimal:2',
            'amount_paid' => 'decimal:2',
            'hold_expires_at' => 'datetime',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'completed_at' => 'datetime',
            'expired_at' => 'datetime',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ReservationCategory::class, 'reservation_category_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(CommercialDocument::class, 'quotation_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(ReservationAllocation::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(ReservationStatusEvent::class)->orderBy('created_at')->orderBy('id');
    }

    public function depositChanges(): HasMany
    {
        return $this->hasMany(ReservationDepositChange::class)->orderBy('created_at')->orderBy('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class)->orderBy('created_at');
    }

    /** Invoices prepared for this reservation through the commercial-document ledger. */
    public function invoices(): HasMany
    {
        return $this->hasMany(CommercialDocument::class)->where('document_type', CommercialDocument::TYPE_INVOICE);
    }

    /** Whether the customer may still pay what the reservation's invoice says is owed. */
    public function acceptsPayment(): bool
    {
        return ! in_array($this->status, self::NOT_PAYABLE_STATUSES, true);
    }

    /**
     * Close a payment hold that has already run out, before a late payment is
     * counted: the resource may have been reallocated since.
     */
    public function expireLapsedHold(): void
    {
        if ($this->status === self::STATUS_AWAITING_PAYMENT && $this->hold_expires_at?->isPast()) {
            $this->forceFill(['status' => self::STATUS_EXPIRED, 'expired_at' => now(), 'hold_expires_at' => null])->save();
        }
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL_STATUSES, true);
    }

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    public function holdIsLive(): bool
    {
        return $this->status === self::STATUS_AWAITING_PAYMENT
            && $this->hold_expires_at !== null
            && $this->hold_expires_at->isFuture();
    }

    /** Does this reservation currently occupy its resources? */
    public function isBlocking(): bool
    {
        return in_array($this->status, self::BLOCKING_STATUSES, true) || $this->holdIsLive();
    }

    public function isMultiDay(): bool
    {
        return $this->starts_at->toDateString() !== $this->ends_at->toDateString();
    }

    public function scopeBlocking(Builder $query): Builder
    {
        return $query->where(function (Builder $inner): void {
            $inner->whereIn('status', self::BLOCKING_STATUSES)
                ->orWhere(function (Builder $held): void {
                    $held->where('status', self::STATUS_AWAITING_PAYMENT)
                        ->where('hold_expires_at', '>', now());
                });
        });
    }

    public function scopeVenue(Builder $query): Builder
    {
        return $query->where('resource_mode', self::MODE_VENUE);
    }
}
