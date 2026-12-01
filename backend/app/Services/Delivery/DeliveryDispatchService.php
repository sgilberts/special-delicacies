<?php

namespace App\Services\Delivery;

use App\Events\DeliveryAssignmentUpdated;
use App\Models\DeliveryAssignmentEvent;
use App\Models\DeliveryException;
use App\Models\DeliveryVehicle;
use App\Models\DriverProfile;
use App\Models\Order;
use App\Models\ProductionJob;
use App\Models\User;
use App\Services\AuditService;
use App\Services\OrderService;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Phase 24 (P24.4) — delivery dispatch on the existing Phase 17 lane.
 *
 * The production job's `dispatch_status` remains the single delivery lifecycle;
 * this service adds the driver/vehicle assignment, its history and its guards.
 * Nothing here changes an order's food amount, delivery fee or payment status.
 */
class DeliveryDispatchService
{
    /** Assignment states that occupy a driver and a vehicle. */
    public const ACTIVE_DISPATCH_STATES = [
        ProductionJob::DISPATCH_ASSIGNED,
        ProductionJob::DISPATCH_COLLECTED,
        ProductionJob::DISPATCH_IN_TRANSIT,
    ];

    /** Production states in which a delivery may be assigned to a driver. */
    public const ASSIGNABLE_JOB_STATES = [
        ProductionJob::STATUS_PACKAGED,
        ProductionJob::STATUS_READY_FOR_DISPATCH,
    ];

    public function __construct(
        private readonly DeliveryFleetService $fleet,
        private readonly OrderService $orders,
        private readonly AuditService $audit,
    ) {}

    /** Deliveries a dispatcher may act on: packaged and ready to leave the kitchen. */
    public function eligibleQuery(): Builder
    {
        return ProductionJob::query()
            ->where('fulfilment_method', ProductionJob::FULFILMENT_DELIVERY)
            ->whereIn('status', self::ASSIGNABLE_JOB_STATES)
            ->whereNotIn('dispatch_status', [ProductionJob::DISPATCH_DELIVERED])
            ->where(fn (Builder $q) => $q->whereNull('source_order_id')
                ->orWhereHas('sourceOrder', fn (Builder $order) => $order->where('status', '!=', Order::STATUS_CANCELLED)));
    }

    /**
     * The dispatch board: eligible and active deliveries, with counts.
     *
     * @return array{rows: array<int, array<string, mixed>>, counts: array<string, int>, meta: array<string, int>}
     */
    public function board(array $filters): array
    {
        $query = ProductionJob::query()
            ->where('fulfilment_method', ProductionJob::FULFILMENT_DELIVERY)
            ->with([
                'items', 'deliveryZone:id,name', 'organisation:id,name,reference',
                'driverProfile:id,user_id,display_name,reference,status,availability',
                'deliveryVehicle:id,reference,registration_number',
                'dispatchAssignee:id,name',
                'deliveryProof',
                'deliveryExceptions' => fn ($q) => $q->where('resolution_status', DeliveryException::RESOLUTION_OPEN),
            ]);

        if (! empty($filters['dispatch_status'])) {
            $query->where('dispatch_status', $filters['dispatch_status']);
        }
        if (! empty($filters['date'])) {
            $query->whereDate('fulfilment_date', $filters['date']);
        }
        if (! empty($filters['source_type'])) {
            $query->where('source_type', $filters['source_type']);
        }
        if (! empty($filters['driver_profile_id'])) {
            $query->where('driver_profile_id', (int) $filters['driver_profile_id']);
        }
        if (! empty($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $query->where(fn (Builder $q) => $q->where('reference', 'like', $search)
                ->orWhere('source_reference', 'like', $search)
                ->orWhere('customer_label', 'like', $search));
        }

        $rows = $query->orderByRaw('COALESCE(required_ready_at, fulfilment_date) asc')
            ->orderBy('id')
            ->paginate(min(max((int) ($filters['per_page'] ?? 50), 1), 100));

        return [
            'rows' => array_map(fn (ProductionJob $job) => $this->present($job), $rows->getCollection()->all()),
            'counts' => $this->counts($filters['date'] ?? null),
            'meta' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'per_page' => $rows->perPage(),
                'total' => $rows->total(),
            ],
        ];
    }

    /** @return array<string, int> */
    public function counts(?string $date = null): array
    {
        $base = fn () => ProductionJob::query()
            ->where('fulfilment_method', ProductionJob::FULFILMENT_DELIVERY)
            ->when($date, fn (Builder $q) => $q->whereDate('fulfilment_date', $date));

        return [
            'awaiting_dispatch' => $base()->where('dispatch_status', ProductionJob::DISPATCH_AWAITING)->count(),
            'ready_to_assign' => $base()->whereIn('status', self::ASSIGNABLE_JOB_STATES)
                ->where(fn (Builder $q) => $q->whereNull('dispatch_status')
                    ->orWhere('dispatch_status', ProductionJob::DISPATCH_AWAITING))->count(),
            'assigned' => $base()->where('dispatch_status', ProductionJob::DISPATCH_ASSIGNED)->count(),
            'collected' => $base()->where('dispatch_status', ProductionJob::DISPATCH_COLLECTED)->count(),
            'in_transit' => $base()->where('dispatch_status', ProductionJob::DISPATCH_IN_TRANSIT)->count(),
            'delivered' => $base()->where('dispatch_status', ProductionJob::DISPATCH_DELIVERED)->count(),
            'failed' => $base()->where('dispatch_status', ProductionJob::DISPATCH_FAILED)->count(),
            'exceptions_open' => \App\Models\DeliveryException::query()->where('resolution_status', 'open')
                ->when($date, fn (Builder $q) => $q->whereDate('reported_at', $date))->count(),
        ];
    }

    /**
     * Assign (or reassign) a delivery to an available driver.
     *
     * Runs inside a transaction that locks the job row, so two dispatchers
     * cannot assign the same delivery to different drivers at once.
     */
    public function assign(
        User $actor,
        ProductionJob $job,
        int $driverProfileId,
        ?int $vehicleId = null,
        ?string $note = null,
        ?string $reason = null,
    ): ProductionJob {
        $updated = DB::transaction(function () use ($actor, $job, $driverProfileId, $vehicleId, $note, $reason): ProductionJob {
            /** @var ProductionJob $locked */
            $locked = ProductionJob::query()->lockForUpdate()->findOrFail($job->id);

            if (! $locked->isDelivery()) {
                throw new DomainException('This production job is not a delivery.');
            }
            if (! in_array($locked->status, self::ASSIGNABLE_JOB_STATES, true)) {
                throw new DomainException('A delivery can only be assigned once the kitchen has packaged and handed it over.');
            }
            if (in_array($locked->dispatch_status, [ProductionJob::DISPATCH_DELIVERED], true)) {
                throw new DomainException('A completed delivery cannot be reassigned.');
            }
            if ($locked->sourceOrder && $locked->sourceOrder->status === Order::STATUS_CANCELLED) {
                throw new DomainException('A cancelled order cannot be dispatched.');
            }

            $driver = DriverProfile::query()->lockForUpdate()->find($driverProfileId);
            if (! $driver) {
                throw new DomainException('Select a driver from the delivery fleet.');
            }
            if (! $driver->canReceiveDeliveries()) {
                throw new DomainException('That driver is not available for a new delivery.');
            }

            $isReassignment = $locked->driver_profile_id !== null && (int) $locked->driver_profile_id !== (int) $driver->id;
            if ($locked->driver_profile_id !== null && (int) $locked->driver_profile_id === (int) $driver->id) {
                throw new DomainException('This delivery is already assigned to that driver.');
            }
            if ($isReassignment && mb_strlen(trim((string) $reason)) < 3) {
                throw new DomainException('Record a reason for reassigning this delivery.');
            }

            $this->assertDriverCapacity($locked, $driver);

            $vehicle = null;
            if ($vehicleId !== null) {
                $vehicle = DeliveryVehicle::query()->lockForUpdate()->find($vehicleId);
                if (! $vehicle) {
                    throw new DomainException('Select a vehicle from the delivery fleet.');
                }
                if (! $vehicle->isDispatchable()) {
                    throw new DomainException('That vehicle is not available for dispatch.');
                }
                if ($vehicle->assigned_driver_id !== null && (int) $vehicle->assigned_driver_id !== (int) $driver->id) {
                    throw new DomainException('That vehicle is assigned to another driver.');
                }
                $this->assertVehicleFree($locked, $vehicle);
            }

            $previousDriverId = $locked->driver_profile_id;
            $previous = $locked->dispatch_status;

            $locked->forceFill([
                'dispatch_status' => ProductionJob::DISPATCH_ASSIGNED,
                'dispatch_assigned_to' => $driver->user_id,
                'dispatch_assigned_at' => now(),
                'driver_profile_id' => $driver->id,
                'delivery_vehicle_id' => $vehicle?->id,
                'driver_accepted_at' => null,
                'driver_arrived_at' => null,
            ])->save();

            DeliveryAssignmentEvent::create([
                'production_job_id' => $locked->id,
                'event' => $isReassignment ? DeliveryAssignmentEvent::EVENT_REASSIGNED : DeliveryAssignmentEvent::EVENT_ASSIGNED,
                'from_dispatch_status' => $previous,
                'to_dispatch_status' => ProductionJob::DISPATCH_ASSIGNED,
                'driver_profile_id' => $driver->id,
                'vehicle_id' => $vehicle?->id,
                'actor_id' => $actor->id,
                'reason' => $reason,
                'meta' => ['previous_driver_profile_id' => $previousDriverId, 'note' => $note],
            ]);

            $this->audit->log($actor, $isReassignment ? 'delivery.dispatch.reassigned' : 'delivery.dispatch.assigned',
                ($isReassignment ? 'Reassigned' : 'Assigned').' delivery '.$locked->reference.' to driver '.$driver->reference,
                $locked,
                ['driver_profile_id' => $previousDriverId],
                ['driver_profile_id' => $driver->id, 'vehicle_id' => $vehicle?->id, 'reason' => $reason]);

            if ($previousDriverId !== null && (int) $previousDriverId !== (int) $driver->id) {
                $previousDriver = DriverProfile::query()->find($previousDriverId);
                if ($previousDriver) {
                    $this->fleet->refreshAvailability($previousDriver);
                }
            }
            $this->fleet->refreshAvailability($driver);

            return $locked->fresh(['driverProfile', 'deliveryVehicle', 'items']);
        });

        DeliveryAssignmentUpdated::dispatch($updated);

        return $updated;
    }

    /** Cancel an active assignment, returning the delivery to the awaiting queue. */
    public function cancelAssignment(User $actor, ProductionJob $job, string $reason): ProductionJob
    {
        if (mb_strlen(trim($reason)) < 3) {
            throw new DomainException('Record a reason for cancelling this assignment.');
        }

        $updated = DB::transaction(function () use ($actor, $job, $reason): ProductionJob {
            /** @var ProductionJob $locked */
            $locked = ProductionJob::query()->lockForUpdate()->findOrFail($job->id);

            if (! $locked->hasActiveAssignment()) {
                throw new DomainException('This delivery has no active assignment to cancel.');
            }
            if (in_array($locked->dispatch_status, [ProductionJob::DISPATCH_COLLECTED, ProductionJob::DISPATCH_IN_TRANSIT], true)) {
                throw new DomainException('A delivery already collected from the restaurant cannot have its assignment cancelled.');
            }

            $previousDriverId = $locked->driver_profile_id;
            $previous = $locked->dispatch_status;

            $locked->forceFill([
                'dispatch_status' => ProductionJob::DISPATCH_AWAITING,
                'dispatch_assigned_to' => null,
                'dispatch_assigned_at' => null,
                'driver_profile_id' => null,
                'delivery_vehicle_id' => null,
                'driver_accepted_at' => null,
                'driver_arrived_at' => null,
            ])->save();

            DeliveryAssignmentEvent::create([
                'production_job_id' => $locked->id,
                'event' => DeliveryAssignmentEvent::EVENT_CANCELLED,
                'from_dispatch_status' => $previous,
                'to_dispatch_status' => ProductionJob::DISPATCH_AWAITING,
                'driver_profile_id' => $previousDriverId,
                'actor_id' => $actor->id,
                'reason' => $reason,
            ]);

            $this->audit->log($actor, 'delivery.dispatch.assignment_cancelled',
                'Cancelled assignment for '.$locked->reference, $locked,
                ['driver_profile_id' => $previousDriverId], ['dispatch_status' => ProductionJob::DISPATCH_AWAITING, 'reason' => $reason]);

            if ($previousDriverId) {
                $driver = DriverProfile::query()->find($previousDriverId);
                if ($driver) {
                    $this->fleet->refreshAvailability($driver);
                }
            }

            return $locked->fresh(['driverProfile', 'deliveryVehicle', 'items']);
        });

        DeliveryAssignmentUpdated::dispatch($updated);

        return $updated;
    }

    /**
     * Confirm that a cash delivery fee was received.
     *
     * This records the receipt through the existing order service — it never
     * creates a gateway payment and never marks the food amount paid.
     */
    public function confirmCashCollection(User $actor, ProductionJob $job, ?string $note = null): Order
    {
        $order = $job->sourceOrder;
        if (! $order || $order->order_type !== Order::TYPE_DELIVERY) {
            throw new DomainException('This delivery is not linked to a customer delivery order.');
        }
        if ($order->delivery_fee_payment_method !== 'cash_on_delivery') {
            throw new DomainException('This order has no cash-on-delivery fee to confirm.');
        }
        if ((float) $order->delivery_fee <= 0) {
            throw new DomainException('This order has no delivery fee to confirm.');
        }
        if ($order->delivery_fee_payment_status === Order::DELIVERY_FEE_PAID) {
            throw new DomainException('The cash delivery fee is already confirmed for this order.');
        }

        $confirmed = $this->orders->confirmDeliveryFeeCash($order, $actor);

        $this->audit->log($actor, 'delivery.cash_fee.confirmed',
            'Confirmed cash delivery fee for order '.$order->order_number, $order,
            ['delivery_fee_payment_status' => $order->delivery_fee_payment_status],
            ['delivery_fee_payment_status' => Order::DELIVERY_FEE_PAID, 'note' => $note]);

        return $confirmed;
    }

    private function assertDriverCapacity(ProductionJob $job, DriverProfile $driver): void
    {
        $limit = max(1, (int) config('delivery.driver_active_delivery_limit', 1));

        $active = ProductionJob::query()
            ->where('driver_profile_id', $driver->id)
            ->whereIn('dispatch_status', self::ACTIVE_DISPATCH_STATES)
            ->whereKeyNot($job->id)
            ->count();

        if ($active >= $limit) {
            throw new DomainException("Driver {$driver->display_name} already has the maximum of {$limit} active delivery(ies).");
        }
    }

    private function assertVehicleFree(ProductionJob $job, DeliveryVehicle $vehicle): void
    {
        $inUse = ProductionJob::query()
            ->where('delivery_vehicle_id', $vehicle->id)
            ->whereIn('dispatch_status', self::ACTIVE_DISPATCH_STATES)
            ->whereKeyNot($job->id)
            ->exists();

        if ($inUse) {
            throw new DomainException('That vehicle is already carrying another delivery.');
        }
    }

    /**
     * Customer-safe and dispatcher-safe delivery projection. No address, phone
     * number or personal driver detail leaves the dispatch board.
     *
     * @return array<string, mixed>
     */
    public function present(ProductionJob $job): array
    {
        $openExceptions = $job->relationLoaded('deliveryExceptions')
            ? $job->deliveryExceptions->count()
            : $job->deliveryExceptions()->where('resolution_status', 'open')->count();

        return [
            'id' => $job->id,
            'reference' => $job->reference,
            'source_type' => $job->source_type,
            'source_reference' => $job->source_reference,
            'status' => $job->status,
            'dispatch_status' => $job->dispatch_status,
            'dispatch_label' => ProductionJob::DISPATCH_LABELS[$job->dispatch_status] ?? null,
            'fulfilment_date' => $job->fulfilment_date?->toDateString(),
            'required_ready_at' => $job->required_ready_at,
            'customer_label' => $job->customer_label,
            'delivery_zone' => $job->deliveryZone?->name,
            'organisation' => $job->organisation?->name,
            'item_count' => $job->relationLoaded('items') ? $job->items->count() : null,
            'driver' => $job->driverProfile ? [
                'id' => $job->driverProfile->id,
                'reference' => $job->driverProfile->reference,
                'display_name' => $job->driverProfile->display_name,
                'availability' => $job->driverProfile->availability,
            ] : null,
            'vehicle' => $job->deliveryVehicle ? [
                'id' => $job->deliveryVehicle->id,
                'reference' => $job->deliveryVehicle->reference,
                'registration_number' => $job->deliveryVehicle->registration_number,
            ] : null,
            'assigned_at' => $job->dispatch_assigned_at,
            'accepted_at' => $job->driver_accepted_at,
            'arrived_at' => $job->driver_arrived_at,
            'collected_at' => $job->collected_at,
            'dispatched_at' => $job->dispatched_at,
            'delivered_at' => $job->delivery_completed_at,
            'failed_at' => $job->delivery_failed_at,
            'failure_reason' => $job->delivery_failure_reason,
            'has_proof' => $job->relationLoaded('deliveryProof') ? $job->deliveryProof !== null : null,
            'open_exceptions' => $openExceptions,
            'can_assign' => in_array($job->status, self::ASSIGNABLE_JOB_STATES, true)
                && $job->dispatch_status !== ProductionJob::DISPATCH_DELIVERED,
        ];
    }
}
