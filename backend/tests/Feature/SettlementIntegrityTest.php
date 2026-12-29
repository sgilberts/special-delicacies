<?php

namespace Tests\Feature;

use App\Events\FinancialPaymentUpdated;
use App\Models\CateringRequest;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\Order;
use App\Models\PaymentAllocation;
use App\Models\PaymentAllocationReversal;
use App\Models\PaymentTransaction;
use App\Models\RefundRequest;
use App\Models\Reservation;
use App\Models\ReservationStatusEvent;
use App\Models\StaffNotification;
use App\Models\User;
use App\Services\CateringRequestService;
use App\Services\CustomerCreditService;
use App\Services\CustomerInvoicePaymentService;
use App\Services\OrderService;
use App\Services\PaymentAllocationService;
use App\Services\RefundService;
use App\Services\ReservationInvoiceService;
use App\Services\ReservationPaymentService;
use App\Services\ReservationService;
use DomainException;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\CreatesCateringFixtures;
use Tests\Feature\Concerns\CreatesPaymentFixtures;
use Tests\TestCase;

/**
 * What may settle an invoice: never money for a service that was called off,
 * and never money that has been, or is being, returned to the customer.
 */
class SettlementIntegrityTest extends TestCase
{
    use CreatesCateringFixtures;
    use CreatesPaymentFixtures;
    use RefreshDatabase;

    private Customer $customer;

    private User $staff;

    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = $this->cateringCustomer('0205000901', ['name' => 'Efua Owusu']);
        $this->staff = $this->staffWith(['reservations.view', 'reservations.financials.view', 'catering.requests.manage', 'catering.requests.view', 'commercial_documents.view']);
        $this->approver = User::factory()->create(['is_active' => true]);
        $this->paystackGateway();
        Http::fake(['*' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.example/pay']])]);
    }

    // ---- Cancelled services ---------------------------------------------------

    public function test_a_reservation_cancelled_before_checkout_refuses_every_way_to_pay(): void
    {
        $reservation = $this->reservationOf($this->customer);
        $invoice = $this->issuedInvoiceFor($this->customer, '1000.00', $reservation);
        $receipt = $this->looseReceipt($this->customer, '1000.00');
        $this->cancel($reservation);

        Sanctum::actingAs($this->customer);
        $this->postJson('/api/v1/customer/reservations/'.$reservation->reference.'/invoice/payment')->assertConflict();

        $this->assertRefused(fn () => app(PaymentAllocationService::class)->allocate($receipt->id, [['commercial_document_id' => $invoice->id, 'amount' => '1000.00']], 'staff-alloc-1', $this->staff));
        $this->assertRefused(fn () => app(PaymentAllocationService::class)->preview($receipt->id, [['commercial_document_id' => $invoice->id, 'amount' => '1000.00']]));
        $credit = app(CustomerCreditService::class);
        $credit->classifyReceipt($receipt->id, 'deposit', 'intent-0001', 'Deposit', $this->staff);
        $credit->designateCredit($receipt->id, '1000.00', 'credit-0001', 'Credit', $this->staff);
        $this->assertRefused(fn () => $credit->applyCredit($invoice->id, '1000.00', 'apply-0001', 'Apply', $this->staff));
        $this->assertSame('1000.00', $this->outstanding($invoice));
    }

    #[DataProvider('closedStatuses')]
    public function test_a_charge_confirmed_after_the_reservation_closed_is_recorded_but_never_applied(string $status): void
    {
        $reservation = $this->reservationOf($this->customer, ['status' => Reservation::STATUS_AWAITING_PAYMENT]);
        $invoice = $this->issuedInvoiceFor($this->customer, '1000.00', $reservation);
        $payment = $this->reservationCheckout($invoice, '400.00');
        $reservation->forceFill(['status' => $status])->save();

        foreach (range(1, 3) as $ignored) {
            app(ReservationInvoiceService::class)->applyVerified($payment, 'prov-1');
        }

        $payment->refresh();
        $this->assertSame(['succeeded', '1000.00', $status], [$payment->status, $this->outstanding($invoice), $reservation->fresh()->status]);
        $this->assertNotNull($payment->verified_at);
        $this->assertSame(0, PaymentAllocation::count());
        $this->assertSame(1, ReservationStatusEvent::where('event_type', 'late_payment')->count());
        $this->assertSame(0, ReservationStatusEvent::whereIn('event_type', ['confirmed', 'invoice_paid', 'invoice_payment_received'])->count());

        $notices = StaffNotification::where('user_id', $this->staff->id)->get();
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('could not be applied', $notices->first()->body);
        // The whole amount can be returned through the existing refund workflow.
        $this->assertSame(40000, app(RefundService::class)->refundableMinor($payment));
    }

    public static function closedStatuses(): array
    {
        return ['cancelled' => ['cancelled'], 'declined' => ['declined'], 'expired' => ['expired']];
    }

    public function test_a_deposit_is_not_moved_onto_the_invoice_of_a_cancelled_reservation(): void
    {
        $reservation = $this->reservationOf($this->customer, ['deposit_required' => '300.00']);
        $invoice = $this->issuedInvoiceFor($this->customer, '1000.00', $reservation);
        $deposit = $this->depositCheckout($reservation, '300.00');
        $this->cancel($reservation);

        app(ReservationPaymentService::class)->applyVerified($deposit, 'prov-1');
        app(ReservationInvoiceService::class)->creditDeposits($reservation->fresh(), $invoice);

        $this->assertSame(['succeeded', '1000.00'], [$deposit->fresh()->status, $this->outstanding($invoice)]);
        $this->assertSame(1, ReservationStatusEvent::where('event_type', 'late_payment')->count());
    }

    public function test_a_cancelled_bulk_order_takes_no_payment_and_a_completed_one_still_does(): void
    {
        $order = $this->approvedRequest($this->customer, $this->staff, ['request_type' => CateringRequest::TYPE_BULK, 'event_type' => 'bulk_order']);
        $invoice = $order->invoice;
        $open = $this->receipt($this->customer, '500.00', ['commercial_document_id' => $invoice->id]);
        $cash = $this->receipt($this->customer, '500.00', ['commercial_document_id' => $invoice->id, 'payment_method' => 'cash', 'provider' => null]);
        app(CateringRequestService::class)->transition($this->staff, $order->fresh(), 'cancel', ['reason' => 'Event called off'], request());

        Sanctum::actingAs($this->customer);
        $url = '/api/v1/customer/invoices/'.$invoice->id.'/payment';
        $this->assertFalse(app(CustomerInvoicePaymentService::class)->present($invoice->fresh())['can_pay']);
        $message = $this->postJson($url, ['amount' => '500.00'])->assertConflict()->json('message');
        $this->assertStringContainsString('cancelled', $message);

        $payments = app(CustomerInvoicePaymentService::class);
        $this->assertRefused(fn () => $payments->requestCash($this->customer, $invoice, '500.00', request()));
        $this->assertRefused(fn () => $payments->recordCashReceived($this->staff, $invoice, '500.00', request()));
        $this->assertRefused(fn () => $payments->confirmCash($cash, $this->staff, request()));
        $this->assertSame('pending', $cash->fresh()->status);

        $payments->applyVerified($open, 'prov-1');
        $payments->applyVerified($open, 'prov-1');
        $this->assertSame(['succeeded', (string) $invoice->total], [$open->fresh()->status, $this->outstanding($invoice)]);

        $order->fresh()->forceFill(['status' => CateringRequest::STATUS_COMPLETED])->save();
        $this->postJson($url, ['amount' => '500.00'])->assertSuccessful();
    }

    public function test_an_invoice_stays_payable_while_any_order_raised_from_it_is_live(): void
    {
        $invoice = $this->issuedInvoiceFor($this->customer, '100.00');
        $first = $this->orderFor($invoice->id, Order::STATUS_CANCELLED);
        $checkout = fn () => app(CustomerInvoicePaymentService::class)->createIntent($this->customer, $invoice, '50.00', request());
        $this->assertRefused($checkout);

        $this->orderFor($invoice->id, Order::STATUS_CONFIRMED);
        $this->assertSame('pending', $checkout()->status);
        $this->assertSame(Order::STATUS_CANCELLED, $first->fresh()->status);
    }

    public function test_cash_cannot_be_confirmed_on_a_cancelled_order(): void
    {
        $order = $this->orderFor(null, Order::STATUS_CANCELLED);
        $this->assertRefused(fn () => app(OrderService::class)->confirmPayment($order, $this->staffWith(['financials.payments.confirm_cash'])));
        $this->assertSame(['pending', 0], [$order->fresh()->payment_status, PaymentTransaction::where('order_id', $order->id)->count()]);
    }

    public function test_an_unreachable_realtime_server_does_not_lose_the_payment_notices(): void
    {
        $order = $this->approvedRequest($this->customer, $this->staff, ['request_type' => CateringRequest::TYPE_BULK, 'event_type' => 'bulk_order']);
        $payment = $this->receipt($this->customer, '100.00', ['commercial_document_id' => $order->invoice_id]);
        Event::listen(FinancialPaymentUpdated::class, fn () => throw new BroadcastException('Realtime server is down'));

        foreach ([1, 2] as $ignored) {
            app(CustomerInvoicePaymentService::class)->applyVerified($payment, 'prov-1');
        }

        $this->assertSame(1, StaffNotification::where('user_id', $this->staff->id)->where('event', 'like', 'service_payment%')->count());
        $this->assertSame(1, CustomerNotification::where('customer_id', $this->customer->id)->where('event', 'invoice_payment_received')->count());
    }

    // ---- Refunds ----------------------------------------------------------------

    #[DataProvider('refundStages')]
    public function test_only_money_that_is_not_being_returned_can_settle_an_invoice(string $stage, string $available): void
    {
        $invoice = $this->issuedInvoiceFor($this->customer, '1000.00');
        $receipt = $this->looseReceipt($this->customer, '1000.00');
        $this->refund($receipt, '400.00', $stage, $this->staff, $this->approver);

        $allocations = app(PaymentAllocationService::class);
        $this->assertSame($available, PaymentAllocationService::formatMinorUnits($allocations->availableMinorForPayment($receipt->id)));
        // No refund state changes what the invoice says is owed by itself.
        $this->assertSame('1000.00', $this->outstanding($invoice));

        $line = fn (string $amount): array => [['commercial_document_id' => $invoice->id, 'amount' => $amount]];
        if ($available !== '1000.00') {
            $this->assertRefused(fn () => $allocations->allocate($receipt->id, $line('1000.00'), 'alloc-too-much', $this->staff));
            $this->assertRefused(fn () => $allocations->preview($receipt->id, $line('1000.00')));
        }
        $allocations->allocate($receipt->id, $line($available), 'alloc-exact', $this->staff);
        $this->assertSame(PaymentAllocationService::formatMinorUnits(100000 - PaymentAllocationService::toMinorUnits($available)), $this->outstanding($invoice));
        $this->assertSame([], collect($allocations->eligiblePayments()->items())->pluck('id')->all(), 'Nothing is left to allocate.');
    }

    public static function refundStages(): array
    {
        return [
            'requested reserves the money' => ['requested', '600.00'],
            'approved reserves the money' => ['approved', '600.00'],
            'submitted reserves the money' => ['submitted', '600.00'],
            'confirmed removes the money' => ['confirmed', '600.00'],
            'rejected releases the money' => ['rejected', '1000.00'],
            'failed releases the money' => ['failed', '1000.00'],
        ];
    }

    public function test_refunded_money_cannot_become_customer_credit(): void
    {
        $receipt = $this->looseReceipt($this->customer, '1000.00');
        $credit = app(CustomerCreditService::class);
        $credit->classifyReceipt($receipt->id, 'deposit', 'intent-0002', 'Deposit', $this->staff);
        $this->refund($receipt, '1000.00', RefundRequest::STATUS_CONFIRMED, $this->staff, $this->approver);

        $this->assertRefused(fn () => $credit->designateCredit($receipt->id, '0.01', 'credit-0002', 'Credit', $this->staff));
        $this->assertSame([], $credit->eligibleReceipts()->items());
    }

    public function test_a_refund_across_part_payments_reopens_only_what_was_returned_and_counts_once(): void
    {
        $reservation = $this->reservationOf($this->customer);
        $invoice = $this->issuedInvoiceFor($this->customer, '1000.00', $reservation);
        $payments = array_map(fn (string $amount) => $this->reservationCheckout($invoice, $amount), ['300.00', '300.00', '400.00']);
        foreach ($payments as $payment) {
            app(ReservationInvoiceService::class)->applyVerified($payment, 'prov-'.$payment->id);
        }
        $this->assertSame('0.00', $this->outstanding($invoice));

        // Money that settles an invoice is released first, then returned.
        $refunds = app(RefundService::class);
        $this->assertRefused(fn () => $refunds->create($payments[1]->id, '300.00', 'Too early', 'RF-EARLY-01', $this->staff));
        $allocation = PaymentAllocation::whereRelation('operation', 'payment_transaction_id', $payments[1]->id)->sole();
        app(PaymentAllocationService::class)->reverse($allocation, 'reverse-0001', 'Refund agreed', $this->staff);
        $this->assertSame('300.00', $this->outstanding($invoice));

        $refund = $this->refund($payments[1], '300.00', RefundRequest::STATUS_CONFIRMED, $this->staff, $this->approver);
        foreach ([1, 2] as $ignored) {
            $refunds->confirm($refund->id, $this->approver, 'BANK-1', 'Signed receipt on file');
        }
        $this->assertRefused(fn () => $refunds->fail($refund->id, $this->approver, 'A completed refund is final'));

        $this->assertSame(['300.00', '700.00'], [$this->outstanding($invoice), $reservation->fresh()->amount_paid]);
        $this->assertSame(1, $refund->events()->where('action', 'confirmed')->count());
        $this->assertSame(0, $refunds->refundableMinor($payments[1]));
        // Nothing was deleted: three payments, three allocations, one reversal.
        $this->assertSame([3, 3, 1], [PaymentTransaction::count(), PaymentAllocation::count(), PaymentAllocationReversal::count()]);
    }

    public function test_a_part_refunded_deposit_credits_only_what_was_kept(): void
    {
        $reservation = $this->reservationOf($this->customer, ['deposit_required' => '500.00', 'price_total' => '1000.00']);
        $deposit = $this->depositCheckout($reservation, '500.00');
        app(ReservationPaymentService::class)->applyVerified($deposit, 'prov-1');
        $refund = $this->refund($deposit, '200.00', RefundRequest::STATUS_SUBMITTED, $this->staff, $this->approver);
        $invoice = $this->issuedInvoiceFor($this->customer, '1000.00', $reservation);
        $invoices = app(ReservationInvoiceService::class);

        $invoices->creditDeposits($reservation, $invoice);
        $this->assertSame('1000.00', $this->outstanding($invoice), 'An undecided refund holds the deposit back.');

        app(RefundService::class)->confirm($refund->id, $this->approver, 'BANK-1', 'Signed receipt on file');
        $this->assertSame(['700.00', '300.00'], [$this->outstanding($invoice), $reservation->fresh()->amount_paid]);
        $invoices->creditDeposits($reservation, $invoice);
        $this->assertSame('700.00', $this->outstanding($invoice));
    }

    public function test_a_failed_deposit_refund_puts_the_deposit_back_on_the_invoice(): void
    {
        $reservation = $this->reservationOf($this->customer, ['deposit_required' => '500.00']);
        $deposit = $this->depositCheckout($reservation, '500.00');
        app(ReservationPaymentService::class)->applyVerified($deposit, 'prov-1');
        $refund = $this->refund($deposit, '500.00', RefundRequest::STATUS_SUBMITTED, $this->staff, $this->approver);
        $invoice = $this->issuedInvoiceFor($this->customer, '1000.00', $reservation);

        app(RefundService::class)->fail($refund->id, $this->approver, 'The bank returned it');
        $this->assertSame(['500.00', '500.00'], [$this->outstanding($invoice), $reservation->fresh()->amount_paid]);
    }

    public function test_repeated_provider_refund_notices_move_no_money(): void
    {
        $receipt = $this->looseReceipt($this->customer, '1000.00');
        $refund = $this->refund($receipt, '400.00', RefundRequest::STATUS_SUBMITTED, $this->staff, $this->approver);
        $payload = json_encode(['event' => 'refund.processed', 'data' => ['status' => 'processed', 'transaction_reference' => $receipt->transaction_reference, 'reference' => $receipt->transaction_reference, 'amount' => 40000, 'currency' => 'GHS']]);
        foreach ([1, 2] as $ignored) {
            $this->call('POST', '/api/v1/payments/paystack/webhook', [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $payload, 'sk_test'),
            ], $payload);
        }
        $this->assertSame('submitted', $refund->fresh()->status, 'Only the reviewed confirmation completes a refund.');
        $this->assertSame(60000, app(RefundService::class)->refundableMinor($receipt->fresh()));
    }

    // ---- Helpers ------------------------------------------------------------------

    private function cancel(Reservation $reservation): void
    {
        app(ReservationService::class)->cancel($reservation, 'staff', $this->staff->id, request(), 'Called off');
    }

    private function orderFor(?int $invoiceId, string $status, array $overrides = []): Order
    {
        return Order::create($overrides + [
            'order_number' => OrderService::generateOrderNumber(), 'customer_id' => $this->customer->id, 'commercial_document_id' => $invoiceId,
            'order_type' => Order::TYPE_PICKUP, 'customer_name' => 'Efua', 'customer_phone' => '0205000901', 'status' => $status,
            'subtotal' => '100.00', 'delivery_fee' => '0.00', 'total' => '100.00', 'grand_total' => '100.00',
            'payment_method' => Order::PAYMENT_METHOD_CASH, 'payment_status' => Order::PAYMENT_STATUS_PENDING,
        ]);
    }

    private function assertRefused(callable $work): void
    {
        try {
            $work();
        } catch (DomainException $exception) {
            $this->assertNotSame('', $exception->getMessage());

            return;
        }
        $this->fail('The operation should have been refused.');
    }
}
