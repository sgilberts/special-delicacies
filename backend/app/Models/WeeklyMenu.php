<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 13 — a published weekly corporate menu.
 *
 * The menu is a publication wrapper around existing menu items. Items carry
 * their own name, description, image and unit price snapshot so a later
 * restaurant menu edit never rewrites an accepted weekly meal order.
 */
#[Fillable([
    'reference', 'title', 'week_start', 'week_end', 'status', 'visibility', 'order_cutoff_at',
    'notes', 'created_by', 'updated_by', 'published_at', 'archived_at',
])]
class WeeklyMenu extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_ARCHIVED = 'archived';

    public const VISIBILITY_ALL = 'all_corporate';
    public const VISIBILITY_RESTRICTED = 'restricted';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_PUBLISHED, self::STATUS_ARCHIVED];
    public const VISIBILITIES = [self::VISIBILITY_ALL, self::VISIBILITY_RESTRICTED];

    /** Permitted publication transitions. Archived is terminal for editing. */
    public const TRANSITIONS = [
        self::STATUS_DRAFT => [self::STATUS_PUBLISHED, self::STATUS_ARCHIVED],
        self::STATUS_PUBLISHED => [self::STATUS_DRAFT, self::STATUS_ARCHIVED],
        self::STATUS_ARCHIVED => [self::STATUS_DRAFT],
    ];

    protected function casts(): array
    {
        return [
            'week_start' => 'date',
            'week_end' => 'date',
            'order_cutoff_at' => 'datetime',
            'published_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(WeeklyMenuItem::class)->orderBy('position')->orderBy('id');
    }

    public function organisations(): BelongsToMany
    {
        return $this->belongsToMany(Organisation::class, 'weekly_menu_organisations')->withTimestamps();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function corporateOrders(): HasMany
    {
        return $this->hasMany(CorporateMealOrder::class);
    }

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    /** Whether the organisation may browse and order from this menu. */
    public function isAvailableTo(Organisation $organisation): bool
    {
        if (! $this->isPublished()) {
            return false;
        }

        if ($this->visibility === self::VISIBILITY_ALL) {
            return true;
        }

        return $this->organisations()->whereKey($organisation->id)->exists();
    }

    /** Whether the order cutoff has already passed (no cutoff means no restriction). */
    public function cutoffPassed(): bool
    {
        return $this->order_cutoff_at !== null && $this->order_cutoff_at->isPast();
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }
}
