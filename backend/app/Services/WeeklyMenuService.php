<?php

namespace App\Services;

use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Organisation;
use App\Models\User;
use App\Models\WeeklyMenu;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Phase 13 — staff management of published weekly corporate menus.
 *
 * A weekly menu is a publication wrapper around existing menu items. Prices and
 * descriptions are snapshotted on the weekly item so accepted orders keep the
 * values they were placed at, even after the restaurant menu changes.
 */
class WeeklyMenuService
{
    public function __construct(private readonly AuditService $audit) {}

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'title' => ['required', 'string', 'min:2', 'max:150'],
            'week_start' => ['required', 'date_format:Y-m-d'],
            'week_end' => ['required', 'date_format:Y-m-d', 'after_or_equal:week_start'],
            'visibility' => ['nullable', 'in:'.implode(',', WeeklyMenu::VISIBILITIES)],
            'organisation_ids' => ['nullable', 'array', 'max:100'],
            'organisation_ids.*' => ['integer', 'exists:organisations,id'],
            'order_cutoff_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.menu_item_id' => ['nullable', 'integer', 'exists:menu_items,id'],
            'items.*.category_id' => ['nullable', 'integer', 'exists:menu_categories,id'],
            'items.*.name' => ['nullable', 'string', 'min:2', 'max:150'],
            'items.*.description' => ['nullable', 'string', 'max:1000'],
            'items.*.image_path' => ['nullable', 'string', 'max:255'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'items.*.is_enabled' => ['nullable', 'boolean'],
            'items.*.available_days' => ['required', 'array', 'min:1', 'max:7'],
            'items.*.available_days.*' => ['integer', 'between:1,7'],
        ];
    }

    public function create(User $actor, array $data, Request $request): WeeklyMenu
    {
        return DB::transaction(function () use ($actor, $data, $request): WeeklyMenu {
            $menu = WeeklyMenu::create([
                'reference' => $this->uniqueReference(),
                'title' => trim((string) $data['title']),
                'week_start' => $data['week_start'],
                'week_end' => $data['week_end'],
                'status' => WeeklyMenu::STATUS_DRAFT,
                'visibility' => $data['visibility'] ?? WeeklyMenu::VISIBILITY_ALL,
                'order_cutoff_at' => $data['order_cutoff_at'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $this->replaceItems($menu, $data['items'] ?? []);
            $this->syncOrganisations($menu, $data);

            $this->audit->log($actor, 'weekly_menu.created', 'Created a weekly corporate menu', $menu, null, [
                'title' => $menu->title, 'week_start' => $menu->week_start->toDateString(), 'week_end' => $menu->week_end->toDateString(),
            ], $request);

            return $menu->fresh(['items', 'organisations']);
        });
    }

    public function update(User $actor, WeeklyMenu $menu, array $data, Request $request): WeeklyMenu
    {
        return DB::transaction(function () use ($actor, $menu, $data, $request): WeeklyMenu {
            /** @var WeeklyMenu $locked */
            $locked = WeeklyMenu::query()->lockForUpdate()->findOrFail($menu->id);
            if ($locked->status !== WeeklyMenu::STATUS_DRAFT) {
                throw new DomainException('Only an unpublished menu can be edited. Unpublish it first.');
            }

            $locked->forceFill([
                'title' => trim((string) ($data['title'] ?? $locked->title)),
                'week_start' => $data['week_start'] ?? $locked->week_start,
                'week_end' => $data['week_end'] ?? $locked->week_end,
                'visibility' => $data['visibility'] ?? $locked->visibility,
                'order_cutoff_at' => array_key_exists('order_cutoff_at', $data) ? $data['order_cutoff_at'] : $locked->order_cutoff_at,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $locked->notes,
                'updated_by' => $actor->id,
            ])->save();

            if (array_key_exists('items', $data)) {
                $this->replaceItems($locked, $data['items']);
            }
            $this->syncOrganisations($locked, $data);

            $this->audit->log($actor, 'weekly_menu.updated', 'Updated a weekly corporate menu', $locked, null, ['title' => $locked->title], $request);

            return $locked->fresh(['items', 'organisations']);
        });
    }

    public function publish(User $actor, WeeklyMenu $menu, Request $request): WeeklyMenu
    {
        return $this->transition($actor, $menu, WeeklyMenu::STATUS_PUBLISHED, $request);
    }

    public function unpublish(User $actor, WeeklyMenu $menu, Request $request): WeeklyMenu
    {
        return $this->transition($actor, $menu, WeeklyMenu::STATUS_DRAFT, $request);
    }

    public function archive(User $actor, WeeklyMenu $menu, Request $request): WeeklyMenu
    {
        return $this->transition($actor, $menu, WeeklyMenu::STATUS_ARCHIVED, $request);
    }

    public function delete(User $actor, WeeklyMenu $menu, Request $request): void
    {
        DB::transaction(function () use ($actor, $menu, $request): void {
            /** @var WeeklyMenu $locked */
            $locked = WeeklyMenu::query()->lockForUpdate()->findOrFail($menu->id);
            if ($locked->status !== WeeklyMenu::STATUS_DRAFT) {
                throw new DomainException('Only an unpublished menu can be deleted.');
            }
            if ($locked->corporateOrders()->exists()) {
                throw new DomainException('This menu already has corporate orders and cannot be deleted.');
            }
            $this->audit->log($actor, 'weekly_menu.deleted', 'Deleted a draft weekly corporate menu', $locked, ['title' => $locked->title], null, $request);
            $locked->delete();
        });
    }

    private function transition(User $actor, WeeklyMenu $menu, string $target, Request $request): WeeklyMenu
    {
        return DB::transaction(function () use ($actor, $menu, $target, $request): WeeklyMenu {
            /** @var WeeklyMenu $locked */
            $locked = WeeklyMenu::query()->lockForUpdate()->findOrFail($menu->id);
            if ($locked->status === $target) {
                return $locked;
            }
            if (! $locked->canTransitionTo($target)) {
                throw new DomainException("A {$locked->status} menu cannot become {$target}.");
            }
            if ($target === WeeklyMenu::STATUS_PUBLISHED && ! $locked->items()->where('is_enabled', true)->exists()) {
                throw new DomainException('Add at least one enabled item before publishing this menu.');
            }

            $old = $locked->status;
            $locked->forceFill([
                'status' => $target,
                'published_at' => $target === WeeklyMenu::STATUS_PUBLISHED ? ($locked->published_at ?? now()) : $locked->published_at,
                'archived_at' => $target === WeeklyMenu::STATUS_ARCHIVED ? now() : null,
                'updated_by' => $actor->id,
            ])->save();

            $this->audit->log($actor, 'weekly_menu.'.$target, 'Weekly corporate menu is now '.$target, $locked, ['status' => $old], ['status' => $target], $request);

            return $locked->fresh(['items', 'organisations']);
        });
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function replaceItems(WeeklyMenu $menu, array $rows): void
    {
        if ($rows === []) {
            throw new DomainException('Add at least one item to the weekly menu.');
        }

        $menu->items()->delete();

        foreach (array_values($rows) as $index => $row) {
            $menuItem = ! empty($row['menu_item_id']) ? MenuItem::query()->find((int) $row['menu_item_id']) : null;
            $name = trim((string) ($row['name'] ?? $menuItem?->name ?? ''));
            if ($name === '') {
                throw new DomainException('Every weekly menu item needs a name.');
            }

            $days = array_values(array_unique(array_map('intval', $row['available_days'] ?? [])));
            sort($days);

            $menu->items()->create([
                'menu_item_id' => $menuItem?->id,
                'category_id' => $row['category_id'] ?? $menuItem?->category_id,
                'name' => $name,
                'description' => $row['description'] ?? $menuItem?->description,
                'image_path' => $row['image_path'] ?? $menuItem?->image_path,
                'unit_price' => number_format((float) $row['unit_price'], 2, '.', ''),
                'is_enabled' => (bool) ($row['is_enabled'] ?? true),
                'available_days' => $days,
                'position' => $index,
            ]);
        }
    }

    /** @param array<string, mixed> $data */
    private function syncOrganisations(WeeklyMenu $menu, array $data): void
    {
        $visibility = $data['visibility'] ?? $menu->visibility;
        if ($visibility !== WeeklyMenu::VISIBILITY_RESTRICTED) {
            $menu->organisations()->sync([]);
            return;
        }

        $ids = array_values(array_unique(array_map('intval', $data['organisation_ids'] ?? [])));
        if ($ids === []) {
            throw new DomainException('Select at least one organisation for a restricted menu.');
        }
        $menu->organisations()->sync($ids);
    }

    private function uniqueReference(): string
    {
        do {
            $reference = 'WM-'.now()->format('Ymd').'-'.strtoupper(Str::random(8));
        } while (WeeklyMenu::query()->where('reference', $reference)->exists());

        return $reference;
    }

    /** Customer-facing availability check for one organisation. */
    public function availableFor(Organisation $organisation)
    {
        return WeeklyMenu::query()
            ->published()
            ->where('week_end', '>=', today()->toDateString())
            ->where(function ($query) use ($organisation): void {
                $query->where('visibility', WeeklyMenu::VISIBILITY_ALL)
                    ->orWhereHas('organisations', fn ($organisations) => $organisations->whereKey($organisation->id));
            })
            ->with(['items' => fn ($items) => $items->where('is_enabled', true)])
            ->orderBy('week_start')
            ->get();
    }

    /** Category list used by the staff editor. */
    public function categories(): array
    {
        return MenuCategory::query()->orderBy('sort_order')->get(['id', 'name'])->toArray();
    }
}
