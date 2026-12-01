<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\ProductionJob;
use App\Models\ProductionJobDietaryWarning;
use App\Models\ProductionJobItem;
use App\Models\ProductionPackageCheck;
use App\Models\User;
use App\Services\ProductionJobService;
use App\Services\ProductionPresenter;
use App\Services\ProductionWorkflowService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Phase 17 — kitchen production, packaging and dispatch staff API.
 *
 * Every route is permission-gated; every query is additionally scoped to what
 * the viewer's existing module permissions allow. A kitchen worker never sees a
 * school's financial record, a delivery worker never sees dietary or customer
 * detail, and a customer never reaches these endpoints at all.
 */
class ProductionController extends Controller
{
    public function __construct(
        private readonly ProductionJobService $jobs,
        private readonly ProductionWorkflowService $workflow,
        private readonly ProductionPresenter $presenter,
    ) {}

    // ---------------------------------------------------------------------
    // Kitchen queue and management overview
    // ---------------------------------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $validator = validator($request->all(), [
            'source_type' => ['nullable', 'string', 'in:order,catering,corporate,school'],
            'status' => ['nullable', 'string', 'in:'.implode(',', ProductionJob::STATUSES)],
            'statuses' => ['nullable', 'string'],
            'fulfilment_method' => ['nullable', 'string', 'in:pickup,collection,delivery,service'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'overdue' => ['nullable', 'boolean'],
            'safety' => ['nullable', 'boolean'],
            'review' => ['nullable', 'boolean'],
            'station' => ['nullable', 'string', 'max:60'],
            'search' => ['nullable', 'string', 'max:100'],
            'group_by' => ['nullable', 'string', 'in:item,station,source_type'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $filters = $validator->validated();

        $query = $this->scoped(ProductionJob::query(), $request->user())
            ->with(['items', 'organisation:id,name,reference', 'deliveryZone:id,name', 'assignedStaff:id,name', 'dispatchAssignee:id,name']);

        if (! empty($filters['source_type'])) {
            $query->where('source_type', $filters['source_type']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['statuses'])) {
            $query->whereIn('status', array_values(array_intersect(explode(',', $filters['statuses']), ProductionJob::STATUSES)));
        }
        if (! empty($filters['fulfilment_method'])) {
            $query->where('fulfilment_method', $filters['fulfilment_method']);
        }
        if (! empty($filters['date'])) {
            $query->whereDate('fulfilment_date', $filters['date']);
        }
        if (! empty($filters['station'])) {
            $query->where('kitchen_station', $filters['station']);
        }
        if (filter_var($filters['safety'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->where('has_safety_warnings', true);
        }
        if (filter_var($filters['review'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->where('requires_review', true);
        }
        if (filter_var($filters['overdue'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->whereNotIn('status', [ProductionJob::STATUS_COMPLETED, ProductionJob::STATUS_CANCELLED])
                ->where(function (Builder $inner) {
                    $inner->where(fn (Builder $due) => $due->whereNotNull('required_ready_at')->where('required_ready_at', '<', now()))
                        ->orWhere(fn (Builder $date) => $date->whereNull('required_ready_at')
                            ->whereNotNull('fulfilment_date')->whereDate('fulfilment_date', '<', now()->toDateString()));
                });
        }
        if (! empty($filters['search'])) {
            $term = '%'.$filters['search'].'%';
            $query->where(fn (Builder $inner) => $inner
                ->where('reference', 'like', $term)
                ->orWhere('source_reference', 'like', $term)
                ->orWhere('subject_label', 'like', $term));
        }

        $query->orderByRaw("case when status in ('queued','accepted','preparing') then 0 else 1 end")
            ->orderByRaw('required_ready_at is null')
            ->orderBy('required_ready_at')
            ->orderBy('fulfilment_date')
            ->orderBy('id');

        $rows = $query->paginate(min(max((int) ($filters['per_page'] ?? 25), 1), 100));

        $response = [
            'success' => true,
            'data' => $rows->getCollection()->map(fn (ProductionJob $job) => $this->presenter->present($request->user(), $job, false))->values(),
            'meta' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'per_page' => $rows->perPage(),
                'total' => $rows->total(),
            ],
            'counts' => $this->statusCounts($request->user()),
        ];

        if (! empty($filters['group_by'])) {
            $response['groups'] = $this->groups($request->user(), $filters);
        }

        return response()->json($response);
    }

    /** Authorised managers: operational workload derived from real recorded events. */
    public function summary(Request $request): JsonResponse
    {
        $scoped = fn () => $this->scoped(ProductionJob::query(), $request->user());
        $today = now()->toDateString();

        return response()->json([
            'success' => true,
            'data' => [
                'counts' => $this->statusCounts($request->user()),
                'today' => [
                    'due' => $scoped()->whereDate('fulfilment_date', $today)->count(),
                    'completed' => $scoped()->whereDate('completed_at', $today)->count(),
                ],
                'overdue' => $scoped()->whereNotIn('status', [ProductionJob::STATUS_COMPLETED, ProductionJob::STATUS_CANCELLED])
                    ->where(fn (Builder $inner) => $inner
                        ->where(fn (Builder $due) => $due->whereNotNull('required_ready_at')->where('required_ready_at', '<', now()))
                        ->orWhere(fn (Builder $date) => $date->whereNull('required_ready_at')
                            ->whereNotNull('fulfilment_date')->whereDate('fulfilment_date', '<', $today)))
                    ->count(),
                'awaiting_packaging' => $scoped()->whereIn('status', [
                    ProductionJob::STATUS_READY_FOR_PACKAGING, ProductionJob::STATUS_PACKAGED,
                ])->count(),
                'awaiting_dispatch_assignment' => $scoped()->where('dispatch_status', ProductionJob::DISPATCH_AWAITING)->count(),
                'in_transit' => $scoped()->where('dispatch_status', ProductionJob::DISPATCH_IN_TRANSIT)->count(),
                'safety_critical_open' => $scoped()->where('safety_critical_count', '>', 0)
                    ->whereIn('status', ProductionJob::ACTIVE_STATUSES)->count(),
                'exceptions' => [
                    'requires_review' => $scoped()->where('requires_review', true)->count(),
                    'no_items' => $scoped()->whereDoesntHave('items')->whereIn('status', ProductionJob::ACTIVE_STATUSES)->count(),
                    'failed_deliveries' => $scoped()->where('dispatch_status', ProductionJob::DISPATCH_FAILED)->count(),
                    'cancelled_source' => $scoped()->whereIn('status', ProductionJob::ACTIVE_STATUSES)
                        ->whereHas('sourceOrder', fn (Builder $order) => $order->where('status', Order::STATUS_CANCELLED))->count(),
                ],
                'notice' => 'Counts are derived from recorded production events. No productivity or staff-performance score is calculated.',
            ],
        ]);
    }

    public function staff(Request $request): JsonResponse
    {
        $staff = User::query()->where('is_active', true)->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email])
            ->values();

        return response()->json(['success' => true, 'data' => $staff]);
    }

    public function generate(Request $request): JsonResponse
    {
        $validator = validator($request->all(), ['date' => ['nullable', 'date_format:Y-m-d']]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $result = $this->jobs->generateEligible($request->user(), $validator->validated()['date'] ?? null);

        return response()->json(['success' => true, 'data' => $result,
            'message' => $result['created'].' production job(s) generated.']);
    }

    public function show(Request $request, ProductionJob $job): JsonResponse
    {
        $this->authoriseJob($request->user(), $job);

        return response()->json(['success' => true, 'data' => $this->presenter->present($request->user(), $job)]);
    }

    public function history(Request $request, ProductionJob $job): JsonResponse
    {
        $this->authoriseJob($request->user(), $job);

        return response()->json(['success' => true, 'data' => $this->presenter->present($request->user(), $job)['history']]);
    }

    // ---------------------------------------------------------------------
    // Lifecycle
    // ---------------------------------------------------------------------

    public function updateStatus(Request $request, ProductionJob $job): JsonResponse
    {
        $validator = validator($request->all(), [
            'status' => ['required', 'string', 'in:'.implode(',', ProductionJob::STATUSES)],
            'note' => ['nullable', 'string', 'max:1000'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $this->authoriseJob($request->user(), $job);

        return $this->attempt(fn () => $this->workflow->transition(
            $request->user(), $job, $validator->validated()['status'], $validator->validated(),
        ));
    }

    public function assign(Request $request, ProductionJob $job): JsonResponse
    {
        $validator = validator($request->all(), [
            'assigned_staff_id' => ['nullable', 'integer', 'exists:users,id'],
            'kitchen_station' => ['nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $this->authoriseJob($request->user(), $job);
        $data = $validator->validated();

        return $this->attempt(fn () => $this->workflow->assign(
            $request->user(), $job, $data['assigned_staff_id'] ?? null, $data['kitchen_station'] ?? null, $data['note'] ?? null,
        ));
    }

    public function qualityCheck(Request $request, ProductionJob $job): JsonResponse
    {
        $validator = validator($request->all(), [
            'passed' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $this->authoriseJob($request->user(), $job);
        $data = $validator->validated();

        return $this->attempt(fn () => $this->workflow->recordQualityCheck(
            $request->user(), $job, (bool) $data['passed'], $data['note'] ?? null,
        ));
    }

    // ---------------------------------------------------------------------
    // Dietary safety
    // ---------------------------------------------------------------------

    public function acknowledge(Request $request, ProductionJob $job): JsonResponse
    {
        $validator = validator($request->all(), [
            'warning_ids' => ['nullable', 'array'],
            'warning_ids.*' => ['integer'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $this->authoriseJob($request->user(), $job);
        $data = $validator->validated();

        return $this->attempt(fn () => $this->workflow->acknowledgeSafety(
            $request->user(), $job, $data['warning_ids'] ?? null, $data['note'] ?? null,
        ));
    }

    public function recordDietaryChange(Request $request, ProductionJob $job): JsonResponse
    {
        $validator = validator($request->all(), [
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'subject_label' => ['nullable', 'string', 'max:160'],
            'restriction_type' => ['nullable', 'string', 'max:40'],
            'allergen' => ['nullable', 'string', 'max:120'],
            'severity' => ['nullable', 'string', 'in:safety_critical,advisory'],
            'ingredients_to_avoid' => ['nullable', 'string', 'max:2000'],
            'preparation_instructions' => ['nullable', 'string', 'max:2000'],
            'packaging_instructions' => ['nullable', 'string', 'max:2000'],
            'cross_contact_instructions' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $this->authoriseJob($request->user(), $job);

        return $this->attempt(fn () => $this->jobs->flagDietaryChange($job, $validator->validated(), $request->user()));
    }

    public function review(Request $request, ProductionJob $job): JsonResponse
    {
        $validator = validator($request->all(), [
            'decision' => ['required', 'string', 'in:continue,hold,cancel'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $this->authoriseJob($request->user(), $job);
        $data = $validator->validated();

        return $this->attempt(fn () => $this->workflow->resolveReview(
            $request->user(), $job, $data['decision'], $data['note'] ?? null,
        ));
    }

    // ---------------------------------------------------------------------
    // Packaging and labels
    // ---------------------------------------------------------------------

    public function packaging(Request $request): JsonResponse
    {
        $query = $this->scoped(ProductionJob::query(), $request->user())
            ->whereIn('status', [ProductionJob::STATUS_READY_FOR_PACKAGING, ProductionJob::STATUS_PACKAGED])
            ->with(['items', 'organisation:id,name,reference', 'deliveryZone:id,name']);

        if ($request->filled('date')) {
            $query->whereDate('fulfilment_date', $request->query('date'));
        }
        if ($request->filled('source_type')) {
            $query->where('source_type', $request->query('source_type'));
        }

        $rows = $query->orderBy('fulfilment_date')->orderBy('id')->paginate(min(max($request->integer('per_page', 25), 1), 100));

        return response()->json([
            'success' => true,
            'data' => $rows->getCollection()->map(fn (ProductionJob $job) => $this->presenter->present($request->user(), $job))->values(),
            'meta' => [
                'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(),
                'per_page' => $rows->perPage(), 'total' => $rows->total(),
            ],
        ]);
    }

    public function startPackaging(Request $request, ProductionJob $job): JsonResponse
    {
        $this->authoriseJob($request->user(), $job);

        return $this->attempt(fn () => $this->workflow->startPackaging($request->user(), $job));
    }

    public function verifyItem(Request $request, ProductionJob $job, int $item): JsonResponse
    {
        $validator = validator($request->all(), [
            'checks' => ['nullable', 'array'],
            'checks.*' => ['string', 'in:'.implode(',', ProductionPackageCheck::TYPES)],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $this->authoriseJob($request->user(), $job);
        $data = $validator->validated();

        return $this->attempt(fn () => $this->workflow->verifyItem(
            $request->user(), $job, $item, $data['checks'] ?? [], $data['note'] ?? null,
        ));
    }

    public function generateLabels(Request $request, ProductionJob $job): JsonResponse
    {
        $validator = validator($request->all(), [
            'item_ids' => ['nullable', 'array'],
            'item_ids.*' => ['integer'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $this->authoriseJob($request->user(), $job);
        $itemIds = $validator->validated()['item_ids'] ?? null;

        return $this->attempt(fn () => $this->workflow->generateLabels($request->user(), $job, $itemIds, false));
    }

    public function reprintLabels(Request $request, ProductionJob $job): JsonResponse
    {
        $validator = validator($request->all(), [
            'item_ids' => ['required', 'array', 'min:1'],
            'item_ids.*' => ['integer'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $this->authoriseJob($request->user(), $job);

        return $this->attempt(fn () => $this->workflow->generateLabels(
            $request->user(), $job, $validator->validated()['item_ids'], true,
        ));
    }

    public function label(Request $request, ProductionJob $job, int $item): JsonResponse
    {
        $this->authoriseJob($request->user(), $job);
        /** @var ProductionJobItem $line */
        $line = ProductionJobItem::query()->where('production_job_id', $job->id)->findOrFail($item);

        return response()->json([
            'success' => true,
            'data' => $this->presenter->presentLabel($request->user(), $job, $line),
        ]);
    }

    public function collect(Request $request, ProductionJob $job): JsonResponse
    {
        $validator = validator($request->all(), ['note' => ['nullable', 'string', 'max:1000']]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $this->authoriseJob($request->user(), $job);

        return $this->attempt(fn () => $this->workflow->recordCollection(
            $request->user(), $job, $validator->validated()['note'] ?? null,
        ));
    }

    // ---------------------------------------------------------------------
    // Dispatch
    // ---------------------------------------------------------------------

    public function dispatch(Request $request): JsonResponse
    {
        $query = $this->scoped(ProductionJob::query(), $request->user())
            ->where('fulfilment_method', ProductionJob::FULFILMENT_DELIVERY)
            ->whereIn('status', [ProductionJob::STATUS_PACKAGED, ProductionJob::STATUS_READY_FOR_DISPATCH, ProductionJob::STATUS_COMPLETED])
            ->with(['items', 'organisation:id,name,reference', 'deliveryZone:id,name', 'dispatchAssignee:id,name']);

        if ($request->filled('dispatch_status')) {
            $query->where('dispatch_status', $request->query('dispatch_status'));
        }
        if ($request->filled('date')) {
            $query->whereDate('fulfilment_date', $request->query('date'));
        }
        if ($request->filled('source_type')) {
            $query->where('source_type', $request->query('source_type'));
        }

        $rows = $query->orderBy('fulfilment_date')->orderBy('id')->paginate(min(max($request->integer('per_page', 25), 1), 100));

        return response()->json([
            'success' => true,
            'data' => $rows->getCollection()->map(fn (ProductionJob $job) => $this->presenter->present($request->user(), $job, false))->values(),
            'meta' => [
                'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(),
                'per_page' => $rows->perPage(), 'total' => $rows->total(),
            ],
            'counts' => [
                'awaiting_dispatch' => $this->scoped(ProductionJob::query(), $request->user())->where('dispatch_status', ProductionJob::DISPATCH_AWAITING)->count(),
                'assigned' => $this->scoped(ProductionJob::query(), $request->user())->where('dispatch_status', ProductionJob::DISPATCH_ASSIGNED)->count(),
                'in_transit' => $this->scoped(ProductionJob::query(), $request->user())->where('dispatch_status', ProductionJob::DISPATCH_IN_TRANSIT)->count(),
                'failed' => $this->scoped(ProductionJob::query(), $request->user())->where('dispatch_status', ProductionJob::DISPATCH_FAILED)->count(),
            ],
        ]);
    }

    public function assignDispatch(Request $request, ProductionJob $job): JsonResponse
    {
        $validator = validator($request->all(), [
            'assigned_to' => ['required', 'integer', 'exists:users,id'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $this->authoriseJob($request->user(), $job);
        $data = $validator->validated();

        return $this->attempt(fn () => $this->workflow->assignDispatch(
            $request->user(), $job, (int) $data['assigned_to'], $data['note'] ?? null,
        ));
    }

    public function updateDispatch(Request $request, ProductionJob $job): JsonResponse
    {
        $validator = validator($request->all(), [
            'dispatch_status' => ['required', 'string', 'in:'.implode(',', array_keys(ProductionJob::DISPATCH_LABELS))],
            'reason' => ['nullable', 'string', 'max:1000'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $this->authoriseJob($request->user(), $job);
        $data = $validator->validated();

        return $this->attempt(fn () => $this->workflow->updateDispatch(
            $request->user(), $job, $data['dispatch_status'], $data,
        ));
    }

    // ---------------------------------------------------------------------
    // Scoping and helpers
    // ---------------------------------------------------------------------

    /**
     * Restrict the queue to what the viewer's existing module permissions allow.
     * `production.view_all` is an explicit management scope; without it the
     * viewer sees only the source types their own module permissions cover, plus
     * delivery jobs when they work the dispatch lane.
     */
    private function scoped(Builder $query, User $user): Builder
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

        $canDispatch = $user->hasPermission('delivery.dispatch.view');

        if ($sources === [] && ! $canDispatch) {
            $query->whereRaw('1 = 0');

            return $query;
        }

        return $query->where(function (Builder $inner) use ($sources, $canDispatch) {
            if ($sources !== []) {
                $inner->whereIn('source_type', $sources);
            }
            if ($canDispatch) {
                $method = $sources === [] ? 'where' : 'orWhere';
                $inner->{$method}('fulfilment_method', ProductionJob::FULFILMENT_DELIVERY);
            }
        });
    }

    private function authoriseJob(User $user, ProductionJob $job): void
    {
        $visible = $this->scoped(ProductionJob::query()->whereKey($job->id), $user)->exists();
        if (! $visible) {
            throw new AuthorizationException('You do not have access to this production job.');
        }
    }

    /** @return array<string, int> */
    private function statusCounts(User $user): array
    {
        $counts = [];
        foreach (ProductionJob::STATUSES as $status) {
            $counts[$status] = $this->scoped(ProductionJob::query(), $user)->where('status', $status)->count();
        }
        $counts['overdue'] = $this->scoped(ProductionJob::query(), $user)
            ->whereNotIn('status', [ProductionJob::STATUS_COMPLETED, ProductionJob::STATUS_CANCELLED])
            ->where(fn (Builder $inner) => $inner
                ->where(fn (Builder $due) => $due->whereNotNull('required_ready_at')->where('required_ready_at', '<', now()))
                ->orWhere(fn (Builder $date) => $date->whereNull('required_ready_at')
                    ->whereNotNull('fulfilment_date')->whereDate('fulfilment_date', '<', now()->toDateString())))
            ->count();

        return $counts;
    }

    /**
     * Related production work grouped for the kitchen, without merging any
     * commercial order: every group keeps its own job references and quantities.
     */
    private function groups(User $user, array $filters): array
    {
        $query = $this->scoped(ProductionJob::query(), $user)
            ->whereIn('status', ProductionJob::ACTIVE_STATUSES)
            ->with(['items', 'warnings']);

        if (! empty($filters['date'])) {
            $query->whereDate('fulfilment_date', $filters['date']);
        }
        if (! empty($filters['source_type'])) {
            $query->where('source_type', $filters['source_type']);
        }

        $grouped = [];

        foreach ($query->get() as $job) {
            if ($filters['group_by'] === 'station') {
                $key = $job->kitchen_station ?: 'Unassigned station';
                $grouped[$key]['references'][$job->reference] = true;
                $grouped[$key]['total_quantity'] = ($grouped[$key]['total_quantity'] ?? 0) + (int) $job->items->sum('quantity');

                continue;
            }

            if ($filters['group_by'] === 'source_type') {
                $key = ProductionJob::SOURCE_LABELS[$job->source_type] ?? $job->source_type;
                $grouped[$key]['references'][$job->reference] = true;
                $grouped[$key]['total_quantity'] = ($grouped[$key]['total_quantity'] ?? 0) + (int) $job->items->sum('quantity');

                continue;
            }

            foreach ($job->items as $item) {
                $key = $item->item_name;
                $grouped[$key]['references'][$job->reference] = true;
                $grouped[$key]['total_quantity'] = ($grouped[$key]['total_quantity'] ?? 0) + (int) $item->quantity;
                $grouped[$key]['safety_critical'] = ($grouped[$key]['safety_critical'] ?? false)
                    || $job->warnings->contains(fn (ProductionJobDietaryWarning $warning) => (int) $warning->production_job_item_id === (int) $item->id
                        && $warning->severity === ProductionJobDietaryWarning::SEVERITY_SAFETY_CRITICAL);
            }
        }

        return collect($grouped)->map(function (array $group, string $key) {
            return [
                'label' => $key,
                'job_count' => count($group['references']),
                'job_references' => array_keys($group['references']),
                'total_quantity' => (int) ($group['total_quantity'] ?? 0),
                'safety_critical' => (bool) ($group['safety_critical'] ?? false),
            ];
        })->sortByDesc('total_quantity')->values()->all();
    }

    private function invalid(array $errors): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $errors], 422);
    }

    /** Uniform error surface: validation and domain conflicts are 422, access is 403. */
    private function attempt(callable $callback): JsonResponse
    {
        try {
            $result = $callback();
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
        } catch (AuthorizationException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 403);
        }

        if ($result instanceof ProductionJob) {
            return response()->json(['success' => true, 'data' => $this->presenter->present(request()->user(), $result)]);
        }

        return response()->json(['success' => true, 'data' => $result]);
    }
}
