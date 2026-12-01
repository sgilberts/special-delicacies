<?php

namespace App\Services;

use App\Models\CateringRequest;
use App\Models\CommercialDocument;
use App\Models\CorporateMealOrder;
use App\Models\DeliveryAssignmentEvent;
use App\Models\Order;
use App\Models\ProductionJob;
use App\Models\Reservation;
use App\Models\SchoolMealOrder;
use Carbon\Carbon;
use DateTimeInterface;

/**
 * Phase 18 — the unified tracking timeline.
 *
 * One presentation layer over the lifecycles that already exist: ordinary
 * orders, catering requests, corporate and school programmes, reservations and
 * commercial documents. Nothing here invents a status, a timestamp or an event:
 * every entry is derived from an authoritative record written by the service
 * that owns that business state. The tracking layer is read-only.
 */
class TrackingTimeline
{
    public const ORDER_LABELS = [
        Order::STATUS_PENDING => 'Order received',
        Order::STATUS_CONFIRMED => 'Order confirmed',
        Order::STATUS_PREPARING => 'Being prepared',
        Order::STATUS_READY => 'Ready',
        Order::STATUS_OUT_FOR_DELIVERY => 'Out for delivery',
        Order::STATUS_DELIVERED => 'Delivered',
        Order::STATUS_COMPLETED => 'Completed',
        Order::STATUS_CANCELLED => 'Cancelled',
    ];

    public const ORDER_NEXT_STEPS = [
        Order::STATUS_PENDING => 'We will confirm your order shortly.',
        Order::STATUS_CONFIRMED => 'Your order is confirmed and waiting for the kitchen.',
        Order::STATUS_PREPARING => 'Your order is being prepared.',
        Order::STATUS_READY => 'Your order is ready.',
        Order::STATUS_OUT_FOR_DELIVERY => 'Your order is on its way.',
        Order::STATUS_DELIVERED => 'Your order has been delivered.',
        Order::STATUS_COMPLETED => 'This order is complete.',
        Order::STATUS_CANCELLED => 'This order was cancelled.',
    ];

    public const CATERING_ACTION_LABELS = [
        'submitted' => 'Request received',
        'review' => 'Under review',
        'clarify' => 'More information requested',
        'start_quotation' => 'Quotation preparation started',
        'quotation_prepared' => 'Quotation prepared',
        'quotation_issued' => 'Quotation issued',
        'quotation_revised' => 'Quotation revised',
        'quotation_approved' => 'Quotation accepted',
        'quotation_declined' => 'Quotation declined',
        'invoice_issued' => 'Invoice issued',
        'payment_schedule_updated' => 'Payment schedule updated',
        'order_confirmed' => 'Order confirmed',
        'cancelled' => 'Cancelled',
        'decline' => 'Request declined',
        'production_updated' => 'Production updated',
    ];

    public const CATERING_NEXT_STEPS = [
        CateringRequest::STATUS_RECEIVED => 'We will review your request and respond with a quotation.',
        CateringRequest::STATUS_UNDER_REVIEW => 'Our team is reviewing the details of your event.',
        CateringRequest::STATUS_AWAITING_CLARIFICATION => 'We need a little more information before quoting.',
        CateringRequest::STATUS_QUOTATION_PREPARATION => 'Your quotation is being prepared.',
        CateringRequest::STATUS_QUOTATION_ISSUED => 'Review the quotation and accept it from your account.',
        CateringRequest::STATUS_AWAITING_PAYMENT => 'Pay the deposit to confirm your event.',
        CateringRequest::STATUS_CONFIRMED => 'Your event is confirmed and scheduled for production.',
        CateringRequest::STATUS_IN_PROGRESS => 'Your event is in production.',
        CateringRequest::STATUS_COMPLETED => 'This event is complete.',
        CateringRequest::STATUS_DECLINED => 'This request could not be accepted.',
        CateringRequest::STATUS_CANCELLED => 'This request was cancelled.',
    ];

    public const RESERVATION_EVENT_LABELS = [
        'submitted' => 'Request received',
        'approved' => 'Reservation approved',
        'declined' => 'Reservation declined',
        'awaiting_payment' => 'Deposit requested',
        'deposit_verified' => 'Deposit received',
        'confirmed' => 'Reservation confirmed',
        'modified' => 'Reservation updated',
        'cancelled' => 'Reservation cancelled',
        'hold_expired' => 'Hold expired',
        'reminder' => 'Upcoming reservation reminder',
        'completed' => 'Reservation completed',
        'late_payment' => 'Payment received — staff review required',
    ];

    public const RESERVATION_NEXT_STEPS = [
        Reservation::STATUS_PENDING => 'We will review your request and confirm availability.',
        Reservation::STATUS_AWAITING_PAYMENT => 'Pay the deposit to confirm the reservation.',
        Reservation::STATUS_CONFIRMED => 'Your reservation is confirmed.',
        Reservation::STATUS_DECLINED => 'This reservation could not be accommodated.',
        Reservation::STATUS_CANCELLED => 'This reservation was cancelled.',
        Reservation::STATUS_EXPIRED => 'This hold expired before the deposit was received.',
        Reservation::STATUS_COMPLETED => 'Thank you for dining with us.',
    ];

    /** @return array{current_status: string, next_step: ?string, events: array<int, array<string, mixed>>} */
    public function order(Order $order): array
    {
        $order->loadMissing('statusHistories');

        $events = [$this->event('order-placed', $order->created_at, 'Order received', Order::STATUS_PENDING, 10)];

        // Phase 24: the delivery lane owns the dispatch milestones. Its own
        // records decide which of them happened and when, so the order's
        // mirrored status history never repeats a delivery milestone or runs
        // ahead of the event it depends on.
        $delivery = $this->deliveryLifecycle($order);

        foreach ($order->statusHistories as $history) {
            if ($history->new_status === Order::STATUS_PENDING) {
                continue;
            }
            if (in_array($history->new_status, $delivery['supersedes'], true)) {
                continue;
            }
            $events[] = $this->event(
                'order-status-'.$history->id,
                $history->created_at,
                $this->orderLabel($history->new_status, $order->order_type),
                $history->new_status,
                20,
            );
        }

        foreach ($delivery['events'] as $milestone) {
            $events[] = $milestone;
        }

        return $this->result($events, $order->status, self::ORDER_NEXT_STEPS[$order->status] ?? null);
    }

    /**
     * Customer-safe delivery lifecycle for an order.
     *
     * `events` are the delivery milestones, each carrying the timestamp the
     * owning service recorded and a sequence weight so milestones recorded in
     * the same second still read in lifecycle order. `supersedes` names the
     * order statuses the delivery lane already presents, so the mirrored order
     * history does not repeat them or appear before them.
     *
     * @return array{events: array<int, array<string, mixed>>, supersedes: array<int, string>}
     */
    private function deliveryLifecycle(Order $order): array
    {
        $jobs = ProductionJob::query()
            ->where('source_order_id', $order->id)
            ->where('fulfilment_method', ProductionJob::FULFILMENT_DELIVERY)
            ->with('assignmentEvents')
            ->get();

        $events = [];
        $supersedes = [];

        foreach ($jobs as $job) {
            $milestones = $this->deliveryMilestones($job);
            $events = array_merge($events, $milestones['events']);

            // The order mirrors "out for delivery" when the driver collects,
            // and "delivered" when the delivery completes. Those two order
            // statuses are only hidden when the delivery lane presents the
            // same fact from its own record.
            if (array_intersect($milestones['stages'], ['collected', 'started', 'delivered']) !== []) {
                $supersedes[] = Order::STATUS_OUT_FOR_DELIVERY;
            }
            if (in_array('delivered', $milestones['stages'], true)) {
                $supersedes[] = Order::STATUS_DELIVERED;
            }
        }

        return ['events' => $events, 'supersedes' => array_values(array_unique($supersedes))];
    }

    /**
     * Customer-safe milestones for one delivery, derived only from the
     * authoritative records the delivery services wrote.
     *
     * A milestone is returned only when its own event was recorded, and never
     * before the event it depends on: a delivery cannot have started before it
     * was collected, and cannot have completed before it started. No driver
     * identity, contact number, address or note is exposed.
     *
     * @return array{events: array<int, array<string, mixed>>, stages: array<int, string>}
     */
    private function deliveryMilestones(ProductionJob $job): array
    {
        $events = [];
        $stages = [];

        // Assignment history is append-only: an acceptance or arrival survives
        // a later reassignment even though the job columns are reset.
        $assignmentMilestones = [
            DeliveryAssignmentEvent::EVENT_ASSIGNED => ['Delivery assigned to a driver', 30, 'assigned'],
            DeliveryAssignmentEvent::EVENT_REASSIGNED => ['Delivery assigned to a driver', 31, 'assigned'],
            DeliveryAssignmentEvent::EVENT_CANCELLED => ['Delivery assignment updated', 32, 'cancelled'],
            DeliveryAssignmentEvent::EVENT_ACCEPTED => ['Driver accepted the delivery', 40, 'accepted'],
            DeliveryAssignmentEvent::EVENT_ARRIVED => ['Driver arrived for collection', 50, 'arrived'],
            DeliveryAssignmentEvent::EVENT_EXCEPTION => ['A delivery problem was reported', 85, 'exception'],
        ];

        foreach ($job->assignmentEvents as $event) {
            if (! isset($assignmentMilestones[$event->event])) {
                continue;
            }
            [$label, $rank, $stage] = $assignmentMilestones[$event->event];

            $events[] = $this->event('delivery-'.$event->id, $event->created_at, $label, $event->to_dispatch_status, $rank);
            $stages[] = $stage;
        }

        if ($job->collected_at) {
            $events[] = $this->event('delivery-collected-'.$job->id, $job->collected_at,
                'Collected from the restaurant', ProductionJob::DISPATCH_COLLECTED, 60);
            $stages[] = 'collected';
        }

        if ($job->dispatched_at && in_array('collected', $stages, true)) {
            $events[] = $this->event('delivery-started-'.$job->id, $job->dispatched_at,
                'On the way to you', ProductionJob::DISPATCH_IN_TRANSIT, 70);
            $stages[] = 'started';
        }

        if ($job->delivery_completed_at && in_array('started', $stages, true)) {
            $events[] = $this->event('delivery-completed-'.$job->id, $job->delivery_completed_at,
                'Delivered', ProductionJob::DISPATCH_DELIVERED, 80);
            $stages[] = 'delivered';
        }

        if ($job->delivery_failed_at) {
            $events[] = $this->event('delivery-failed-'.$job->id, $job->delivery_failed_at,
                'The delivery could not be completed', ProductionJob::DISPATCH_FAILED, 90);
            $stages[] = 'failed';
        }

        return ['events' => $events, 'stages' => $stages];
    }

    /** @return array{current_status: string, next_step: ?string, events: array<int, array<string, mixed>>} */
    public function catering(CateringRequest $catering): array
    {
        $catering->loadMissing('events');

        $events = [];
        foreach ($catering->events as $event) {
            if (in_array($event->action, ['internal_updated', 'claimed', 'customer_linked'], true)) {
                continue;
            }

            $label = self::CATERING_ACTION_LABELS[$event->action]
                ?? ($event->to_status ? $this->humanise($event->to_status) : $this->humanise($event->action));

            $events[] = $this->event(
                'catering-'.$event->id,
                $event->created_at,
                $label,
                $event->to_status ?? $event->action,
            );
        }

        if ($events === []) {
            $events[] = $this->event(
                'catering-submitted',
                $catering->submitted_at ?? $catering->created_at,
                'Request received',
                CateringRequest::STATUS_RECEIVED,
            );
        }

        return $this->result($events, $catering->status, self::CATERING_NEXT_STEPS[$catering->status] ?? null);
    }

    /** @return array{current_status: string, next_step: ?string, events: array<int, array<string, mixed>>} */
    public function reservation(Reservation $reservation): array
    {
        $reservation->loadMissing('events');

        $events = [];
        foreach ($reservation->events as $event) {
            $label = self::RESERVATION_EVENT_LABELS[$event->event_type]
                ?? ($event->to_status ? $this->humanise($event->to_status) : $this->humanise($event->event_type));

            $events[] = $this->event(
                'reservation-'.$event->id,
                $event->created_at,
                $label,
                $event->to_status ?? $event->event_type,
            );
        }

        if ($events === []) {
            $events[] = $this->event(
                'reservation-submitted',
                $reservation->submitted_at ?? $reservation->created_at,
                'Request received',
                Reservation::STATUS_PENDING,
            );
        }

        return $this->result($events, $reservation->status, self::RESERVATION_NEXT_STEPS[$reservation->status] ?? null);
    }

    /** @return array{current_status: string, next_step: ?string, events: array<int, array<string, mixed>>} */
    public function document(CommercialDocument $document): array
    {
        $document->loadMissing('histories');

        $events = [];
        foreach ($document->histories as $history) {
            $events[] = $this->event(
                'document-'.$history->id,
                $history->created_at,
                $this->humanise($history->action),
                $history->to_status,
            );
        }

        if ($events === [] && $document->issued_at) {
            $events[] = $this->event('document-issued', $document->issued_at, 'Issued', CommercialDocument::STATUS_ISSUED);
        }

        return $this->result($events, $document->status, null);
    }

    /** @return array{current_status: string, next_step: ?string, events: array<int, array<string, mixed>>} */
    public function corporate(CorporateMealOrder $order): array
    {
        $order->loadMissing('events');

        $events = [];
        foreach ($order->events as $event) {
            if ($event->action === 'internal_updated') {
                continue;
            }
            $events[] = $this->event(
                'corporate-'.$event->id,
                $event->created_at,
                $this->humanise($event->action),
                $event->to_status ?? $event->action,
            );
        }

        return $this->result($events, $order->status, null);
    }

    /** @return array{current_status: string, next_step: ?string, events: array<int, array<string, mixed>>} */
    public function school(SchoolMealOrder $order): array
    {
        $order->loadMissing('events');

        $events = [];
        foreach ($order->events as $event) {
            if ($event->action === 'internal_updated') {
                continue;
            }
            $events[] = $this->event(
                'school-'.$event->id,
                $event->created_at,
                $this->humanise($event->action),
                $event->to_status ?? $event->action,
            );
        }

        return $this->result($events, $order->status, null);
    }

    public function orderLabel(string $status, ?string $orderType = null): string
    {
        if ($status === Order::STATUS_READY) {
            return match ($orderType) {
                Order::TYPE_DELIVERY => 'Ready for dispatch',
                Order::TYPE_PICKUP => 'Ready for collection',
                default => 'Ready to serve',
            };
        }

        return self::ORDER_LABELS[$status] ?? $this->humanise($status);
    }

    /**
     * @param  array<int, array<string, mixed>>  $events
     * @return array{current_status: string, next_step: ?string, events: array<int, array<string, mixed>>}
     */
    private function result(array $events, string $currentStatus, ?string $nextStep): array
    {
        // Chronological, with a lifecycle sequence as the tie-break: milestones
        // recorded in the same second keep the order the business process
        // requires instead of falling back to insertion order.
        $events = collect($events)
            ->filter(fn (array $event) => $event['at'] !== null)
            ->sort(fn (array $left, array $right) => [
                Carbon::parse($left['at'])->getTimestamp(),
                $left['_rank'] ?? 0,
            ] <=> [
                Carbon::parse($right['at'])->getTimestamp(),
                $right['_rank'] ?? 0,
            ])
            ->values()
            ->map(function (array $event): array {
                unset($event['_rank']);

                return $event;
            })
            ->all();

        return [
            'current_status' => $currentStatus,
            'next_step' => $nextStep,
            'events' => $events,
        ];
    }

    /** @return array<string, mixed> */
    private function event(
        string $key,
        Carbon|DateTimeInterface|string|null $at,
        string $label,
        ?string $status = null,
        int $rank = 0,
    ): array {
        return [
            'key' => $key,
            'at' => $at instanceof DateTimeInterface
                ? Carbon::instance($at)->toIso8601String()
                : ($at ? Carbon::parse($at)->toIso8601String() : null),
            'label' => $label,
            'status' => $status,
            // Internal ordering weight, removed before the timeline is returned.
            '_rank' => $rank,
        ];
    }

    private function humanise(string $value): string
    {
        return ucfirst(trim(str_replace(['_', '-', '.'], ' ', $value)));
    }
}
