<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\Concerns\DeliveryResponses;
use App\Http\Controllers\Controller;
use App\Models\DeliveryException;
use App\Models\DriverProfile;
use App\Models\Order;
use App\Models\ProductionJob;
use App\Services\Delivery\DeliveryDispatchService;
use App\Services\Delivery\DeliveryFleetService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Phase 24 (P24.4, P24.9) — the dispatch command centre.
 *
 * Extends the Phase 17 dispatch lane: eligibility still depends on the kitchen
 * having packaged and handed the job over. Financial figures are never read or
 * written here except the explicit cash-fee confirmation, which delegates to
 * the existing order service under its own permission.
 */
class DeliveryDispatchController extends Controller
{
    use DeliveryResponses;

    public function __construct(
        private readonly DeliveryDispatchService $dispatch,
        private readonly DeliveryFleetService $fleet,
    ) {}

    public function board(Request $request): JsonResponse
    {
        $validator = validator($request->all(), [
            'dispatch_status' => ['nullable', 'string', 'in:'.implode(',', array_keys(ProductionJob::DISPATCH_LABELS))],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'source_type' => ['nullable', 'string', 'in:'.implode(',', ProductionJob::SOURCES)],
            'driver_profile_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $board = $this->dispatch->board($validator->validated());

        return response()->json([
            'success' => true,
            'data' => $board['rows'],
            'counts' => $board['counts'],
            'meta' => $board['meta'],
            'drivers' => $this->fleet->drivers()
                ->filter(fn (DriverProfile $driver) => $driver->canReceiveDeliveries())
                ->map(fn (DriverProfile $driver) => [
                    'id' => $driver->id,
                    'reference' => $driver->reference,
                    'display_name' => $driver->display_name,
                    'availability' => $driver->availability,
                    'active_deliveries' => $driver->active_deliveries_count ?? 0,
                ])->values(),
            'vehicles' => $this->fleet->vehicles()
                ->filter(fn ($vehicle) => $vehicle->isDispatchable())
                ->map(fn ($vehicle) => [
                    'id' => $vehicle->id,
                    'reference' => $vehicle->reference,
                    'registration_number' => $vehicle->registration_number,
                    'assigned_driver_id' => $vehicle->assigned_driver_id,
                ])->values(),
        ]);
    }

    public function assign(Request $request, ProductionJob $job): JsonResponse
    {
        $validator = validator($request->all(), [
            'driver_profile_id' => ['required', 'integer', 'exists:driver_profiles,id'],
            'delivery_vehicle_id' => ['nullable', 'integer', 'exists:delivery_vehicles,id'],
            'note' => ['nullable', 'string', 'max:1000'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $data = $validator->validated();

        return $this->attempt(fn () => $this->dispatch->present($this->dispatch->assign(
            $request->user(), $job, (int) $data['driver_profile_id'],
            isset($data['delivery_vehicle_id']) ? (int) $data['delivery_vehicle_id'] : null,
            $data['note'] ?? null, $data['reason'] ?? null,
        )));
    }

    public function cancelAssignment(Request $request, ProductionJob $job): JsonResponse
    {
        $validator = validator($request->all(), ['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        return $this->attempt(fn () => $this->dispatch->present(
            $this->dispatch->cancelAssignment($request->user(), $job, $validator->validated()['reason'])
        ));
    }

    /** Confirm a cash delivery fee through the existing order service. */
    public function confirmCash(Request $request, ProductionJob $job): JsonResponse
    {
        $validator = validator($request->all(), ['note' => ['nullable', 'string', 'max:500']]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        return $this->attempt(function () use ($request, $validator, $job) {
            $order = $this->dispatch->confirmCashCollection($request->user(), $job, $validator->validated()['note'] ?? null);

            return [
                'order_number' => $order->order_number,
                'delivery_fee' => $order->delivery_fee,
                'delivery_fee_payment_status' => $order->delivery_fee_payment_status,
                'food_payment_status' => $order->payment_status,
            ];
        });
    }

    public function exceptions(Request $request): JsonResponse
    {
        $validator = validator($request->all(), [
            'resolution_status' => ['nullable', 'string', 'in:open,resolved,dismissed'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $filters = $validator->validated();

        $rows = DeliveryException::query()
            ->with(['productionJob:id,reference,source_reference,dispatch_status,driver_profile_id', 'reporter:id,name', 'resolver:id,name'])
            ->when($filters['resolution_status'] ?? null, fn (Builder $q, string $status) => $q->where('resolution_status', $status))
            ->when($filters['date'] ?? null, fn (Builder $q, string $date) => $q->whereDate('reported_at', $date))
            ->latest('reported_at')
            ->limit(200)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $rows->map(fn (DeliveryException $exception) => [
                'id' => $exception->id,
                'category' => $exception->category,
                'category_label' => DeliveryException::CATEGORY_LABELS[$exception->category] ?? $exception->category,
                'description' => $exception->description,
                'reported_at' => $exception->reported_at,
                'reported_by' => $exception->reporter?->name,
                'delivery_state' => $exception->delivery_state,
                'resolution_status' => $exception->resolution_status,
                'resolved_at' => $exception->resolved_at,
                'resolved_by' => $exception->resolver?->name,
                'resolution_notes' => $exception->resolution_notes,
                'delivery' => $exception->productionJob ? [
                    'id' => $exception->productionJob->id,
                    'reference' => $exception->productionJob->reference,
                    'source_reference' => $exception->productionJob->source_reference,
                    'dispatch_status' => $exception->productionJob->dispatch_status,
                ] : null,
            ])->values(),
        ]);
    }

    public function resolveException(Request $request, DeliveryException $exception): JsonResponse
    {
        $validator = validator($request->all(), [
            'resolution_status' => ['required', 'string', 'in:resolved,dismissed'],
            'resolution_notes' => ['required', 'string', 'min:3', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $data = $validator->validated();

        return $this->attempt(function () use ($request, $exception, $data) {
            if ($exception->resolution_status !== DeliveryException::RESOLUTION_OPEN) {
                throw new \DomainException('This exception has already been resolved.');
            }

            $exception->forceFill([
                'resolution_status' => $data['resolution_status'],
                'resolution_notes' => $data['resolution_notes'],
                'resolved_by' => $request->user()->id,
                'resolved_at' => now(),
            ])->save();

            return ['id' => $exception->id, 'resolution_status' => $exception->resolution_status];
        });
    }

    /** Delivery operations dashboard — operational figures only, no revenue. */
    public function operations(Request $request): JsonResponse
    {
        $validator = validator($request->all(), [
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $filters = $validator->validated();

        $base = fn () => ProductionJob::query()
            ->where('fulfilment_method', ProductionJob::FULFILMENT_DELIVERY)
            ->when($filters['date_from'] ?? null, fn (Builder $q, string $date) => $q->whereDate('fulfilment_date', '>=', $date))
            ->when($filters['date_to'] ?? null, fn (Builder $q, string $date) => $q->whereDate('fulfilment_date', '<=', $date));

        $byDriver = (clone $base())->whereNotNull('driver_profile_id')
            ->select('driver_profile_id', DB::raw('count(*) as deliveries'))
            ->groupBy('driver_profile_id')
            ->pluck('deliveries', 'driver_profile_id');

        $driverNames = DriverProfile::query()->whereIn('id', $byDriver->keys())->pluck('display_name', 'id');

        $byZone = (clone $base())->whereNotNull('delivery_zone_id')
            ->join('delivery_zones', 'delivery_zones.id', '=', 'production_jobs.delivery_zone_id')
            ->select('delivery_zones.name', DB::raw('count(*) as deliveries'))
            ->groupBy('delivery_zones.name')
            ->pluck('deliveries', 'name');

        return response()->json([
            'success' => true,
            'data' => [
                'totals' => [
                    'deliveries' => (clone $base())->count(),
                    'awaiting_dispatch' => (clone $base())->where('dispatch_status', ProductionJob::DISPATCH_AWAITING)->count(),
                    'assigned' => (clone $base())->where('dispatch_status', ProductionJob::DISPATCH_ASSIGNED)->count(),
                    'in_transit' => (clone $base())->whereIn('dispatch_status', [
                        ProductionJob::DISPATCH_COLLECTED, ProductionJob::DISPATCH_IN_TRANSIT,
                    ])->count(),
                    'completed' => (clone $base())->where('dispatch_status', ProductionJob::DISPATCH_DELIVERED)->count(),
                    'failed' => (clone $base())->where('dispatch_status', ProductionJob::DISPATCH_FAILED)->count(),
                    'exceptions_open' => DeliveryException::query()->where('resolution_status', DeliveryException::RESOLUTION_OPEN)->count(),
                ],
                'drivers' => $byDriver->map(fn ($count, $id) => [
                    'id' => (int) $id,
                    'name' => $driverNames[$id] ?? 'Unknown driver',
                    'deliveries' => (int) $count,
                ])->values(),
                'zones' => $byZone->map(fn ($count, $name) => ['name' => $name, 'deliveries' => (int) $count])->values(),
                'fleet' => $this->fleet->dashboard(),
            ],
        ]);
    }

    /** Customer-safe cash-fee summary for one delivery, for dispatcher review. */
    public function cashStatus(ProductionJob $job): JsonResponse
    {
        $order = $job->sourceOrder;
        if (! $order) {
            return response()->json(['success' => false, 'message' => 'This delivery is not linked to an order.'], 404);
        }

        return response()->json(['success' => true, 'data' => [
            'order_number' => $order->order_number,
            'order_type' => $order->order_type,
            'food_amount' => $order->subtotal,
            'food_payment_status' => $order->payment_status,
            'delivery_fee' => $order->delivery_fee,
            'delivery_fee_payment_method' => $order->delivery_fee_payment_method,
            'delivery_fee_payment_status' => $order->delivery_fee_payment_status,
            'delivery_fee_confirmed_at' => $order->delivery_fee_confirmed_at,
            'cash_due' => $order->order_type === Order::TYPE_DELIVERY
                && $order->delivery_fee_payment_method === 'cash_on_delivery'
                && $order->delivery_fee_payment_status !== Order::DELIVERY_FEE_PAID
                && (float) $order->delivery_fee > 0,
        ]]);
    }
}
