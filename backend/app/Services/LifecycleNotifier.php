<?php

namespace App\Services;

use App\Models\CateringRequest;
use App\Models\CommercialDocument;
use App\Models\CorporateMealOrder;
use App\Models\CustomerNotification;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\ProductionJob;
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

    /**
     * Kitchen stages the order status does not already express. The mirrored
     * statuses (preparing, ready, completed) are notified through the order
     * itself, so a customer never receives two messages for one milestone.
     */
    public const PRODUCTION_NOTIFIABLE = [
        ProductionJob::STATUS_QUEUED,
        ProductionJob::STATUS_ACCEPTED,
        ProductionJob::STATUS_PREPARATION_COMPLETED,
        ProductionJob::STATUS_QUALITY_CHECK,
        ProductionJob::STATUS_READY_FOR_PACKAGING,
        ProductionJob::STATUS_PACKAGED,
    ];

    public const PRODUCTION_LABELS = [
        ProductionJob::STATUS_QUEUED => 'Your order has joined our kitchen queue',
        ProductionJob::STATUS_ACCEPTED => 'Our kitchen has accepted your order',
        ProductionJob::STATUS_PREPARATION_COMPLETED => 'Preparation is complete',
        ProductionJob::STATUS_QUALITY_CHECK => 'Your order is going through our quality check',
        ProductionJob::STATUS_READY_FOR_PACKAGING => 'Your order is ready for packaging',
        ProductionJob::STATUS_PACKAGED => 'Your order is packed',
    ];

    /** Public catering tracking route carried by guest e-mails. */
    public const CATERING_TRACKING_PATH = '/track-catering-enquiry';

    public function __construct(private readonly NotificationService $notifications) {}

    /**
     * The public tracking path for a guest enquiry. The reference and the
     * contact phone number are the two secrets the tracking page validates
     * against, so both travel as encoded query parameters.
     */
    public static function cateringTrackingPath(CateringRequest $catering): string
    {
        return self::CATERING_TRACKING_PATH.'?'.http_build_query([
            'reference' => (string) $catering->reference,
            'phone' => (string) $catering->contact_phone,
        ], '', '&', PHP_QUERY_RFC3986);
    }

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
            // A guest has no account to sign in to, so the public tracking page
            // receives both the enquiry reference and the contact number the
            // enquiry was submitted with. The backend re-validates the pair.
            'action_path' => $isCustomer
                ? '/account/catering/'.urlencode((string) $catering->reference)
                : self::cateringTrackingPath($catering),
            'customer_id' => $catering->customer_id,
            'email' => $catering->contact_email,
            'phone' => $catering->contact_phone,
            'dedupe_key' => 'catering.'.$catering->id.'.'.$action.'.'.($eventId ?? $to ?? 'none'),
            ...($action === 'submitted' ? ['staff' => [
                'permission' => 'catering.requests.view',
                'event' => 'catering.submitted',
                'title' => 'New catering request — '.$catering->reference,
                'action_path' => '/admin/catering?request='.$catering->id,
                'label' => 'View Catering Request',
            ]] : []),
        ]);
    }

    /**
     * The reservation notifier has already sent the e-mail for this event, so
     * only the in-app record and (where configured) SMS are produced here.
     */
    public function reservationEvent(Reservation $reservation, string $event, ?string $detail = null, bool $notifyStaff = false): void
    {
        $label = TrackingTimeline::RESERVATION_EVENT_LABELS[$event]
            ?? ucfirst(str_replace('_', ' ', $event));

        // Every newly created reservation is inbound work for the reservations
        // desk, including a table or seating-area booking that is confirmed
        // immediately because its category needs no approval. Staff actions on
        // an existing booking are not echoed back to staff.
        $staffNotification = ($event === 'submitted' || $notifyStaff) ? ['staff' => [
            'permission' => 'reservations.view',
            'event' => 'reservation.submitted',
            'title' => 'New reservation — '.$reservation->reference,
            'action_path' => '/admin/reservations?reservation='.$reservation->id,
            'label' => 'View Reservation',
        ]] : [];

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
            ...$staffNotification,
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
            'staff' => [
                'permission' => 'commercial_documents.view',
                'event' => 'document.issued',
                'title' => $label.' '.$document->document_number.' sent to '
                    .($document->customer?->name ?? 'the customer'),
                'action_path' => '/admin/commercial-documents?document='.$document->id,
                'label' => $document->document_type === CommercialDocument::TYPE_INVOICE ? 'View Invoice' : 'View Quotation',
            ],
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
            ...($action === 'submitted' ? ['staff' => [
                'permission' => 'corporate_orders.view',
                'event' => 'corporate.submitted',
                'title' => 'New corporate meal order — '.$order->reference,
                'action_path' => '/admin/corporate-orders?order='.$order->id,
                'label' => 'View Corporate Meal',
            ]] : []),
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

    /**
     * A payment, reservation deposit or deposit top-up has been received.
     * Called only for a transaction that has already been marked succeeded.
     *
     * @param  bool  $heldForRefund  the order was already cancelled, so the money
     *                               is held on the receipt instead of applied
     */
    public function paymentReceived(PaymentTransaction $transaction, bool $heldForRefund = false): void
    {
        if ($transaction->status !== 'succeeded') {
            return;
        }

        // Re-read the linked records: a broadcast event may already have loaded a
        // partial relation (id, number, type, status) onto this instance.
        $order = $transaction->order()->first();
        $reservation = $transaction->reservation()->first();
        $isDeposit = $order === null && $reservation === null;

        $reference = $order?->order_number
            ?? $reservation?->reference
            ?? $transaction->transaction_reference;

        $amount = $transaction->currency.' '.number_format((float) $transaction->amount, 2);

        $this->notifications->dispatch([
            'category' => CustomerNotification::CATEGORY_PAYMENT,
            'event' => 'payment.received',
            'title' => $isDeposit ? 'Deposit received' : 'Payment received — '.$reference,
            'body' => match (true) {
                $isDeposit => 'We have received '.$amount.' towards your deposit balance.',
                $heldForRefund => 'We have received '.$amount.' for '.$reference.'. That order is cancelled, so the payment was not applied and our team will contact you about returning it.',
                default => 'We have received '.$amount.' for '.$reference.'.',
            },
            'subject' => $order ?? $reservation ?? $transaction,
            'reference' => $reference,
            'action_path' => match (true) {
                $isDeposit => '/account/deposits',
                $reservation !== null => '/reservations/'.urlencode((string) $reference),
                default => '/track-order?order_number='.urlencode((string) $reference),
            },
            'customer_id' => $transaction->customer_id ?? $order?->customer_id ?? $reservation?->customer_id,
            'email' => $order?->customer_email ?? $reservation?->contact_email,
            'phone' => $order?->customer_phone ?? $reservation?->contact_phone,
            'dedupe_key' => 'payment.'.$transaction->id.'.received',
            // A held payment gets its own review notice below instead.
            'staff' => $heldForRefund ? null : [
                'permission' => 'financials.view',
                'event' => 'payment.received',
                'title' => ($isDeposit ? 'Deposit received — ' : 'Payment received — ').$reference,
                'action_path' => '/admin/financials?payment='.$transaction->id,
                'label' => 'View Receipt',
            ],
        ]);
    }

    /**
     * Staff-only notice that a charge arrived after its order was cancelled.
     * The money stays on the receipt: refund or credit it, never apply it.
     */
    public function paymentHeldForRefund(PaymentTransaction $transaction): void
    {
        $order = $transaction->order()->first();
        if ($order === null) {
            return;
        }

        $amount = $transaction->currency.' '.number_format((float) $transaction->amount, 2);

        $this->notifications->dispatch([
            'category' => CustomerNotification::CATEGORY_PAYMENT,
            'event' => 'payment.held_for_refund',
            'title' => 'Payment to review — '.$order->order_number,
            'body' => $amount.' was received for '.$order->order_number.', which is cancelled. It was not applied to the order, so refund or credit it through the existing workflow.',
            'subject' => $order,
            'reference' => $order->order_number,
            'dedupe_key' => 'payment.'.$transaction->id.'.held',
            'staff' => [
                'permission' => 'financials.view',
                'event' => 'payment.held_for_refund',
                'title' => 'Payment to review — '.$order->order_number,
                'action_path' => '/admin/financials?payment='.$transaction->id,
                'label' => 'View Receipt',
            ],
        ]);
    }

    /**
     * A kitchen stage the customer can see. Only the stages the order status
     * does not mirror are described here (see PRODUCTION_NOTIFIABLE).
     */
    public function productionStageChanged(ProductionJob $job): void
    {
        if (! in_array($job->status, self::PRODUCTION_NOTIFIABLE, true)) {
            return;
        }

        $order = $job->source_type === ProductionJob::SOURCE_ORDER ? $job->sourceOrder : null;

        $this->notifications->dispatch([
            'category' => CustomerNotification::CATEGORY_PRODUCTION,
            'event' => 'production.'.$job->status,
            'title' => self::PRODUCTION_LABELS[$job->status].' — '.$job->reference,
            'body' => 'Reference: '.$job->reference.'.',
            'subject' => $job,
            'reference' => $job->reference,
            'action_path' => $order?->order_number
                ? '/track-order?order_number='.urlencode((string) $order->order_number)
                : null,
            'customer_id' => $order?->customer_id,
            'email' => $order?->customer_email,
            'phone' => $order?->customer_phone,
            'organisation_id' => $job->organisation_id,
            'notify_organisation' => $order === null && $job->organisation_id !== null,
            'dedupe_key' => 'production.'.$job->id.'.'.$job->status,
        ]);
    }
}
