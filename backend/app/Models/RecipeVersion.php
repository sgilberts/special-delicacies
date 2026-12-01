<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/**
 * Phase 22 — one immutable, numbered recipe version.
 *
 * R4: editing an approved recipe forks a new draft version; the approved version
 * is never updated. R3: approval is independent of the author and submitter.
 * R15: allergens and dietary claims carry an explicit verification state.
 */
#[Fillable([
    'recipe_id',
    'version_number',
    'status',
    'yield_quantity',
    'yield_unit_id',
    'portion_count',
    'preparation_minutes',
    'cooking_minutes',
    'notes',
    'contains_allergens',
    'allergens_verified',
    'dietary_tags',
    'vegetarian_status',
    'vegan_status',
    'handling_notes',
    'author_id',
    'submitted_by',
    'submitted_at',
    'approved_by',
    'approved_at',
    'rejected_by',
    'rejected_at',
    'rejection_reason',
])]
class RecipeVersion extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_SUBMITTED,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
    ];

    public const STATUS_LABELS = [
        self::STATUS_DRAFT => 'Draft',
        self::STATUS_SUBMITTED => 'Awaiting approval',
        self::STATUS_APPROVED => 'Approved',
        self::STATUS_REJECTED => 'Rejected',
    ];

    /** The 14 recognised allergen groups (R15). */
    public const ALLERGENS = [
        'celery', 'cereals_containing_gluten', 'crustaceans', 'eggs', 'fish',
        'lupin', 'milk', 'molluscs', 'mustard', 'nuts', 'peanuts',
        'sesame', 'soya', 'sulphites',
    ];

    public const DIETARY_TAGS = [
        'vegetarian', 'vegan', 'gluten_free', 'dairy_free', 'nut_free',
        'halal', 'kosher', 'low_sugar',
    ];

    public const TRI_STATE_UNKNOWN = 'unknown';
    public const TRI_STATE_YES = 'yes';
    public const TRI_STATE_NO = 'no';

    public const TRI_STATES = [self::TRI_STATE_UNKNOWN, self::TRI_STATE_YES, self::TRI_STATE_NO];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'yield_quantity' => 'decimal:3',
            'portion_count' => 'integer',
            'preparation_minutes' => 'integer',
            'cooking_minutes' => 'integer',
            'contains_allergens' => 'array',
            'allergens_verified' => 'boolean',
            'dietary_tags' => 'array',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (RecipeVersion $version): void {
            if ($version->getOriginal('status') === self::STATUS_APPROVED) {
                throw new RuntimeException('An approved recipe version is immutable. Open a new draft version instead.');
            }
        });

        static::deleting(function (RecipeVersion $version): void {
            if ($version->status === self::STATUS_APPROVED) {
                throw new RuntimeException('An approved recipe version cannot be deleted.');
            }
        });
    }

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }

    public function yieldUnit(): BelongsTo
    {
        return $this->belongsTo(StockUnit::class, 'yield_unit_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function ingredients(): HasMany
    {
        return $this->hasMany(RecipeIngredient::class)->orderBy('sort_order')->orderBy('id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(RecipeStep::class)->orderBy('step_number');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(RecipeApproval::class)->orderByDesc('id');
    }

    public function costSnapshots(): HasMany
    {
        return $this->hasMany(RecipeCostSnapshot::class)->orderByDesc('id');
    }

    public function isEditable(): bool
    {
        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_REJECTED], true);
    }

    /** R15: an unverified list is never presented as "contains none". */
    public function allergenStatement(): string
    {
        if (! $this->allergens_verified) {
            return 'Allergen information not verified';
        }

        $allergens = $this->contains_allergens ?? [];

        return $allergens === []
            ? 'Verified: no listed allergens'
            : 'Verified: contains '.implode(', ', array_map(
                fn (string $allergen) => str_replace('_', ' ', $allergen),
                $allergens
            ));
    }
}
