<?php

namespace App\Services\Kitchen;

use App\Models\KitchenStation;
use App\Models\ProductionAlert;
use App\Models\ProductionJob;
use App\Models\User;
use App\Services\ProductionPresenter;
use Illuminate\Database\Eloquent\Builder;

/**
 * Phase 23 (P23.2) — the authoritative kitchen queue.
 *
 * The queue is a read model over the Phase 17 `production_jobs` table. It does
 * not create, duplicate or re-status production work: every row the kitchen sees
 * is a production job that Phase 17 already generated from a confirmed source.
 *
 * Eligibility is therefore inherited, never re-invented:
 *  - cancelled jobs are terminal and never appear as active work;
 *  - a production job only exists once its source commitment is confirmed, so an
 *    unconfirmed quotation cannot reach the queue;
 *  - a rejected production job has no active status and cannot appear;
 *  - one job per source occurrence is generated, so a source line is not
 *    duplicated across queue rows.
 *
 * Scope mirrors the Phase 17 presenter rules: a kitchen worker only sees the
 * source categories their existing module permissions allow, and no payload
 * carries customer contact or financial detail.
 */
class KitchenQueueService
{
    /** KDS stage → production statuses. Purely a display grouping. */
    public const STAGES = [
        'new' => [ProductionJob::STATUS_QUEUED],
        'waiting' => [ProductionJob::STATUS_ACCEPTED],
        'preparing' => [ProductionJob::STATUS_PREPARING],
        'awaiting_quality' => [ProductionJob::STATUS_PREPARATION_COMPLETED, ProductionJob::STATUS_QUALITY_CHECK],
        'packaging' => [ProductionJob::STATUS_READY_FOR_PACKAGING, ProductionJob::STATUS_PACKAGED],
        'handover' => [ProductionJob::STATUS_READY_FOR_COLLECTION, ProductionJob::STATUS_READY_FOR_DISPATCH],
    ];

    public const STAGE_LABELS = [
        'new' => 'New work',
        'waiting' => 'Waiting to start',
        'preparing' => 'Preparing',
        'delayed' => 'Delayed',
        'awaiting_quality' => 'Awaiting quality check',
        'packaging' => 'Ready for packaging',
        'handover' => 'Ready for handover',
        'completed' => 'Completed',
    ];

    public function __construct(private readonly ProductionPresenter $presenter) {}

    // ---------------------------------------------------------------------
    // Scope
    // ---------------------------------------------------------------------

    public function visibleQuery(User $user): Builder
    {
        $query = ProductionJob::query();

        if ($user->hasRole('super-admin') || $user->hasPermission('production.view_all')) {
            return $query;
        }

        $sources = [];
        if ($user->hasPermission('orders.prepare') || $user->hasPermission('orders.ready') || $user->hasPermission('orders.status.update')) {
            $sources[] = ProductionJob::SOURCE_ORDER;
        }
        if ($user->hasPermission('catering.production.view') || $user->hasPermission('catering.fulfilment.manage')) {
            $sources[] = ProductionJob::SOURCE_CATERING;
        }
        if ($user->hasPermission('corporate_orders.view')) {
            $sources[] = ProductionJob::SOURCE_CORPORATE;
        }
        if ($user->hasPermission('school_orders.production.view')) {
            $sources[] = ProductionJob::SOURCE_SCHOOL;
        }

        if ($sources === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('source_type', $sources);
    }

    public function canView(User $user, ProductionJob $job): bool
    {
        return $this->visibleQuery($user)->whereKey($job->id)->exists();
    }

    public function canSeeDietary(User $user): bool
    {
        return $this->presenter->canSeeDietary($user) || $user->hasPermission('kitchen.dietary.view');
    }

    // ---------------------------------------------------------------------
    // Dashboard
    // ---------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function dashboard(User $user): array
    {
        $base = fn () => $this->visibleQuery($user);
        $active = fn () => $base()->whereIn('status', ProductionJob::ACTIVE_STATUSES);

        $counts = [
            'new' => $base()->where('status', ProductionJob::STATUS_QUEUED)->count(),
            'waiting' => $base()->where('status', ProductionJob::STATUS_ACCEPTED)->count(),
            'preparing' => $base()->where('status', ProductionJob::STATUS_PREPARING)->count(),
            'delayed' => $this->overdueQuery($base())->count(),
            'awaiting_quality' => $base()->whereIn('status', self::STAGES['awaiting_quality'])->count(),
            'packaging' => $base()->whereIn('status', self::STAGES['packaging'])->count(),
            'handover' => $base()->whereIn('status', self::STAGES['handover'])->count(),
            'completed_today' => $base()->whereDate('completed_at', now()->toDateString())->count(),
        ];

        $bySource = [];
        foreach (ProductionJob::SOURCES as $source) {
            $bySource[$source] = $active()->where('source_type', $source)->count();
        }

        $byStation = $active()
            ->whereNotNull('kitchen_station')
            ->selectRaw('kitchen_station, count(*) as total')
            ->groupBy('kitchen_station')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => ['station' => $row->station, 'count' => (int) $row['count']])
            ->values()
            ->all();

        return [
            'counts' => $counts,
            'stage_labels' => self::STAGE_LABELS,
            'by_source' => collect(ProductionJob::SOURCES)->mapWithKeys(fn (string $source) => [
                $source => [
                    'label' => ProductionJob::SOURCE_LABELS[$source] ?? $source,
                    'active' => $active()->where('source_type', $source)->count(),
                ],
            ])->all(),
            'by_station' => $this->stationCounts($user),
            'alerts' => [
                'outstanding' => ProductionAlert::query()->outstanding()
                    ->whereHas('job', fn (Builder $job) => $this->applyScope($job, $user))
                    ->count(),
            ],
            'safety_critical_open' => $active()->where('safety_critical_count', '>', 0)->count(),
            'notice' => 'Counts come from recorded production work. No preparation time, capacity or productivity score is calculated.',
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function stationCounts(User $user): array
    {
        $rows = $this->visibleQuery($user)
            ->whereIn('status', ProductionJob::ACTIVE_STATUSES)
            ->selectRaw('kitchen_station_id, kitchen_station, count(*) as total')
            ->groupBy('kitchen_station_id', 'kitchen_station')
            ->get();

        $stations = KitchenStation::query()->ordered()->get()->keyBy('id');

        return $rows->map(fn ($row) => [
            'station_id' => $row->kitchen_station_id,
            'label' => $row->kitchen_station_id
                ? ($stations[$row->kitchen_station_id]->name ?? $row->kitchen_station)
                : ($row->kitchen_station ?: 'Unassigned station'),
            'active_jobs' => (int) $row->total,
        ])->values()->all();
    }

    // ---------------------------------------------------------------------
    // Queue
    // ---------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: array<int, array<string, mixed>>, meta: array<string, int>}
     */
    public function queue(User $user, array $filters): array
    {
        $query = $this->visibleQuery($user)->with($this->relations());

        // The live queue is active work only: cancelled and finished jobs never
        // enter it. Completed history is available through the completed stage.
        if (empty($filters['status']) && ($filters['stage'] ?? null) !== 'completed') {
            $query->whereIn('status', ProductionJob::ACTIVE_STATUSES);
        }

        // Work whose source order was cancelled is never active kitchen work.
        // Completed history stays readable.
        if (($filters['stage'] ?? null) !== 'completed' && ($filters['status'] ?? null) !== ProductionJob::STATUS_COMPLETED) {
            $query->whereDoesntHave('sourceOrder', fn (Builder $order) => $order->where('status', \App\Models\Order::STATUS_CANCELLED));
        }

        $this->applyFilters($query, $filters);

        $perPage = min(max((int) ($filters['per_page'] ?? 30), 1), 100);
        $rows = $this->order($query)->paginate($perPage);

        return [
            'data' => $rows->getCollection()->map(fn (ProductionJob $job) => $this->presenter->present($user, $job, false))->values()->all(),
            'meta' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'per_page' => $rows->perPage(),
                'total' => $rows->total(),
            ],
        ];
    }

    /** @return array{data: array<int, array<string, mixed>>, meta: array<string, int>} */
    public function stationQueue(User $user, KitchenStation $station, array $filters): array
    {
        $filters['station_id'] = $station->id;

        return $this->queue($user, $filters);
    }

    /** @return array<int, array<string, mixed>> */
    public function assigned(User $user): array
    {
        return $this->visibleQuery($user)
            ->with($this->relations())
            ->where('assigned_staff_id', $user->id)
            ->whereIn('status', ProductionJob::ACTIVE_STATUSES)
            ->orderBy('required_ready_at')
            ->orderBy('id')
            ->limit(100)
            ->get()
            ->map(fn (ProductionJob $job) => $this->presenter->present($user, $job, false))
            ->values()
            ->all();
    }

    /** @param  array<string, mixed>  $filters */
    private function applyFilters(Builder $query, array $filters): void
    {
        if (! empty($filters['source_type'])) {
            $query->where('source_type', $filters['source_type']);
        }
        if (! empty($filters['station_id'])) {
            $query->where('kitchen_station_id', (int) $filters['station_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['stage'])) {
            match ($filters['stage']) {
                'new' => $query->where('status', ProductionJob::STATUS_QUEUED),
                'waiting' => $query->where('status', ProductionJob::STATUS_ACCEPTED),
                'preparing' => $query->where('status', ProductionJob::STATUS_PREPARING),
                'delayed' => $this->overdueQuery($query),
                'awaiting_quality' => $query->whereIn('status', self::STAGES['awaiting_quality']),
                'packaging' => $query->whereIn('status', self::STAGES['packaging']),
                'handover' => $query->whereIn('status', self::STAGES['handover']),
                'completed' => $query->where('status', ProductionJob::STATUS_COMPLETED)
                    ->whereDate('completed_at', now()->toDateString()),
                default => null,
            };
        }
        if (! empty($filters['safety'])) {
            $query->where('has_safety_warnings', true);
        }
        if (! empty($filters['search'])) {
            $term = '%'.$filters['search'].'%';
            $query->where(fn (Builder $inner) => $inner
                ->where('reference', 'like', $term)
                ->orWhere('source_reference', 'like', $term)
                ->orWhere('subject_label', 'like', $term));
        }
    }

    private function order(Builder $query): Builder
    {
        // No priority weight is invented: work is ordered by the earliest
        // recorded deadline, then creation order. The recorded `priority` value
        // is displayed but never silently overrides the deadline.
        return $query
            ->orderByRaw('required_ready_at is null')
            ->orderBy('required_ready_at')
            ->orderBy('fulfilment_date')
            ->orderBy('id');
    }

    private function overdueQuery(Builder $query): Builder
    {
        return $query->whereNotIn('status', [ProductionJob::STATUS_COMPLETED, ProductionJob::STATUS_CANCELLED])
            ->where(function (Builder $inner) {
                $inner->where(fn (Builder $due) => $due->whereNotNull('required_ready_at')->where('required_ready_at', '<', now()))
                    ->orWhere(fn (Builder $date) => $date->whereNull('required_ready_at')
                        ->whereNotNull('fulfilment_date')->whereDate('fulfilment_date', '<', now()->toDateString()));
            });
    }

    /** @return array<int, string> */
    private function relations(): array
    {
        return ['items', 'organisation:id,name,reference', 'deliveryZone:id,name', 'assignedStaff:id,name', 'kitchenStation:id,name'];
    }

    private function applyScope(Builder $query, User $user): Builder
    {
        if ($user->hasRole('super-admin') || $user->hasPermission('production.view_all')) {
            return $query;
        }

        $sources = [];
        if ($user->hasPermission('orders.prepare') || $user->hasPermission('orders.ready') || $user->hasPermission('orders.status.update')) {
            $sources[] = ProductionJob::SOURCE_ORDER;
        }
        if ($user->hasPermission('catering.production.view') || $user->hasPermission('catering.fulfilment.manage')) {
            $sources[] = ProductionJob::SOURCE_CATERING;
        }
        if ($user->hasPermission('corporate_orders.view')) {
            $sources[] = ProductionJob::SOURCE_CORPORATE;
        }
        if ($user->hasPermission('school_orders.production.view')) {
            $sources[] = ProductionJob::SOURCE_SCHOOL;
        }

        return $sources === [] ? $query->whereRaw('1 = 0') : $query->whereIn('source_type', $sources);
    }
}
