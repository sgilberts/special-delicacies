<?php

namespace App\Services;

use App\Models\CateringOrderDetail;
use App\Models\CateringRequest;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\User;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Phase 12 — catering production planning and fulfilment.
 *
 * Every stage change is authorised, validated against the catering stage map,
 * mirrored into the existing order status where a valid transition exists, and
 * recorded on the request history.
 */
class CateringFulfilmentService
{
    /** Catering stage → canonical order status. */
    private const ORDER_TARGET = [
        CateringOrderDetail::STAGE_SCHEDULED => Order::STATUS_CONFIRMED,
        CateringOrderDetail::STAGE_PREPARING => Order::STATUS_PREPARING,
        CateringOrderDetail::STAGE_QUALITY_CHECK => Order::STATUS_PREPARING,
        CateringOrderDetail::STAGE_PACKED => Order::STATUS_READY,
        CateringOrderDetail::STAGE_READY_COLLECTION => Order::STATUS_READY,
        CateringOrderDetail::STAGE_READY_DISPATCH => Order::STATUS_READY,
        CateringOrderDetail::STAGE_DISPATCHED => Order::STATUS_OUT_FOR_DELIVERY,
        CateringOrderDetail::STAGE_DELIVERED => Order::STATUS_DELIVERED,
        CateringOrderDetail::STAGE_COLLECTED => Order::STATUS_COMPLETED,
        CateringOrderDetail::STAGE_COMPLETED => Order::STATUS_COMPLETED,
    ];

    private const STAGE_TIMESTAMPS = [
        CateringOrderDetail::STAGE_QUALITY_CHECK => 'quality_checked_at',
        CateringOrderDetail::STAGE_PACKED => 'packed_at',
        CateringOrderDetail::STAGE_DISPATCHED => 'dispatched_at',
        CateringOrderDetail::STAGE_DELIVERED => 'delivered_at',
        CateringOrderDetail::STAGE_COLLECTED => 'collected_at',
        CateringOrderDetail::STAGE_COMPLETED => 'completed_at',
    ];

    public function __construct(
        private readonly CateringRequestService $requests,
        private readonly AuditService $audit,
    ) {}

    public function updatePlanning(User $actor, CateringRequest $catering, array $payload, Request $request): CateringOrderDetail
    {
        return DB::transaction(function () use ($actor, $catering, $payload, $request): CateringOrderDetail {
            $locked = CateringRequest::query()->lockForUpdate()->findOrFail($catering->id);
            $detail = $locked->detail;
            if (! $detail) {
                throw new DomainException('This request has not been confirmed as a production order yet.');
            }
            if (in_array($detail->stage, [CateringOrderDetail::STAGE_COMPLETED, CateringOrderDetail::STAGE_CANCELLED], true)) {
                throw new DomainException('A completed or cancelled order cannot be replanned.');
            }

            $changed = [];
            if (array_key_exists('prep_notes', $payload)) {
                $detail->prep_notes = $payload['prep_notes'];
                $changed[] = 'prep_notes';
            }
            if (array_key_exists('assigned_staff_id', $payload)) {
                $staffId = $payload['assigned_staff_id'];
                if ($staffId !== null && ! User::query()->whereKey($staffId)->where('is_active', true)->exists()) {
                    throw new DomainException('Select an active staff member.');
                }
                $detail->assigned_staff_id = $staffId;
                $locked->assigned_staff_id = $staffId;
                $locked->save();
                $changed[] = 'assigned_staff_id';
            }
            if (array_key_exists('dispatch_notes', $payload)) {
                $detail->dispatch_notes = $payload['dispatch_notes'];
                $changed[] = 'dispatch_notes';
            }
            $detail->save();

            $this->requests->recordEvent($locked, 'staff', $actor, 'production_updated', $locked->status, $locked->status, $request, ['fields' => $changed]);
            $this->audit->log($actor, 'catering.production.updated', 'Updated catering production planning', $locked, null, ['fields' => $changed], $request);

            return $detail->fresh();
        });
    }

    public function advance(User $actor, CateringRequest $catering, string $stage, array $payload, Request $request): CateringOrderDetail
    {
        $detail = DB::transaction(function () use ($actor, $catering, $stage, $payload, $request): CateringOrderDetail {
            /** @var CateringRequest $locked */
            $locked = CateringRequest::query()->lockForUpdate()->findOrFail($catering->id);
            $detail = $locked->detail;
            if (! $detail) {
                throw new DomainException('This request has not been confirmed as a production order yet.');
            }
            if (! $detail->canTransitionTo($stage)) {
                throw new DomainException("The catering order cannot move from {$detail->stage} to {$stage}.");
            }

            if ($stage === CateringOrderDetail::STAGE_READY_COLLECTION && $locked->fulfilment_method !== CateringRequest::FULFILMENT_COLLECTION) {
                throw new DomainException('A delivered catering order is dispatched, not collected.');
            }
            if (in_array($stage, [CateringOrderDetail::STAGE_READY_DISPATCH, CateringOrderDetail::STAGE_DISPATCHED], true)
                && $locked->fulfilment_method !== CateringRequest::FULFILMENT_DELIVERY) {
                throw new DomainException('A collection catering order has no dispatch stage.');
            }
            if ($stage === CateringOrderDetail::STAGE_CANCELLED) {
                throw new DomainException('Use the cancellation action to cancel a catering order.');
            }

            $order = Order::query()->lockForUpdate()->find($detail->order_id);
            if ($order && isset(self::ORDER_TARGET[$stage])) {
                $this->syncOrder($order, self::ORDER_TARGET[$stage], $actor, 'Catering stage: '.str_replace('_', ' ', $stage));
            }

            $oldStage = $detail->stage;
            $detail->stage = $stage;
            if (isset(self::STAGE_TIMESTAMPS[$stage])) {
                $detail->{self::STAGE_TIMESTAMPS[$stage]} = now();
            }
            if ($stage === CateringOrderDetail::STAGE_QUALITY_CHECK) {
                $detail->quality_checked_by = $actor->id;
            }
            if ($stage === CateringOrderDetail::STAGE_PACKED) {
                $detail->packed_by = $actor->id;
            }
            if (array_key_exists('dispatch_notes', $payload)) {
                $detail->dispatch_notes = $payload['dispatch_notes'];
            }
            $detail->save();

            $oldRequestStatus = $locked->status;
            if ($locked->status === CateringRequest::STATUS_CONFIRMED) {
                $locked->forceFill(['status' => CateringRequest::STATUS_IN_PROGRESS])->save();
            }
            if ($stage === CateringOrderDetail::STAGE_COMPLETED) {
                $locked->forceFill([
                    'status' => CateringRequest::STATUS_COMPLETED,
                    'completed_at' => now(),
                ])->save();
            }

            $this->requests->recordEvent($locked, 'staff', $actor, 'stage_'.$stage, $oldRequestStatus, $locked->status, $request, [
                'from_stage' => $oldStage,
                'to_stage' => $stage,
                'order_status' => $order?->fresh()->status,
            ]);
            $this->audit->log($actor, 'catering.fulfilment.'.$stage, 'Advanced catering fulfilment', $locked, ['stage' => $oldStage], ['stage' => $stage], $request);

            return $detail->fresh();
        });

        // Phase 17: keep the unified production job in step with the catering stage.
        app(ProductionJobService::class)->attemptSyncFromCatering($catering, $actor);

        return $detail;
    }

    public function cancel(User $actor, CateringRequest $catering, string $reason, Request $request): CateringRequest
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new DomainException('Record a reason for cancelling this catering request.');
        }

        return DB::transaction(function () use ($actor, $catering, $reason, $request): CateringRequest {
            /** @var CateringRequest $locked */
            $locked = CateringRequest::query()->lockForUpdate()->findOrFail($catering->id);
            if ($locked->isTerminal()) {
                throw new DomainException('This request is already closed.');
            }

            $old = $locked->status;
            $detail = $locked->detail;
            if ($detail) {
                // Cancellation follows the existing order transition rules:
                // once preparation starts, a normal order can no longer be
                // cancelled, so catering cancellation is limited to planning.
                if (! in_array($detail->stage, [CateringOrderDetail::STAGE_PLANNING, CateringOrderDetail::STAGE_SCHEDULED], true)) {
                    throw new DomainException('A catering order can only be cancelled before preparation starts.');
                }
                $order = Order::query()->lockForUpdate()->find($detail->order_id);
                if ($order && $order->status !== Order::STATUS_CANCELLED) {
                    if (! $order->canTransitionTo(Order::STATUS_CANCELLED)) {
                        throw new DomainException('The linked order can no longer be cancelled.');
                    }
                    $this->syncOrder($order, Order::STATUS_CANCELLED, $actor, 'Catering request cancelled: '.$reason);
                }
                $detail->forceFill([
                    'stage' => CateringOrderDetail::STAGE_CANCELLED,
                    'cancelled_reason' => $reason,
                ])->save();
            }

            $locked->forceFill([
                'status' => CateringRequest::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'decline_reason' => $locked->decline_reason ?: $reason,
            ])->save();

            $this->requests->recordEvent($locked, 'staff', $actor, 'cancelled', $old, $locked->status, $request, ['reason' => $reason]);
            $this->audit->log($actor, 'catering.request.cancelled', 'Cancelled catering request', $locked, ['status' => $old], ['status' => $locked->status], $request);

            return $locked->fresh(['items', 'detail']);
        });
    }

    private function syncOrder(Order $order, string $target, User $actor, string $note): void
    {
        if ($order->status === $target) {
            return;
        }
        if (! $order->canTransitionTo($target)) {
            throw new DomainException("The linked order cannot move from {$order->status} to {$target}.");
        }
        $old = $order->status;
        $order->status = $target;
        $order->save();

        OrderStatusHistory::create([
            'order_id' => $order->id,
            'previous_status' => $old,
            'new_status' => $target,
            'changed_by' => $actor->id,
            'note' => $note,
        ]);
    }
}
