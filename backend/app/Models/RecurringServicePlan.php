<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 26 — a recurring meal commitment inside a contract.
 *
 * A plan defines what is served, how often, at which contract location and at
 * which agreed price. Its terms are versioned: an approved amendment bumps
 * `version`, and every occurrence keeps the price version it was generated with.
 */
#[Fillable([
    'reference', 'service_contract_id', 'organisation_id', 'service_contract_location_id',
    'name', 'meal_type', 'menu_item_id', 'menu_name', 'dietary_notes',
    'unit_price', 'default_quantity', 'min_quantity', 'max_quantity',
    'frequency', 'service_days', 'excluded_dates', 'start_date', 'end_date',
    'confirmation_cutoff_hours', 'billing_frequency', 'status', 'version',
    'created_by', 'updated_by', 'activated_at', 'paused_at', 'completed_at',
    'terminated_at', 'termination_reason',
])]
class RecurringServicePlan extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_TERMINATED = 'terminated';

    public const STATUSES = [
        self::STATUS_DRAFT, self::STATUS_ACTIVE, self::STATUS_PAUSED,
        self::STATUS_COMPLETED, self::STATUS_SUSPENDED, self::STATUS_TERMINATED,
    ];

    public const FREQ_DAILY = 'daily';
    public const FREQ_WEEKDAYS = 'weekdays';
    public const FREQ_WEEKLY = 'weekly';
    public const FREQ_MONTHLY = 'monthly';
    public const FREQ_EXPLICIT = 'explicit_dates';

    public const FREQUENCIES = [
        self::FREQ_DAILY, self::FREQ_WEEKDAYS, self::FREQ_WEEKLY,
        self::FREQ_MONTHLY, self::FREQ_EXPLICIT,
    ];

    public const MEAL_BREAKFAST = 'breakfast';
    public const MEAL_LUNCH = 'lunch';
    public const MEAL_DINNER = 'dinner';
    public const MEAL_SNACK = 'snack';
    public const MEAL_OTHER = 'other';

    public const MEAL_TYPES = [self::MEAL_BREAKFAST, self::MEAL_LUNCH, self::MEAL_DINNER, self::MEAL_SNACK, self::MEAL_OTHER];

    public const TRANSITIONS = [
        self::STATUS_DRAFT => [self::STATUS_ACTIVE, self::STATUS_TERMINATED],
        self::STATUS_ACTIVE => [self::STATUS_PAUSED, self::STATUS_SUSPENDED, self::STATUS_COMPLETED, self::STATUS_TERMINATED],
        self::STATUS_PAUSED => [self::STATUS_ACTIVE, self::STATUS_COMPLETED, self::STATUS_TERMINATED],
        self::STATUS_SUSPENDED => [self::STATUS_ACTIVE, self::STATUS_TERMINATED],
        self::STATUS_COMPLETED => [],
        self::STATUS_TERMINATED => [],
    ];

    protected function casts(): array
    {
        return [
            'service_days' => 'array',
            'excluded_dates' => 'array',
            'start_date' => 'date',
            'end_date' => 'date',
            'unit_price' => 'decimal:2',
            'default_quantity' => 'integer',
            'min_quantity' => 'integer',
            'max_quantity' => 'integer',
            'confirmation_cutoff_hours' => 'integer',
            'version' => 'integer',
            'activated_at' => 'datetime',
            'paused_at' => 'datetime',
            'completed_at' => 'datetime',
            'terminated_at' => 'datetime',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(ServiceContract::class, 'service_contract_id');
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(ServiceContractLocation::class, 'service_contract_location_id');
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }

    public function occurrences(): HasMany
    {
        return $this->hasMany(RecurringServiceOccurrence::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(RecurringServicePlanEvent::class);
    }

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }
}
