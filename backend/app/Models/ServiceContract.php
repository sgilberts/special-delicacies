<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 26 — a formal meal-service agreement with an existing organisation.
 *
 * The contract is the commercial agreement. It never replaces the order engine
 * or the commercial-document architecture: scheduled work is represented by
 * `RecurringServiceOccurrence` rows that link to ordinary orders.
 */
#[Fillable([
    'reference', 'title', 'contract_type', 'organisation_id', 'renewed_from_contract_id',
    'status', 'start_date', 'end_date', 'billing_frequency', 'price_basis', 'currency',
    'contract_value', 'payment_terms_days', 'payment_terms', 'description', 'service_scope',
    'dietary_requirements', 'service_level_commitments', 'auto_renew', 'renewal_notice_days',
    'primary_contact_name', 'primary_contact_phone', 'primary_contact_email',
    'created_by', 'submitted_by', 'submitted_at', 'approved_by', 'approved_at', 'activated_at',
    'suspended_at', 'suspension_reason', 'expired_at', 'terminated_at', 'termination_reason',
])]
class ServiceContract extends Model
{
    public const TYPE_CORPORATE = 'corporate';
    public const TYPE_SCHOOL = 'school';
    public const TYPE_CATERING = 'catering';
    public const TYPE_OTHER = 'other';

    public const TYPES = [self::TYPE_CORPORATE, self::TYPE_SCHOOL, self::TYPE_CATERING, self::TYPE_OTHER];

    public const STATUS_DRAFT = 'draft';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_TERMINATED = 'terminated';

    public const STATUSES = [
        self::STATUS_DRAFT, self::STATUS_SUBMITTED, self::STATUS_APPROVED,
        self::STATUS_ACTIVE, self::STATUS_SUSPENDED, self::STATUS_EXPIRED, self::STATUS_TERMINATED,
    ];

    public const BILLING_PER_OCCURRENCE = 'per_occurrence';
    public const BILLING_WEEKLY = 'weekly';
    public const BILLING_MONTHLY = 'monthly';

    public const BILLING_FREQUENCIES = [self::BILLING_PER_OCCURRENCE, self::BILLING_WEEKLY, self::BILLING_MONTHLY];

    public const PRICE_PER_MEAL = 'per_meal';
    public const PRICE_PER_PERSON = 'per_person';

    public const PRICE_BASES = [self::PRICE_PER_MEAL, self::PRICE_PER_PERSON];

    /**
     * Permitted lifecycle transitions (D26-02, D26-03, D26-11, D26-12).
     * Enforced by the service, never by a direct status write.
     */
    public const TRANSITIONS = [
        self::STATUS_DRAFT => [self::STATUS_SUBMITTED, self::STATUS_TERMINATED],
        self::STATUS_SUBMITTED => [self::STATUS_APPROVED, self::STATUS_DRAFT, self::STATUS_TERMINATED],
        self::STATUS_APPROVED => [self::STATUS_ACTIVE, self::STATUS_TERMINATED],
        self::STATUS_ACTIVE => [self::STATUS_SUSPENDED, self::STATUS_EXPIRED, self::STATUS_TERMINATED],
        self::STATUS_SUSPENDED => [self::STATUS_ACTIVE, self::STATUS_TERMINATED],
        self::STATUS_EXPIRED => [self::STATUS_TERMINATED],
        self::STATUS_TERMINATED => [],
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'contract_value' => 'decimal:2',
            'auto_renew' => 'boolean',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'activated_at' => 'datetime',
            'suspended_at' => 'datetime',
            'expired_at' => 'datetime',
            'terminated_at' => 'datetime',
        ];
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function locations(): HasMany
    {
        return $this->hasMany(ServiceContractLocation::class);
    }

    public function plans(): HasMany
    {
        return $this->hasMany(RecurringServicePlan::class);
    }

    public function occurrences(): HasMany
    {
        return $this->hasMany(RecurringServiceOccurrence::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(ServiceContractEvent::class);
    }

    public function amendments(): HasMany
    {
        return $this->hasMany(ServiceContractAmendment::class);
    }

    public function renewedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'renewed_from_contract_id');
    }

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    public function isServiceable(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }
}
