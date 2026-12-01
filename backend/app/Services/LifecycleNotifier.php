<?php

namespace App\Services;

use App\Models\CateringRequest;
use App\Models\CommercialDocument;
use App\Models\CorporateMealOrder;
use App\Models\CustomerNotification;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\SchoolMealOrder;

/**
 * Phase 18 — maps authoritative lifecycle changes to customer-facing
 * notifications.
 *
 * Every method is called *after* the owning service has already committed the
 * business change. Nothing here decides whether an order is confirmed, a
 * quotation issued or a payment received: it only describes the change that
 * happened, to the people entitled to see it. Delivery problems never propagate
 * back into the business transaction.
 */
class LifecycleNotifier
{
    public const ORDER_NOTIFIABLE = [
        Order::STATUS_CONFIRMED,
        Order::STATUS_PREPARING,
        Order::STATUS_READY,
        Order::STATUS_OUT_FOR_DELIVERY,
        Order::STATUS_DELIVERED,
        Order::STATUS_COMPLETED,
        Order::STATUS_CANCELLED,
    ];

    public const CATERING_NOTIFIABLE = [
        'submitted', 'review', 'clarify', 'start_quotation', 'quotation_prepared', 'quotation_issued',
        'quotation_revised', 'quotation_approved', 'quotation_declined', 'invoice_issued', 'order_confirmed',
        'cancelled', 'decline',
    ];

    public const CORPORATE_NOTIFIABLE = [
        'submitted', 'auto_approved', 'approved', 'rejected', 'cancelled', 'quotation_issued', 'invoice_issued',
        'order_created',
    ];

    public function __construct(private readonly NotificationService $notifications) {}

    public function orderStatusChanged(Order $order, string $previous): void
    {
        if ($order->status === $previous || ! in_array($order->status, self::ORDER_NOTIFIABLE, true)) {
            return;
        }

        $label = TrackingTimeline::ORDER_LABELS[$order->status] ?? ucfirst($order->status);

        $this->notifications->dispatch([
            'category' => CustomerNotification::CATEGORY_ORDER,
            'event' => 'order.'.$order->status,
            'title' => $label.' — '.$order->order_number,
            'body' => TrackingTimeline::ORDER_NEXT_STEPS[$order->status] ?? null,
            'subject' => $order,
            'reference' => $order->order_number,
            'action_path' => '/track-order?order_number='.urlencode((string) $order->order_number),
            'customer_id' => $order->customer_id,
            'email' => $order->customer_email,
            'phone' => $order->customer_phone,
            'dedupe_key' => 'order.'.$order->id.'.'.$order->status,
        ]);
    }

    public function cateringEvent(CateringRequest $catering, string $action, ?string $from, ?string $to, ?int $eventId = null): void
    {
        if (! in_array($action, self::CATERING_NOTIFIABLE, true)) {
            return;
        }

        $label = TrackingTimeline::CATERING_ACTION_LABELS[$action]
            ?? ($to ? ucfirst(str_replace('_', ' ', $to)) : ucfirst(str_replace('_', ' ', $action)));

        $isCustomer = $catering->customer_id !== null;

        $this->notifications->dispatch([
            'category' => CustomerNotification::CATEGORY_CATERING,
            'event' => 'catering.'.$action,
            'title' => $label.' — '.$catering->reference,
            'body' => $to ? (TrackingTimeline::CATERING_NEXT_STEPS[$to] ?? null) : null,
            'subject' => $catering,
            'reference' => $catering->reference,
            'action_path' => $isCustomer
                ? '/account/catering/'.urlencode((string) $catering->reference)
                : '/catering/track?reference='.urlencode((string) $catering->reference),
            'customer_id' => $catering->customer_id,
            'email' => $catering->contact_email,
            'phone' => $catering->contact_phone,
            'dedupe_key' => 'catering.'.$catering->id.'.'.$action.'.'.($eventId ?? $to ?? 'none'),
        ]);
    }

    /**
     * The reservation notifier has already sent the e-mail for this event, so
     * only the in-app record and (where configured) SMS are produced here.
     */
    public function reservationEvent(Reservation $reservation, string $event, ?string $detail = null): void
    {
        $label = TrackingTimeline::RESERVATION_EVENT_LABELS[$event]
            ?? ucfirst(str_replace('_', ' ', $event));

        $this->notifications->dispatch([
            'category' => CustomerNotification::CATEGORY_RESERVATION,
            'event' => 'reservation.'.$event,
            'title' => $label.' — '.$reservation->reference,
            'body' => $detail,
            'subject' => $reservation,
            'reference' => $reservation->reference,
            'action_path' => '/reservations/'.urlencode((string) $reservation->reference),
            'customer_id' => $reservation->customer_id,
            'email' => $reservation->contact_email,
            'phone' => $reservation->contact_phone,
            'deliver_email' => false,
            'dedupe_key' => 'reservation.'.$reservation->id.'.'.$event.'.'.substr(sha1((string) $detail), 0, 8),
        ]);
    }

    public function documentIssued(CommercialDocument $document): void
    {
        $label = $document->document_type === CommercialDocument::TYPE_INVOICE ? 'Invoice' : 'Quotation';

        $this->notifications->dispatch([
            'category' => CustomerNotification::CATEGORY_DOCUMENT,
            'event' => 'document.issued',
            'title' => $label.' '.$document->document_number.' issued',
            'body' => trim(($document->currency ?: 'GHS').' '.$document->total.' — view, print and respond from your account.'),
            'subject' => $document,
            'reference' => $document->document_number,
            'action_path' => '/account/documents/'.$document->document_type.'/'.$document->id,
            'customer_id' => $document->customer_id,
            'organisation_id' => $document->organisation_id,
            'notify_organisation' => $document->customer_id === null && $document->organisation_id !== null,
            // CommercialDocumentNotifier delivers the e-mail itself.
            'deliver_email' => false,
            'dedupe_key' => 'document.'.$document->id.'.issued',
        ]);
    }

    public function corporateEvent(CorporateMealOrder $order, string $action, ?string $to, ?int $eventId = null): void
    {
        if (! in_array($action, self::CORPORATE_NOTIFIABLE, true)) {
            return;
        }

        $label = ucfirst(str_replace('_', ' ', $action));

        $this->notifications->dispatch([
            'category' => CustomerNotification::CATEGORY_CORPORATE,
            'event' => 'corporate.'.$action,
            'title' => $label.' — '.$order->reference,
            'body' => $to ? 'Current status: '.str_replace('_', ' ', $to).'.' : null,
            'subject' => $order,
            'reference' => $order->reference,
            'action_path' => '/account/corporate/'.$order->organisation_id.'/orders/'.urlencode((string) $order->reference),
            'organisation_id' => $order->organisation_id,
            'notify_organisation' => true,
            'dedupe_key' => 'corporate.'.$order->id.'.'.$action.'.'.($eventId ?? $to ?? 'none'),
        ]);
    }

    public function schoolEvent(SchoolMealOrder $order, string $action, ?string $to, ?int $eventId = null): void
    {
        if (! in_array($action, self::CORPORATE_NOTIFIABLE, true)
            && ! str_starts_with($action, 'occurrence_')
            && $action !== 'quotation_revised') {
            return;
        }

        $label = ucfirst(str_replace('_', ' ', $action));

        $this->notifications->dispatch([
            'category' => CustomerNotification::CATEGORY_SCHOOL,
            'event' => 'school.'.$action,
            'title' => $label.' — '.$order->reference,
            'body' => $to ? 'Current status: '.str_replace('_', ' ', $to).'.' : null,
            'subject' => $order,
            'reference' => $order->reference,
            'action_path' => '/account/schools/'.$order->organisation_id.'/orders/'.urlencode((string) $order->reference),
            'organisation_id' => $order->organisation_id,
            'notify_organisation' => true,
            'dedupe_key' => 'school.'.$order->id.'.'.$action.'.'.($eventId ?? $to ?? 'none'),
        ]);
    }
}
