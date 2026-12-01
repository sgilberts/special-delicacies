<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 22 — a global restaurant recipe.
 *
 * R1: recipes are global; stock is still evaluated per location. R2: `status`
 * follows the newest version and "active" is derived, never stored. R17: a
 * recipe is archived, never deleted.
 */
#[Fillable([
    'reference',
    'recipe_category_id',
    'menu_item_id',
    'name',
    'description',
    'scope',
    'status',
    'current_version_id',
    'archived_at',
    'archive_reason',
    'created_by',
])]
class Recipe extends Model
{
    public const SCOPE_GLOBAL = 'global';

    public const STATUS_DRAFT = 'draft';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_SUBMITTED,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_ARCHIVED,
    ];

    public const STATUS_LABELS = [
        self::STATUS_DRAFT => 'Draft',
        self::STATUS_SUBMITTED => 'Awaiting approval',
        self::STATUS_APPROVED => 'Approved',
        self::STATUS_REJECTED => 'Rejected',
        self::STATUS_ARCHIVED => 'Archived',
    ];

    protected function casts(): array
    {
        return [
            'archived_at' => 'datetime',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(RecipeCategory::class, 'recipe_category_id');
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class, 'menu_item_id');
    }

    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(RecipeVersion::class, 'current_version_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(RecipeVersion::class)->orderByDesc('version_number');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * R2: operationally active means an approved current version linked to a
     * menu item. A newer draft does not deactivate the approved version.
     */
    public function isActive(): bool
    {
        return $this->status !== self::STATUS_ARCHIVED
            && $this->current_version_id !== null
            && $this->menu_item_id !== null
            && $this->currentVersion?->status === RecipeVersion::STATUS_APPROVED;
    }

    public function scopeNotArchived(Builder $query): Builder
    {
        return $query->where('status', '!=', self::STATUS_ARCHIVED);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNotNull('current_version_id')
            ->whereNotNull('menu_item_id')
            ->where('status', '!=', self::STATUS_ARCHIVED);
    }

    public function scopeForMenuItem(Builder $query, int $menuItemId): Builder
    {
        return $query->where('menu_item_id', $menuItemId)->where('status', '!=', self::STATUS_ARCHIVED);
    }
}
