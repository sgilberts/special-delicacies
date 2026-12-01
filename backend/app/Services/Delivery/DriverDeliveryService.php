<?php

namespace App\Services\Delivery;

use App\Events\DeliveryAssignmentUpdated;
use App\Events\DeliveryTrackingMilestone;
use App\Models\DeliveryAssignmentEvent;
use App\Models\DeliveryException;
use App\Models\DeliveryProof;
use App\Models\Order;
use App\Models\ProductionJob;
use App\Models\User;
use App\Services\AuditService;
use App\Services\ProductionWorkflowService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Phase 24 (P24.5, P24.7) — the authenticated driver delivery workspace.
 *
 * Every action is validated on the server against the delivery's own state and
 * the signed-in driver's assignment. A driver can never reach another driver's
 * delivery by changing an identifier. Completion requires recorded evidence and
 * records no payment: the delivery fee and food amount keep their own status.
 */
class DriverDeliveryService
{
    public function __construct(
        private readonly ProductionWorkflowService $workflow,
        private readonly DeliveryFleetService $fleet,
        private readonly AuditService $audit,
    ) {}

    /** Deliveries the signed-in driver may act on: their own assignments only. */
    public function forUser(User $user): Builder
    {
        return ProductionJob::query()
            ->where('fulfilment_method', ProductionJob::FULFILMENT_DELIVERY)
            ->where(function (Builder $query) use ($user): void {
                $query->where('dispatch_assigned_to', $user->id)
                    ->orWhereHas('driverProfile', fn (Builder $driver) => $driver->where('user_id', $user->id));
            });
    }

    /**
     * @return array{current: ?array<string, mixed>, sections: array<string, array<int, array<string, mixed>>>, counts: array<string, int>}
     */
    public function board(User $user): array
    {
        $jobs = $this->forUser($user)
            ->with(['items', 'deliveryZone:id,name', 'deliveryProof', 'deliveryExceptions', 'sourceOrder'])
            ->orderByRaw('COALESCE(required_ready_at, fulfilment_date) asc')
            ->orderBy('id')
            ->get();

        $sections = [
            'assigned' => [], 'collected' => [], 'in_transit' => [], 'completed' => [], 'exceptions' => [],
        ];

        foreach ($jobs as $job) {
            $row = $this->present($job, $user);

            match ($job->dispatch_status) {
                ProductionJob::DISPATCH_ASSIGNED => $sections['assigned'][] = $row,
                ProductionJob::DISPATCH_COLLECTED => $sections['collected'][] = $row,
                ProductionJob::DISPATCH_IN_TRANSIT => $sections['in_transit'][] = $row,
                ProductionJob::DISPATCH_DELIVERED => $sections['completed'][] = $row,
                default => null,
            };

            if ($job->deliveryExceptions->contains(fn (DeliveryException $e) => $e->resolution_status === DeliveryException::RESOLUTION_OPEN)) {
                $sections['exceptions'][] = $row;
            }
        }

        $current = $sections['in_transit'][0] ?? $sections['collected'][0] ?? $sections['assigned'][0] ?? null;

        return [
            'current' => $current,
            'sections' => $sections,
            'counts' => array_map(fn (array $rows) => count($rows), $sections),
        ];
    }

    /**
     * Delivery detail for the assigned driver: address, instructions and the
     * cash-fee collection instruction where one applies. Never another driver's
     * delivery and never internal financial configuration.
     *
     * @return array<string, mixed>
     */
    public function present(ProductionJob $job, User $user): array
    {
        $this->assertOwnership($user, $job);

        $order = $job->sourceOrder;
        $cashDue = $order
            && $order->order_type === Order::TYPE_DELIVERY
            && $order->delivery_fee_payment_method === 'cash_on_delivery'
            && $order->delivery_fee_payment_status !== Order::DELIVERY_FEE_PAID
            && (float) $order->delivery_fee > 0;

        return [
            'id' => $job->id,
            'reference' => $job->reference,
            'source_type' => $job->source_type,
            'order_number' => $order?->order_number,
            'dispatch_status' => $job->dispatch_status,
            'dispatch_label' => ProductionJob::DISPATCH_LABELS[$job->dispatch_status] ?? null,
            'status' => $job->status,
            'customer_label' => $job->customer_label,
            'customer_phone' => $order?->customer_phone,
            'delivery_address' => $job->delivery_address,
            'delivery_zone' => $job->deliveryZone?->name,
            'delivery_instructions' => $job->delivery_instructions,
            'required_ready_at' => $job->required_ready_at,
            'assigned_at' => $job->dispatch_assigned_at,
            'accepted_at' => $job->driver_accepted_at,
            'arrived_at' => $job->driver_arrived_at,
            'collected_at' => $job->collected_at,
            'dispatched_at' => $job->dispatched_at,
            'delivered_at' => $job->delivery_completed_at,
            'items' => $job->relationLoaded('items')
                ? $job->items->map(fn ($item) => ['name' => $item->item_name ?? $item->name, 'quantity' => $item->quantity])->values()
                : [],
            'cash_delivery_fee_due' => $cashDue,
            'cash_delivery_fee_amount' => $cashDue ? (string) $order->delivery_fee : null,
            'has_proof' => $job->relationLoaded('deliveryProof') ? $job->deliveryProof !== null : $job->deliveryProof()->exists(),
            'exceptions' => $job->deliveryExceptions->map(fn (DeliveryException $e) => [
                'id' => $e->id,
                'category' => $e->category,
                'category_label' => DeliveryException::CATEGORY_LABELS[$e->category] ?? $e->category,
                'description' => $e->description,
                'reported_at' => $e->reported_at,
                'resolution_status' => $e->resolution_status,
            ])->values(),
        ];
    }

    public function accept(User $user, ProductionJob $job): ProductionJob
    {
        return $this->driverAction($user, $job, function (ProductionJob $locked) use ($user): ProductionJob {
            if ($locked->dispatch_status !== ProductionJob::DISPATCH_ASSIGNED) {
                throw new DomainException('Only an assigned delivery can be accepted.');
            }
            if ($locked->driver_accepted_at) {
                throw new DomainException('This delivery has already been accepted.');
            }

            $locked->forceFill(['driver_accepted_at' => now()])->save();
            $this->recordEvent($locked, DeliveryAssignmentEvent::EVENT_ACCEPTED, $user, null);

            return $locked;
        });
    }

    public function arrive(User $user, ProductionJob $job): ProductionJob
    {
        return $this->driverAction($user, $job, function (ProductionJob $locked) use ($user): ProductionJob {
            if (! in_array($locked->dispatch_status, [ProductionJob::DISPATCH_ASSIGNED, ProductionJob::DISPATCH_COLLECTED], true)) {
                throw new DomainException('Arrival can only be recorded for an assigned or collected delivery.');
            }
            if ($locked->driver_arrived_at) {
                throw new DomainException('Arrival at the restaurant has already been recorded.');
            }

            $locked->forceFill(['driver_arrived_at' => now()])->save();
            $this->recordEvent($locked, DeliveryAssignmentEvent::EVENT_ARRIVED, $user, null);

            return $locked;
        });
    }

    public function collect(User $user, ProductionJob $job): ProductionJob
    {
        return $this->transition($user, $job, ProductionJob::DISPATCH_COLLECTED);
    }

    public function start(User $user, ProductionJob $job): ProductionJob
    {
        return $this->transition($user, $job, ProductionJob::DISPATCH_IN_TRANSIT);
    }

    public function progress(User $user, ProductionJob $job, string $note): ProductionJob
    {
        if (mb_strlen(trim($note)) < 3) {
            throw new DomainException('Add a short progress note.');
        }

        return $this->driverAction($user, $job, function (ProductionJob $locked) use ($user, $note): ProductionJob {
            if (! $locked->hasActiveAssignment()) {
                throw new DomainException('Progress can only be recorded for an active delivery.');
            }
            $this->recordEvent($locked, DeliveryAssignmentEvent::EVENT_PROGRESS, $user, $note);

            return $locked;
        }, dispatch: false);
    }

    /**
     * Complete a delivery with the approved evidence: recipient confirmation.
     * The proof row and the completion commit together, and a delivery can only
     * be completed once.
     *
     * @param  array{recipient_name: string, method?: string, notes?: ?string}  $proof
     */
    public function complete(User $user, ProductionJob $job, array $proof): ProductionJob
    {
        $recipient = trim((string) ($proof['recipient_name'] ?? ''));
        if (mb_strlen($recipient) < 2) {
            throw new DomainException('Record who received the delivery.');
        }

        $method = $proof['method'] ?? DeliveryProof::METHOD_RECIPIENT;
        $approved = (array) config('delivery.approved_proof_methods', [DeliveryProof::METHOD_RECIPIENT]);
        if (! in_array($method, $approved, true)) {
            throw new DomainException('That proof-of-delivery method is not approved.');
        }

        return $this->driverAction($user, $job, function (ProductionJob $locked) use ($user, $recipient, $method, $proof): ProductionJob {
            if ($locked->dispatch_status !== ProductionJob::DISPATCH_IN_TRANSIT) {
                throw new DomainException('A delivery can only be completed once it is in transit.');
            }
            if (DeliveryProof::query()->where('production_job_id', $locked->id)->exists()) {
                throw new DomainException('Proof of delivery has already been recorded for this delivery.');
            }

            DeliveryProof::create([
                'production_job_id' => $locked->id,
                'method' => $method,
                'recipient_name' => $recipient,
                'notes' => $proof['notes'] ?? null,
                'recorded_by' => $user->id,
                'recorded_at' => now(),
            ]);

            $this->recordEvent($locked, DeliveryAssignmentEvent::EVENT_STATUS, $user, 'Delivery completed', [
                'proof_method' => $method,
            ]);

            return $this->workflow->updateDispatch($user, $locked, ProductionJob::DISPATCH_DELIVERED, [
                'note' => 'Delivered to '.$recipient,
            ]);
        });
    }

    /**
     * Report a delivery problem. Recording an exception has no financial
     * consequence: no refund, credit or order cancellation is created.
     *
     * @param  array{category: string, description: string, fail?: bool}  $data
     */
    public function reportException(User $user, ProductionJob $job, array $data): ProductionJob
    {
        $category = $data['category'] ?? null;
        if (! in_array($category, DeliveryException::CATEGORIES, true)) {
            throw new DomainException('Select a valid delivery exception category.');
        }
        $description = trim((string) ($data['description'] ?? ''));
        if (mb_strlen($description) < 5) {
            throw new DomainException('Describe the delivery problem.');
        }

        return $this->driverAction($user, $job, function (ProductionJob $locked) use ($user, $category, $description, $data): ProductionJob {
            if (! $locked->hasActiveAssignment()) {
                throw new DomainException('An exception can only be reported for an active delivery.');
            }

            DeliveryException::create([
                'production_job_id' => $locked->id,
                'category' => $category,
                'description' => $description,
                'reported_by' => $user->id,
                'reported_at' => now(),
                'delivery_state' => $locked->dispatch_status,
                'resolution_status' => DeliveryException::RESOLUTION_OPEN,
            ]);

            $this->recordEvent($locked, DeliveryAssignmentEvent::EVENT_EXCEPTION, $user, $description, [
                'category' => $category,
            ]);

            if (! empty($data['fail'])) {
                return $this->workflow->updateDispatch($user, $locked, ProductionJob::DISPATCH_FAILED, [
                    'reason' => $description,
                ]);
            }

            return $locked;
        });
    }

    /** Shared transition path: ownership, lock, delegated dispatch transition. */
    private function transition(User $user, ProductionJob $job, string $target): ProductionJob
    {
        return $this->driverAction($user, $job, function (ProductionJob $locked) use ($user, $target): ProductionJob {
            return $this->workflow->updateDispatch($user, $locked, $target);
        });
    }

    /**
     * Run a driver action inside a transaction that locks the job row, after
     * proving the signed-in user owns this delivery.
     *
     * @param  callable(ProductionJob): ProductionJob  $action
     */
    private function driverAction(User $user, ProductionJob $job, callable $action, bool $dispatch = true): ProductionJob
    {
        $updated = DB::transaction(function () use ($user, $job, $action): ProductionJob {
            /** @var ProductionJob $locked */
            $locked = ProductionJob::query()->lockForUpdate()->with(['sourceOrder', 'driverProfile'])->findOrFail($job->id);
            $this->assertOwnership($user, $locked);

            return $action($locked)->fresh(['items', 'driverProfile', 'deliveryVehicle']);
        });

        $this->fleet->refreshAvailabilityForJob($updated);

        if ($dispatch) {
            DeliveryAssignmentUpdated::dispatch($updated);
            $this->broadcastCustomerMilestone($updated);
        }

        return $updated;
    }

    private function assertOwnership(User $user, ProductionJob $job): void
    {
        if (! $job->isDelivery()) {
            throw new AuthorizationException('This production job is not a delivery.');
        }

        $owns = (int) $job->dispatch_assigned_to === (int) $user->id;
        if (! $owns) {
            $owns = $job->driverProfile && (int) $job->driverProfile->user_id === (int) $user->id;
        }

        if (! $owns) {
            throw new AuthorizationException('You can only act on deliveries assigned to you.');
        }
    }

    private function recordEvent(ProductionJob $job, string $event, User $user, ?string $reason, array $meta = []): void
    {
        DeliveryAssignmentEvent::create([
            'production_job_id' => $job->id,
            'event' => $event,
            'from_dispatch_status' => $job->dispatch_status,
            'to_dispatch_status' => $job->dispatch_status,
            'driver_profile_id' => $job->driver_profile_id,
            'vehicle_id' => $job->delivery_vehicle_id,
            'actor_id' => $user->id,
            'reason' => $reason,
            'meta' => $meta === [] ? null : $meta,
        ]);

        $this->audit->log($user, 'delivery.driver.'.$event, 'Driver action on '.$job->reference, $job,
            null, ['event' => $event, 'note' => $reason]);
    }

    /** Customer-safe milestone on the existing tracking channel. */
    private function broadcastCustomerMilestone(ProductionJob $job): void
    {
        $orderNumber = $job->sourceOrder?->order_number;
        if ($orderNumber) {
            DeliveryTrackingMilestone::dispatch($job, $orderNumber);
        }
    }
}
