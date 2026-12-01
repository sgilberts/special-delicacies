<?php

namespace App\Services\Kitchen;

use App\Models\KitchenStation;
use App\Models\MenuCategory;
use App\Models\ProductionJob;
use App\Models\User;
use App\Services\AuditService;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Phase 23 (P23.3) — configurable preparation stations and their staffing.
 *
 * Stations are created by the restaurant, never seeded. A station-to-category
 * mapping is explicit and auditable; the service never infers that a menu
 * category is a station. Station membership never changes a user's role or
 * grants a permission — it only records who the restaurant has rostered there.
 */
class KitchenStationService
{
    public function __construct(private readonly AuditService $audit) {}

    /** @return Collection<int, KitchenStation> */
    public function all(bool $activeOnly = false): Collection
    {
        return KitchenStation::query()
            ->when($activeOnly, fn ($query) => $query->active())
            ->with(['menuCategories:id,name', 'staff:id,name,is_active'])
            ->ordered()
            ->get();
    }

    public function create(User $actor, array $data): KitchenStation
    {
        $code = Str::slug($data['code'] ?? $data['name'], '_');

        if (KitchenStation::query()->where('code', $code)->exists()) {
            throw new DomainException('A station with this code already exists.');
        }

        return DB::transaction(function () use ($actor, $data, $code): KitchenStation {
            $station = KitchenStation::create([
                'name' => $data['name'],
                'code' => $code,
                'description' => $data['description'] ?? null,
                'display_order' => (int) ($data['display_order'] ?? 0),
                'is_active' => (bool) ($data['is_active'] ?? true),
                'created_by' => $actor->id,
            ]);

            $this->syncCategories($actor, $station, $data['menu_category_ids'] ?? []);
            $this->syncStaff($actor, $station, $data['staff_ids'] ?? []);

            $this->audit->log($actor, 'kitchen.station.created', 'Created kitchen station '.$station->name, $station,
                null, ['code' => $station->code, 'is_active' => $station->is_active]);

            return $station->fresh(['menuCategories:id,name', 'staff:id,name,is_active']);
        });
    }

    public function update(User $actor, KitchenStation $station, array $data): KitchenStation
    {
        $before = $station->only(['name', 'description', 'display_order', 'is_active']);

        $station->fill(array_filter([
            'name' => $data['name'] ?? null,
            'description' => $data['description'] ?? null,
            'display_order' => $data['display_order'] ?? null,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : null,
        ], fn ($value) => $value !== null))->save();

        $this->audit->log($actor, 'kitchen.station.updated', 'Kitchen station '.$station->name.' updated', $station,
            $before, $station->only(['name', 'description', 'display_order', 'is_active']));

        return $station->fresh(['menuCategories:id,name', 'staff:id,name,is_active']);
    }

    /** @param  array<int, int>  $categoryIds */
    public function syncCategories(User $actor, KitchenStation $station, array $categoryIds): KitchenStation
    {
        $valid = MenuCategory::query()->whereIn('id', $categoryIds)->pluck('id')->all();
        if (count($valid) !== count(array_unique($categoryIds))) {
            throw new DomainException('One or more menu categories do not exist.');
        }

        $before = $station->menuCategories()->pluck('menu_categories.id')->all();
        $station->menuCategories()->sync($valid);

        $this->audit->log($actor, 'kitchen.station.categories', 'Menu categories mapped to station '.$station->name,
            $station, ['menu_category_ids' => $before], ['menu_category_ids' => $valid]);

        return $station->fresh(['menuCategories:id,name', 'staff:id,name,is_active']);
    }

    /** @param  array<int, int>  $userIds */
    public function syncStaff(User $actor, KitchenStation $station, array $userIds): KitchenStation
    {
        $users = User::query()->whereIn('id', $userIds)->get(['id', 'name', 'is_active']);
        if ($users->count() !== count(array_unique($userIds))) {
            throw new DomainException('One or more staff members do not exist.');
        }
        if ($users->contains(fn (User $user) => ! $user->is_active)) {
            throw new DomainException('An inactive staff member cannot be assigned to a station.');
        }

        $before = $station->staff()->pluck('users.id')->all();
        $station->staff()->sync($users->pluck('id')->all());

        $this->audit->log($actor, 'kitchen.station.staff', 'Station staffing updated for '.$station->name, $station,
            ['user_ids' => $before], ['user_ids' => $users->pluck('id')->all()]);

        return $station->fresh(['menuCategories:id,name', 'staff:id,name,is_active']);
    }

    /**
     * Assign a production job to a configured station. The Phase 17 label stays
     * in sync so older screens and reports keep working.
     */
    public function assignJob(User $actor, ProductionJob $job, ?int $stationId): ProductionJob
    {
        $station = $stationId ? KitchenStation::query()->find($stationId) : null;
        if ($stationId && ! $station) {
            throw new DomainException('That kitchen station does not exist.');
        }
        if ($station && ! $station->is_active) {
            throw new DomainException('That kitchen station is inactive.');
        }

        $job->forceFill([
            'kitchen_station_id' => $station?->id,
            'kitchen_station' => $station?->name,
        ])->save();

        $this->audit->log($actor, 'kitchen.job.station', 'Station set on production job '.$job->reference, $job,
            null, ['kitchen_station_id' => $station?->id]);

        return $job;
    }

    public function userCanAccessStation(User $user, KitchenStation $station): bool
    {
        if ($user->hasRole('super-admin') || $user->hasPermission('production.view_all') || $user->hasPermission('kitchen.stations.manage')) {
            return true;
        }

        return $station->staff()->where('users.id', $user->id)->exists();
    }

    /** @return array<string, mixed> */
    public function present(KitchenStation $station): array
    {
        return [
            'id' => $station->id,
            'name' => $station->name,
            'code' => $station->code,
            'description' => $station->description,
            'display_order' => (int) $station->display_order,
            'is_active' => (bool) $station->is_active,
            'menu_categories' => $station->menuCategories->map(fn (MenuCategory $category) => [
                'id' => $category->id,
                'name' => $category->name,
            ])->values()->all(),
            'staff' => $station->staff->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'is_active' => (bool) $user->is_active,
            ])->values()->all(),
            'active_jobs' => DB::table('production_jobs')
                ->where('kitchen_station_id', $station->id)
                ->whereIn('status', ProductionJob::ACTIVE_STATUSES)
                ->count(),
        ];
    }
}
