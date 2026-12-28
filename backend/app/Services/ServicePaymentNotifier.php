<?php

namespace App\Services;

use App\Models\CateringRequest;
use App\Models\CommercialDocument;
use App\Models\CorporateMealOrder;
use App\Models\PaymentTransaction;
use App\Models\Reservation;
use App\Models\SchoolMealOrder;
use App\Models\StaffNotification;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tells staff about a verified payment on a reservation, venue booking or
 * kitchen bulk order.
 *
 * Called only by the services that record a provider-verified or
 * staff-confirmed receipt, never from a browser redirect. Every amount is read
 * back from the ledger after the payment committed, and one receipt produces
 * at most one notification per staff member.
 */
class ServicePaymentNotifier
{
    public function __construct(
        private readonly StaffNotificationService $notifications,
        private readonly PaymentAllocationService $allocations,
    ) {}

    /**
     * Announce after the current transaction commits. Returns false when the
     * payment belongs to none of these services, so the caller can announce it
     * its own way.
     */
    public function received(PaymentTransaction $payment): bool
    {
        $invoice = $payment->commercial_document_id ? CommercialDocument::query()->find($payment->commercial_document_id) : null;
        $record = $this->record($payment, $invoice);
        if ($record === null) {
            return false;
        }

        DB::afterCommit(function () use ($payment, $record): void {
            try {
                $this->send($payment->fresh(), $record->fresh());
            } catch (Throwable $exception) {
                // A notification problem must never undo a recorded payment.
                report($exception);
            }
        });

        return true;
    }

    private function record(PaymentTransaction $payment, ?CommercialDocument $invoice): Reservation|CateringRequest|CorporateMealOrder|SchoolMealOrder|null
    {
        $reservationId = $payment->reservation_id ?? $invoice?->reservation_id;
        if ($reservationId) {
            return Reservation::query()->find($reservationId);
        }
        if ($invoice === null) {
            return null;
        }

        return CateringRequest::query()->where('invoice_id', $invoice->id)->first()
            ?? CorporateMealOrder::query()->where('invoice_id', $invoice->id)->first()
            ?? SchoolMealOrder::query()->where('invoice_id', $invoice->id)->first();
    }

    private function send(PaymentTransaction $payment, Reservation|CateringRequest|CorporateMealOrder|SchoolMealOrder $record): void
    {
        [$source, $category, $type, $path, $label] = $this->describe($record);
        $record->loadMissing(['customer', 'organisation', ...($record instanceof Reservation ? [] : ['invoice'])]);
        $invoice = $record instanceof Reservation
            ? app(ReservationInvoiceService::class)->issuedInvoice($record)
            : $record->invoice;

        if ($invoice) {
            $balance = $this->allocations->balance($invoice);
            $total = PaymentAllocationService::toMinorUnits($balance['invoice_total']);
            $paid = PaymentAllocationService::toMinorUnits($balance['settled_amount']);
            $deposit = PaymentAllocationService::toMinorUnits((string) ($invoice->minimum_payment_amount ?? '0'));
        } else {
            $total = PaymentAllocationService::toMinorUnits((string) $record->price_total);
            $paid = PaymentAllocationService::toMinorUnits((string) $record->amount_paid);
            $deposit = PaymentAllocationService::toMinorUnits((string) $record->deposit_required);
        }

        $received = PaymentAllocationService::toMinorUnits((string) $payment->amount);
        $closed = $record instanceof Reservation && ! $record->acceptsPayment();
        $applied = $payment->commercial_document_id || $closed ? $this->allocations->paymentAllocatedMinorForPayment($payment->id) : $received;
        $completed = $record->status === 'completed';
        $financials = ServiceFinancials::block((string) $payment->currency, $total, $paid, $deposit, $completed);
        $surplus = $received - $applied;
        $money = fn (int $minor): string => $payment->currency.' '.number_format($minor / 100, 2);

        $customer = $record->customer ?? $record->submitter ?? $payment->customer;
        $name = $record->organisation?->name ?? $customer?->name ?? $record->contact_name;
        $body = $money($received).' received from '.$name.'. '
            .($financials['status'] === ServiceFinancials::FULLY_PAID
                ? 'Paid in full.'
                : 'Paid to date '.$money($paid).' of '.$money($total).'; '.$money(max(0, $total - $paid)).' outstanding.')
            .($surplus > 0 ? ' '.$money($surplus).' could not be applied and needs review for refund or credit.' : '');

        $message = [
            'category' => $category,
            'event' => 'service_payment.'.$financials['status'],
            'title' => ($closed ? 'Payment to review' : $financials['status_label']).' — '.$type.' '.$record->reference,
            'body' => $body,
            'subject' => $record,
            'reference' => $record->reference,
            'customer_id' => $customer?->id,
            'dedupe_key' => 'service-payment:'.$payment->id,
            'details' => [
                'source' => $source,
                'service_type' => $type,
                'service_reference' => $record->reference,
                'service_status' => $record->status,
                'customer_name' => $name,
                'customer_reference' => $customer ? app(CustomerManagementService::class)->reference($customer) : null,
                'payment_reference' => $payment->transaction_reference,
                'invoice_reference' => $invoice?->document_number,
                'invoice_id' => $invoice?->id,
                'payment_method' => $payment->payment_method === 'gateway' ? ucfirst((string) $payment->provider) : ucfirst((string) $payment->payment_method),
                'paid_at' => ($payment->received_at ?? $payment->verified_at)?->toIso8601String(),
                'currency' => $payment->currency,
                'amount' => PaymentAllocationService::formatMinorUnits($received),
                'previously_paid' => PaymentAllocationService::formatMinorUnits(max(0, $paid - $applied)),
                'total' => $financials['total'],
                'paid' => $financials['paid'],
                'outstanding' => $financials['outstanding'],
                'unapplied' => PaymentAllocationService::formatMinorUnits(max(0, $surplus)),
                'financial_status' => $financials['status'],
                'financial_status_label' => $financials['status_label'],
            ],
        ];

        // Staff who work on the record and may see its money open the record.
        $this->notifications->dispatch($message + [
            'permission' => [ServiceAccess::VIEW[$source], ServiceAccess::MONEY[$source]],
            'action_path' => $path,
            'action_label' => $label,
        ]);
        // Finance staff without access to that module open the invoice instead.
        // The shared dedupe key keeps anyone in both groups to one notification.
        $this->notifications->dispatch($message + [
            'permission' => 'financials.view',
            'action_path' => $invoice ? '/admin/commercial-documents?document='.$invoice->id : '/admin/financials?payment='.$payment->id,
            'action_label' => $invoice ? 'View Invoice' : 'View Receipt',
        ]);
    }

    /** @return array{0: string, 1: string, 2: string, 3: string, 4: string} */
    private function describe(Reservation|CateringRequest|CorporateMealOrder|SchoolMealOrder $record): array
    {
        return match (true) {
            $record instanceof Reservation => [
                'reservation', StaffNotification::CATEGORY_PAYMENT,
                $record->resource_mode === Reservation::MODE_VENUE ? 'Venue booking' : 'Reservation',
                '/admin/reservations?reservation='.$record->id, 'View Reservation',
            ],
            $record instanceof CateringRequest => [
                'catering', StaffNotification::CATEGORY_PAYMENT,
                $record->request_type === CateringRequest::TYPE_EVENT ? 'Event catering' : 'Kitchen bulk order',
                '/admin/catering?request='.$record->id, 'View Order',
            ],
            $record instanceof CorporateMealOrder => [
                'corporate', StaffNotification::CATEGORY_PAYMENT, 'Corporate meal order',
                '/admin/corporate-orders?order='.$record->id, 'View Order',
            ],
            default => [
                'school', StaffNotification::CATEGORY_PAYMENT, 'School meal order',
                '/admin/school-orders?order='.$record->id, 'View Order',
            ],
        };
    }
}
