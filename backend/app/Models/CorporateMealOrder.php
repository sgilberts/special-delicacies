<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 13 — a corporate weekly meal order.
 *
 * This record is the organisation-scoped intake and approval trail. It stores
 * no financial ledger of its own: an approved record creates an ordinary
 * `orders` row, and quotations, invoices, payments and credit stay in the
 * existing commercial-document and payment-allocation architecture.
 */
#[Fillable([
    'reference', 'organisation_id', 'weekly_menu_id', 'submitted_by_customer_id', 'approved_by_customer_id',
    'rejected_by_customer_id', 'status', 'approval_required', 'fulfilment_method', 'delivery_zone_id',
    'delivery_address', 'contact_name', 'contact_phone', 'contact_email', 'notes', 'internal_notes',
    'subtotal', 'delivery_fee', 'total', 'currency', 'assigned_staff_id', 'idempotency_key',
    'rejection_reason', 'submitted_at', 'approved_at', 'rejected_at', 'cancelled_at', 'order_created_at',
    'order_id', 'quotation_id', 'invoice_id',
])]
class CorporateMealOrder extends Model
{
    public const STATUS_PENDING_APPROVAL = 'pending_approval';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_CANCELLED = 'cancelled';

    public const FULFILMENT_DELIVERY = 'delivery';
    public const FULFILMENT_COLLECTION = 'collection';

    public const STATUSES = [
        self::STATUS_PENDING_APPROVAL, self::STATUS_APPROVED, self::STATUS_REJECTED, self::STATUS_CANCELLED,
    ];

    protected function casts(): array
    {
        return [
            'approval_required' => 'boolean',
            'subtotal' => 'decimal:2',
            'delivery_fee' => 'decimal:2',
            'total' => 'decimal:2',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'order_created_at' => 'datetime',
        ];
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function weeklyMenu(): BelongsTo
    {
        return $this->belongsTo(WeeklyMenu::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'submitted_by_customer_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'approved_by_customer_id');
    }

    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'rejected_by_customer_id');
    }

    public function assignedStaff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_staff_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(CommercialDocument::class, 'quotation_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(CommercialDocument::class, 'invoice_id');
    }

    public function days(): HasMany
    {
        return $this->hasMany(CorporateMealOrderDay::class)->orderBy('service_date')->orderBy('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(CorporateMealOrderEvent::class)->orderBy('created_at')->orderBy('id');
    }

    public function isPendingApproval(): bool
    {
        return $this->status === self::STATUS_PENDING_APPROVAL;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING_APPROVAL, self::STATUS_APPROVED], true);
    }

    public function scopeForOrganisation(Builder $query, int $organisationId): Builder
    {
        return $query->where('organisation_id', $organisationId);
    }
}
