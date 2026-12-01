<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\KitchenStation;
use App\Models\ProductionAlert;
use App\Models\ProductionBatch;
use App\Models\ProductionJob;
use App\Models\User;
use App\Services\Kitchen\KitchenAlertService;
use App\Services\Kitchen\KitchenQueueService;
use App\Services\Kitchen\KitchenStationService;
use App\Services\Kitchen\ProductionBatchService;
use App\Services\ProductionJobService;
use App\Services\ProductionPresenter;
use App\Services\ProductionWorkflowService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Phase 23 — kitchen display and advanced kitchen operations.
 *
 * This controller is an orchestration surface over Phase 17 production jobs. It
 * never creates a second order, production, inventory or recipe record: every
 * status change goes through the Phase 17 workflow service, every permission is
 * enforced here, and every payload is shaped by the Phase 17 presenter (which
 * already gates dietary detail).
 */
class KitchenController extends Controller
{
    public function __construct(
        private readonly KitchenQueueService $queue,
        private readonly KitchenStationService $stations,
        private readonly ProductionBatchService $batches,
        private readonly KitchenAlertService $alerts,
        private readonly ProductionWorkflowService $workflow,
        private readonly ProductionJobService $jobs,
        private readonly ProductionPresenter $presenter,
    ) {}

    // ---------------------------------------------------------------------
    // Command centre
    // ---------------------------------------------------------------------

    public function dashboard(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->queue->dashboard($request->user())]);
    }

    public function queue(Request $request): JsonResponse
    {
        $validator = validator($request->all(), [
            'source_type' => ['nullable', 'string', 'in:'.implode(',', ProductionJob::SOURCES)],
            'stage' => ['nullable', 'string', 'in:'.implode(',', array_keys(KitchenQueueService::STAGE_LABELS))],
            'status' => ['nullable', 'string', 'in:'.implode(',', ProductionJob::STATUSES)],
            'station_id' => ['nullable', 'integer', 'exists:kitchen_stations,id'],
            'safety' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $result = $this->queue->queue($request->user(), $validator->validated());

        return response()->json([
            'success' => true,
            'data' => $result['data'],
            'meta' => $result['meta'],
            'stages' => KitchenQueueService::STAGE_LABELS,
        ]);
    }

    public function show(Request $request, ProductionJob $job): JsonResponse
    {
        $this->authoriseJob($request->user(), $job);

        return response()->json(['success' => true, 'data' => $this->presenter->present($request->user(), $job)]);
    }

    public function assigned(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->queue->assigned($request->user())]);
    }

    public function staff(Request $request): JsonResponse
    {
        $staff = User::query()->where('is_active', true)->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email])
            ->values();

        return response()->json(['success' => true, 'data' => $staff]);
    }

    // ---------------------------------------------------------------------
    // Stations
    // ---------------------------------------------------------------------

    public function stations(Request $request): JsonResponse
    {
        $rows = $this->stations->all()->map(fn (KitchenStation $station) => $this->stations->present($station))->values();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function storeStation(Request $request): JsonResponse
    {
        $validator = validator($request->all(), [
            'name' => ['required', 'string', 'max:80'],
            'code' => ['nullable', 'string', 'max:40'],
            'description' => ['nullable', 'string', 'max:255'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'is_active' => ['nullable', 'boolean'],
            'menu_category_ids' => ['nullable', 'array'],
            'menu_category_ids.*' => ['integer'],
            'staff_ids' => ['nullable', 'array'],
            'staff_ids.*' => ['integer'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        return $this->attempt(fn () => $this->stations->create($request->user(), $validator->validated()));
    }

    public function updateStation(Request $request, KitchenStation $station): JsonResponse
    {
        $validator = validator($request->all(), [
            'name' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'is_active' => ['nullable', 'boolean'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        return $this->attempt(fn () => $this->stations->update($request->user(), $station, $validator->validated()));
    }

    public function stationCategories(Request $request, KitchenStation $station): JsonResponse
    {
        $validator = validator($request->all(), [
            'menu_category_ids' => ['present', 'array'],
            'menu_category_ids.*' => ['integer'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        return $this->attempt(fn () => $this->stations->syncCategories(
            $request->user(), $station, $validator->validated()['menu_category_ids'],
        ));
    }

    public function stationStaff(Request $request, KitchenStation $station): JsonResponse
    {
        $validator = validator($request->all(), [
            'staff_ids' => ['present', 'array'],
            'staff_ids.*' => ['integer'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        return $this->attempt(fn () => $this->stations->syncStaff(
            $request->user(), $station, $validator->validated()['staff_ids'],
        ));
    }

    public function stationQueue(Request $request, KitchenStation $station): JsonResponse
    {
        if (! $this->stations->userCanAccessStation($request->user(), $station)) {
            throw new AuthorizationException('You are not assigned to this kitchen station.');
        }

        $validator = validator($request->all(), [
            'stage' => ['nullable', 'string', 'in:'.implode(',', array_keys(KitchenQueueService::STAGE_LABELS))],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $result = $this->queue->stationQueue($request->user(), $station, $validator->validated());

        return response()->json(['success' => true, 'data' => $result['data'], 'meta' => $result['meta']]);
    }

    // ---------------------------------------------------------------------
    // Preparation workflow
    // ---------------------------------------------------------------------

    public function acknowledge(Request $request, ProductionJob $job): JsonResponse
    {
        return $this->transition($request, $job, ProductionJob::STATUS_ACCEPTED);
    }

    public function start(Request $request, ProductionJob $job): JsonResponse
    {
        return $this->transition($request, $job, ProductionJob::STATUS_PREPARING);
    }

    /** Record a preparation progress note without changing the production status. */
    public function progress(Request $request, ProductionJob $job): JsonResponse
    {
        $validator = validator($request->all(), ['note' => ['required', 'string', 'max:1000']]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $this->authoriseJob($request->user(), $job);

        $note = $validator->validated()['note'];
        $this->jobs->recordEvent($job, 'progress_note', $job->status, $job->status, $request->user(), $note);

        return response()->json(['success' => true, 'data' => $this->presenter->present($request->user(), $job->fresh())]);
    }

    public function complete(Request $request, ProductionJob $job): JsonResponse
    {
        return $this->transition($request, $job, ProductionJob::STATUS_PREPARATION_COMPLETED);
    }

    /** Submit prepared work for quality control. */
    public function submitQuality(Request $request, ProductionJob $job): JsonResponse
    {
        return $this->transition($request, $job, ProductionJob::STATUS_QUALITY_CHECK);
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

        return $this->attempt(function () use ($request, $job, $data) {
            $updated = $this->workflow->recordQualityCheck(
                $request->user(), $job, (bool) $data['passed'], $data['note'] ?? null,
            );

            // A passed check releases the job to packaging; a failed one is
            // already returned to preparation by the workflow service.
            if ((bool) $data['passed']) {
                $updated = $this->workflow->transition(
                    $request->user(), $updated, ProductionJob::STATUS_READY_FOR_PACKAGING,
                    ['note' => $data['note'] ?? null],
                );
            }

            return $updated;
        });
    }

    public function startPackaging(Request $request, ProductionJob $job): JsonResponse
    {
        $this->authoriseJob($request->user(), $job);

        return $this->attempt(fn () => $this->workflow->startPackaging($request->user(), $job));
    }

    public function completePackaging(Request $request, ProductionJob $job): JsonResponse
    {
        return $this->transition($request, $job, ProductionJob::STATUS_PACKAGED);
    }

    /** Mark packaged work ready for collection or dispatch. */
    public function markReady(Request $request, ProductionJob $job): JsonResponse
    {
        $target = $job->isDelivery()
            ? ProductionJob::STATUS_READY_FOR_DISPATCH
            : ProductionJob::STATUS_READY_FOR_COLLECTION;

        return $this->transition($request, $job, $target);
    }

    public function handover(Request $request, ProductionJob $job): JsonResponse
    {
        $validator = validator($request->all(), [
            'note' => ['nullable', 'string', 'max:1000'],
            'recipient_reference' => ['nullable', 'string', 'max:120'],
            'quantity' => ['nullable', 'numeric', 'min:0'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $this->authoriseJob($request->user(), $job);
        $data = $validator->validated();

        return $this->attempt(fn () => $this->workflow->recordCollection(
            $request->user(), $job, $data['note'] ?? null, array_filter([
                'recipient_reference' => $data['recipient_reference'] ?? null,
                'quantity' => $data['quantity'] ?? null,
            ], fn ($value) => $value !== null && $value !== ''),
        ));
    }

    public function assign(Request $request, ProductionJob $job): JsonResponse
    {
        $validator = validator($request->all(), [
            'assigned_staff_id' => ['nullable', 'integer', 'exists:users,id'],
            'kitchen_station_id' => ['nullable', 'integer', 'exists:kitchen_stations,id'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $this->authoriseJob($request->user(), $job);
        $data = $validator->validated();

        return $this->attempt(function () use ($request, $job, $data) {
            $updated = $this->workflow->assign(
                $request->user(), $job,
                array_key_exists('assigned_staff_id', $data) ? (int) $data['assigned_staff_id'] : null,
                null,
                $data['note'] ?? null,
            );

            if (array_key_exists('kitchen_station_id', $data)) {
                $updated = $this->stations->assignJob(
                    $request->user(), $updated,
                    $data['kitchen_station_id'] ? (int) $data['kitchen_station_id'] : null,
                );
            }

            return $updated;
        });
    }

    // ---------------------------------------------------------------------
    // Batch and bulk production
    // ---------------------------------------------------------------------

    public function batches(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->batches->list($request->user())]);
    }

    public function showBatch(Request $request, ProductionBatch $batch): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->batches->present($batch)]);
    }

    public function storeBatch(Request $request): JsonResponse
    {
        $validator = validator($request->all(), [
            'kitchen_station_id' => ['nullable', 'integer', 'exists:kitchen_stations,id'],
            'recipe_version_id' => ['nullable', 'integer', 'exists:recipe_versions,id'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'allocations' => ['required', 'array', 'min:1'],
            'allocations.*.production_job_id' => ['required', 'integer', 'exists:production_jobs,id'],
            'allocations.*.production_job_item_id' => ['nullable', 'integer', 'exists:production_job_items,id'],
            'allocations.*.allocated_quantity' => ['required', 'numeric', 'gt:0'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        return $this->attempt(fn () => $this->batches->create($request->user(), $validator->validated()));
    }

    public function startBatch(Request $request, ProductionBatch $batch): JsonResponse
    {
        return $this->attempt(fn () => $this->batches->start($request->user(), $batch));
    }

    public function completeBatch(Request $request, ProductionBatch $batch): JsonResponse
    {
        $validator = validator($request->all(), [
            'actual_quantity' => ['required', 'numeric', 'gt:0'],
            'exception_notes' => ['nullable', 'string', 'max:2000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $data = $validator->validated();

        return $this->attempt(fn () => $this->batches->complete(
            $request->user(), $batch, (float) $data['actual_quantity'], $data['exception_notes'] ?? null,
        ));
    }

    public function cancelBatch(Request $request, ProductionBatch $batch): JsonResponse
    {
        $validator = validator($request->all(), ['reason' => ['required', 'string', 'max:1000']]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        return $this->attempt(fn () => $this->batches->cancel($request->user(), $batch, $validator->validated()['reason']));
    }

    // ---------------------------------------------------------------------
    // Alerts and history
    // ---------------------------------------------------------------------

    public function alerts(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->alerts->outstanding($request->user())]);
    }

    public function scanAlerts(Request $request): JsonResponse
    {
        $result = $this->alerts->scan();

        return response()->json(['success' => true, 'data' => $result,
            'message' => $result['raised'].' new delay alert(s).']);
    }

    public function acknowledgeAlert(Request $request, ProductionAlert $alert): JsonResponse
    {
        $validator = validator($request->all(), ['note' => ['nullable', 'string', 'max:1000']]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        return $this->attempt(fn () => $this->alerts->acknowledge(
            $request->user(), $alert, $validator->validated()['note'] ?? null,
        ));
    }

    public function history(Request $request): JsonResponse
    {
        $rows = DB::table('production_job_events as events')
            ->join('production_jobs as jobs', 'jobs.id', '=', 'events.production_job_id')
            ->whereIn('jobs.source_type', $this->visibleSources($request->user()))
            ->orderByDesc('events.id')
            ->limit(100)
            ->get([
                'events.id', 'events.event_type', 'events.previous_status', 'events.new_status',
                'events.actor_label', 'events.note', 'events.created_at', 'jobs.reference',
            ]);

        return response()->json(['success' => true, 'data' => $rows]);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function transition(Request $request, ProductionJob $job, string $target): JsonResponse
    {
        $validator = validator($request->all(), ['note' => ['nullable', 'string', 'max:1000']]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $this->authoriseJob($request->user(), $job);

        return $this->attempt(fn () => $this->workflow->transition(
            $request->user(), $job, $target, $validator->validated(),
        ));
    }

    private function authoriseJob(User $user, ProductionJob $job): void
    {
        $visible = $this->queue->visibleQuery($user)->whereKey($job->id)->exists();
        if (! $visible) {
            throw new AuthorizationException('You do not have access to this production job.');
        }
    }

    /** @return array<int, string> */
    private function visibleSources(User $user): array
    {
        if ($user->hasRole('super-admin') || $user->hasPermission('production.view_all')) {
            return ProductionJob::SOURCES;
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

        return $sources === [] ? ['__none__'] : $sources;
    }

    private function invalid(array $errors): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $errors], 422);
    }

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
