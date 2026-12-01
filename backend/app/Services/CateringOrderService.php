<?php

namespace App\Services;

use App\Models\CateringOrderDetail;
use App\Models\CateringRequest;
use App\Models\CommercialDocument;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\User;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Phase 12 — catering order confirmation.
 *
 * A request becomes a confirmed production order only when the quotation is
 * accepted, the invoice is issued and the required confirmation payment has
 * been settled by verified allocations. The order itself is an ordinary
 * `orders` row; catering-only stages live in `catering_order_details`.
 */
class CateringOrderService
{
    public function __construct(
        private readonly PaymentAllocationService $allocations,
        private readonly CateringRequestService $requests,
        private readonly AuditService $audit,
    ) {}

    /**
     * Derived confirmation readiness. Paid state always comes from verified
     * payment allocations and applied credit, never from a browser redirect or
     * a quotation value.
     *
     * @return array<string, mixed>
     */
    public function readiness(CateringRequest $catering): array
    {
        $catering->loadMissing(['quotation', 'invoice.paymentSchedules']);
        $quotation = $catering->quotation;
        $invoice = $catering->invoice;

        $reasons = [];
        if (! $quotation || $quotation->status !== CommercialDocument::STATUS_ACCEPTED) {
            $reasons[] = 'The quotation has not been approved by the customer.';
        }
        if (! $invoice || $invoice->status !== CommercialDocument::STATUS_ISSUED) {
            $reasons[] = 'The invoice has not been issued.';
        }

        $totalMinor = $invoice ? PaymentAllocationService::toMinorUnits((string) $invoice->total) : 0;
        $outstandingMinor = $invoice ? max(0, $this->allocations->invoiceOutstandingMinor($invoice)) : 0;
        $settledMinor = max(0, $totalMinor - $outstandingMinor);
        $requiredMinor = $this->requiredConfirmationMinor($invoice, $totalMinor);

        if ($invoice && $settledMinor < $requiredMinor) {
            $reasons[] = 'The required confirmation payment has not been received and verified.';
        }
        if ($catering->order_id !== null) {
            $reasons[] = 'This request has already been confirmed as an order.';
        }

        return [
            'currency' => $invoice->currency ?? 'GHS',
            'invoice_total' => PaymentAllocationService::formatMinorUnits($totalMinor),
            'required_amount' => PaymentAllocationService::formatMinorUnits($requiredMinor),
            'settled_amount' => PaymentAllocationService::formatMinorUnits($settledMinor),
            'outstanding_balance' => PaymentAllocationService::formatMinorUnits($outstandingMinor),
            'quotation_status' => $quotation?->status,
            'invoice_status' => $invoice?->status,
            'ready' => $reasons === [],
            'reasons' => $reasons,
        ];
    }

    /** The first scheduled deposit (or milestone) is the confirmation payment. */
    private function requiredConfirmationMinor(?CommercialDocument $invoice, int $totalMinor): int
    {
        if (! $invoice || $totalMinor <= 0) {
            return max(0, $totalMinor);
        }
        $schedules = $invoice->paymentSchedules;
        if ($schedules->isEmpty()) {
            return $totalMinor;
        }
        $deposit = $schedules->firstWhere('kind', 'deposit');

        return PaymentAllocationService::toMinorUnits((string) ($deposit ?? $schedules->first())->amount);
    }

    public function confirm(User $actor, CateringRequest $catering, Request $request): Order
    {
        return DB::transaction(function () use ($actor, $catering, $request): Order {
            /** @var CateringRequest $locked */
            $locked = CateringRequest::query()->lockForUpdate()->findOrFail($catering->id);
            if ($locked->status !== CateringRequest::STATUS_AWAITING_PAYMENT) {
                throw new DomainException('Only a request awaiting payment can be confirmed.');
            }
            if ($locked->order_id !== null) {
                throw new DomainException('This request has already been confirmed as an order.');
            }

            $readiness = $this->readiness($locked);
            if (! $readiness['ready']) {
                throw new DomainException(implode(' ', $readiness['reasons']));
            }

            $invoice = $locked->invoice()->with('lines')->firstOrFail();
            $total = (string) $invoice->total;
            $fullySettled = PaymentAllocationService::toMinorUnits($readiness['outstanding_balance']) === 0;
            $isDelivery = $locked->fulfilment_method === CateringRequest::FULFILMENT_DELIVERY;

            $order = Order::create([
                'order_number' => OrderService::generateOrderNumber(),
                'customer_id' => $locked->customer_id,
                'organisation_id' => $locked->organisation_id,
                'commercial_document_id' => $invoice->id,
                'catering_request_id' => $locked->id,
                'order_type' => $isDelivery ? Order::TYPE_DELIVERY : Order::TYPE_PICKUP,
                'delivery_zone_id' => $isDelivery ? $locked->delivery_zone_id : null,
                'customer_name' => $locked->contact_name,
                'customer_phone' => $locked->contact_phone,
                'customer_email' => $locked->contact_email,
                'delivery_address' => $isDelivery ? trim($locked->venue_name.' — '.$locked->venue_address, ' —') : null,
                'customer_notes' => $locked->special_instructions,
                'status' => Order::STATUS_CONFIRMED,
                'subtotal' => $total,
                'delivery_fee' => '0.00',
                'total' => $total,
                'grand_total' => $total,
                'payment_method' => Order::PAYMENT_METHOD_CASH,
                'payment_status' => $fullySettled ? Order::PAYMENT_STATUS_PAID : Order::PAYMENT_STATUS_PENDING,
                'waiter_id' => $locked->assigned_staff_id,
            ]);

            foreach ($invoice->lines as $line) {
                OrderItem::create([
                    'order_id' => $order->id,
                    'menu_item_id' => $line->menu_item_id,
                    'item_name' => $line->description,
                    'unit_price' => $line->unit_price,
                    'quantity' => max(1, (int) round((float) $line->quantity)),
                    'special_instructions' => $line->detail,
                    'line_total' => $line->line_total,
                ]);
            }

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'previous_status' => null,
                'new_status' => Order::STATUS_CONFIRMED,
                'changed_by' => $actor->id,
                'note' => 'Catering order confirmed from approved quotation '.$locked->quotation?->document_number,
            ]);

            CateringOrderDetail::create([
                'catering_request_id' => $locked->id,
                'order_id' => $order->id,
                'stage' => CateringOrderDetail::STAGE_PLANNING,
                'assigned_staff_id' => $locked->assigned_staff_id,
            ]);

            $old = $locked->status;
            $locked->forceFill([
                'status' => CateringRequest::STATUS_CONFIRMED,
                'confirmed_at' => now(),
                'order_id' => $order->id,
            ])->save();

            $this->requests->recordEvent($locked, 'staff', $actor, 'order_confirmed', $old, $locked->status, $request, [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'invoice_id' => $invoice->id,
                'settled_amount' => $readiness['settled_amount'],
                'required_amount' => $readiness['required_amount'],
            ]);
            $this->audit->log($actor, 'catering.order.confirmed', 'Confirmed catering request into a production order', $locked, ['status' => $old], ['status' => $locked->status, 'order_id' => $order->id], $request);

            return $order->fresh(['items', 'statusHistories']);
        });
    }
}
