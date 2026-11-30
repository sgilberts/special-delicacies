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
    'reference', 'title', 'programme', 'week_start', 'week_end', 'service_dates', 'status', 'visibility',
    'order_cutoff_at', 'notes', 'publication_notes', 'created_by', 'updated_by', 'published_at', 'archived_at',
])]
class WeeklyMenu extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_ARCHIVED = 'archived';

    public const VISIBILITY_ALL = 'all_corporate';
    public const VISIBILITY_RESTRICTED = 'restricted';

    /** Phase 14 (P14.4): the same publication wrapper serves two programmes. */
    public const PROGRAMME_CORPORATE = 'corporate';
    public const PROGRAMME_SCHOOL = 'school';
    public const PROGRAMMES = [self::PROGRAMME_CORPORATE, self::PROGRAMME_SCHOOL];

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
            'service_dates' => 'array',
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

    /** Phase 14 (P14.4): school weekly meal orders placed from this menu. */
    public function schoolOrders(): HasMany
    {
        return $this->hasMany(SchoolMealOrder::class);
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

        // Phase 14 (P14.4): a school never sees a corporate menu and vice
        // versa, even when both are published with all-organisation visibility.
        if ($this->programme !== self::programmeFor($organisation)) {
            return false;
        }

        if ($this->visibility === self::VISIBILITY_ALL) {
            return true;
        }

        return $this->organisations()->whereKey($organisation->id)->exists();
    }

    /** The menu programme an organisation belongs to. */
    public static function programmeFor(Organisation $organisation): string
    {
        return $organisation->isSchool() ? self::PROGRAMME_SCHOOL : self::PROGRAMME_CORPORATE;
    }

    /**
     * The explicit service dates of the menu. A menu saved before P14.4 has no
     * explicit list, so its week range is used, preserving earlier behaviour.
     *
     * @return array<int, string>
     */
    public function serviceDateList(): array
    {
        $dates = is_array($this->service_dates) ? $this->service_dates : [];
        $dates = array_values(array_unique(array_filter(array_map(
            fn ($date) => is_string($date) ? substr($date, 0, 10) : null,
            $dates,
        ))));
        sort($dates);

        if ($dates !== []) {
            return $dates;
        }

        $dates = [];
        if ($this->week_start && $this->week_end) {
            for ($cursor = $this->week_start->copy(); $cursor->lte($this->week_end); $cursor->addDay()) {
                $dates[] = $cursor->toDateString();
            }
        }

        return $dates;
    }

    public function servesDate(string $date): bool
    {
        return in_array($date, $this->serviceDateList(), true);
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

    public function scopeProgramme(Builder $query, string $programme): Builder
    {
        return $query->where('programme', $programme);
    }
}
