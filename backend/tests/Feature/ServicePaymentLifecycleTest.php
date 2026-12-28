<?php

namespace Tests\Feature;

use App\Models\CateringOrderDetail;
use App\Models\CateringRequest;
use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\PaymentAllocation;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\RefundRequest;
use App\Models\Reservation;
use App\Models\ReservationCategory;
use App\Models\StaffNotification;
use App\Models\User;
use App\Services\CateringFulfilmentService;
use App\Services\CateringOrderService;
use App\Services\CustomerInvoicePaymentService;
use App\Services\PaymentAllocationService;
use App\Services\ReservationInvoiceService;
use App\Services\ReservationPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\CreatesCateringFixtures;
use Tests\Feature\Concerns\CreatesReservationFixtures;
use Tests\TestCase;

/**
 * Finishing a service and settling its invoice are separate. Covers the money
 * owed on reservations, venue bookings and kitchen bulk orders, the staff
 * notifications a payment raises, and the dashboard that reports both.
 */
class ServicePaymentLifecycleTest extends TestCase
{
    use CreatesCateringFixtures, CreatesReservationFixtures {
        CreatesReservationFixtures::staffWith insteadof CreatesCateringFixtures;
    }
    use RefreshDatabase;

    private const RESERVATION_STAFF = ['reservations.view', 'reservations.manage', 'reservations.financials.view', 'commercial_documents.view', 'commercial_documents.manage', 'commercial_documents.issue'];

    private Customer $customer;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = $this->cateringCustomer('0205000101', ['name' => 'Ama Mensah']);
        $this->staff = $this->staffWith(self::RESERVATION_STAFF);
        PaymentGateway::create([
            'provider' => 'paystack', 'display_name' => 'Paystack', 'public_key' => 'pk_test', 'secret_key' => 'sk_test',
            'is_enabled' => true, 'is_default' => true,
        ]);
        Http::fake(['*' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.example/pay']])]);
    }

    // ---- Reservations -------------------------------------------------------

    public function test_a_completed_reservation_keeps_its_balance_payable_and_part_paid(): void
    {
        $invoice = $this->reservationInvoice('5000.00');
        $this->payReservation($invoice, '2000.00');
        $reservation = $this->complete($invoice);

        $this->assertSame(Reservation::STATUS_COMPLETED, $reservation->status);
        $this->assertNotSame(Reservation::PAYMENT_PAID, $reservation->payment_status);

        Sanctum::actingAs($this->staff);
        $this->getJson('/api/v1/admin/reservations/'.$reservation->id)->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.financial_summary.status', 'partially_paid')
            ->assertJsonPath('data.financial_summary.outstanding', '3000.00')
            ->assertJsonPath('data.financial_summary.completed_with_balance', true);

        $url = '/api/v1/customer/reservations/'.$reservation->reference.'/invoice';
        Sanctum::actingAs($this->customer);
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.can_pay', true)
            ->assertJsonPath('data.paid_amount', '2000.00')
            ->assertJsonPath('data.outstanding_amount', '3000.00');

        $this->postJson("$url/payment", ['amount' => '3000.01'])->assertConflict();
        $this->postJson("$url/payment", ['amount' => '1000.00'])->assertSuccessful();
        $this->settle($this->latestPayment($invoice));
        $this->postJson("$url/payment")->assertSuccessful()->assertJsonPath('data.amount', '2000.00');
        $this->settle($this->latestPayment($invoice));

        $this->getJson($url)->assertJsonPath('data.payment_state', 'fully_paid')->assertJsonPath('data.can_pay', false);
        $this->postJson("$url/payment", ['amount' => '1.00'])->assertConflict();
        $reservation->refresh();
        $this->assertSame([Reservation::STATUS_COMPLETED, Reservation::PAYMENT_PAID, '5000.00'], [$reservation->status, $reservation->payment_status, $reservation->amount_paid]);
    }

    #[DataProvider('closedStatuses')]
    public function test_a_reservation_that_will_not_happen_takes_no_payment(string $status): void
    {
        $invoice = $this->reservationInvoice('5000.00');
        $invoice->reservation->forceFill(['status' => $status])->save();

        Sanctum::actingAs($this->customer);
        $this->postJson('/api/v1/customer/reservations/'.$invoice->reservation->reference.'/invoice/payment')->assertConflict();
    }

    public static function closedStatuses(): array
    {
        return ['cancelled' => ['cancelled'], 'declined' => ['declined'], 'expired' => ['expired']];
    }

    public function test_a_deposit_counts_towards_the_invoice_even_after_completion(): void
    {
        $reservation = $this->reservation(['price_total' => '5000.00', 'deposit_required' => '2000.00', 'status' => Reservation::STATUS_CONFIRMED]);
        $deposit = $this->payment(['reservation_id' => $reservation->id, 'payment_purpose' => ReservationPaymentService::PURPOSE, 'amount' => '2000.00']);
        app(ReservationPaymentService::class)->applyVerified($deposit, 'prov-1');
        $reservation->forceFill(['status' => Reservation::STATUS_COMPLETED, 'completed_at' => now()])->save();

        $invoice = $this->reservationInvoice('5000.00', $reservation);
        $summary = app(ReservationInvoiceService::class)->summary($invoice->fresh());

        $this->assertSame(['2000.00', '3000.00', 'partially_paid'], [$summary['paid_amount'], $summary['outstanding_amount'], $summary['payment_state']]);
        $this->assertSame(['2000.00', Reservation::STATUS_COMPLETED], [$reservation->fresh()->amount_paid, $reservation->fresh()->status]);

        // Applying it again changes nothing.
        app(ReservationInvoiceService::class)->creditDeposits($reservation, $invoice);
        $this->assertSame(1, PaymentAllocation::count());
    }

    public function test_pending_and_failed_attempts_are_never_counted_as_paid(): void
    {
        $invoice = $this->reservationInvoice('5000.00');
        $this->pendingInvoicePayment($invoice, '2500.00');
        app(ReservationInvoiceService::class)->markFailed($this->pendingInvoicePayment($invoice, '2500.00'), 'failed');

        $this->assertSame('0.00', app(ReservationInvoiceService::class)->summary($invoice->fresh())['paid_amount']);
        $this->assertSame('0.00', $invoice->reservation->fresh()->amount_paid);
        $this->assertSame(0, StaffNotification::where('event', 'like', 'service_payment%')->count());
    }

    public function test_two_checkouts_paid_at_once_never_overpay_and_no_money_is_lost(): void
    {
        $invoice = $this->reservationInvoice('5000.00');
        Sanctum::actingAs($this->customer);
        $url = '/api/v1/customer/reservations/'.$invoice->reservation->reference.'/invoice/payment';
        $this->postJson($url, ['amount' => '4000.00'])->assertSuccessful();
        $first = $this->latestPayment($invoice);
        $this->postJson($url, ['amount' => '3000.00'])->assertSuccessful();
        $second = $this->latestPayment($invoice);
        $this->assertSame('cancelled', $first->fresh()->status, 'Only one checkout is open at a time.');

        // The customer completes both pages at the provider anyway.
        $this->settle($second);
        $this->settle($first);

        $summary = app(ReservationInvoiceService::class)->summary($invoice->fresh());
        $this->assertSame(['5000.00', '0.00'], [$summary['paid_amount'], $summary['outstanding_amount']]);
        $this->assertSame('succeeded', $first->fresh()->status);
        $this->assertSame(200000, app(PaymentAllocationService::class)->availableMinorForPayment($first->id), 'GHS 2,000 stays on the receipt for staff to return.');
        $this->assertStringContainsString('GHS 2,000.00 could not be applied', $this->notificationFor($this->staff, $first)->body);
    }

    public function test_a_reversed_allocation_reopens_the_balance(): void
    {
        $invoice = $this->reservationInvoice('5000.00');
        $this->payReservation($invoice, '5000.00');
        $this->assertSame(Reservation::PAYMENT_PAID, $invoice->reservation->fresh()->payment_status);
        $this->complete($invoice);

        app(PaymentAllocationService::class)->reverse(PaymentAllocation::firstOrFail(), 'reverse-test-0001', 'Charge disputed', $this->staff);

        $reservation = $invoice->reservation->fresh();
        $this->assertSame(['0.00', Reservation::STATUS_COMPLETED], [$reservation->amount_paid, $reservation->status]);
        $this->assertNotSame(Reservation::PAYMENT_PAID, $reservation->payment_status);
        Sanctum::actingAs($this->customer);
        $this->getJson('/api/v1/customer/reservations/'.$reservation->reference.'/invoice')->assertJsonPath('data.can_pay', true)->assertJsonPath('data.outstanding_amount', '5000.00');
    }

    public function test_a_refunded_deposit_no_longer_counts_as_paid(): void
    {
        $reservation = $this->reservation(['price_total' => '5000.00', 'deposit_required' => '2000.00', 'status' => Reservation::STATUS_CONFIRMED]);
        $deposit = $this->payment(['reservation_id' => $reservation->id, 'payment_purpose' => ReservationPaymentService::PURPOSE, 'amount' => '2000.00']);
        app(ReservationPaymentService::class)->applyVerified($deposit, 'prov-1');
        $this->assertSame('2000.00', $reservation->fresh()->amount_paid);

        RefundRequest::forceCreate([
            'refund_reference' => 'RF-1', 'payment_transaction_id' => $deposit->id, 'customer_id' => $this->customer->id,
            'amount' => '2000.00', 'currency' => 'GHS', 'status' => RefundRequest::STATUS_CONFIRMED, 'reason' => 'Agreed', 'requested_at' => now(),
        ]);
        $reservation->refresh();
        app(ReservationPaymentService::class)->refreshPaid($reservation);
        $reservation->save();

        $this->assertSame('0.00', $reservation->fresh()->amount_paid);
        $this->assertSame('refunded', $this->row('reservations', $reservation->reference)['financials']['status']);
    }

    // ---- Kitchen bulk orders --------------------------------------------------

    public function test_a_completed_bulk_order_keeps_its_balance_payable(): void
    {
        [$order, $invoice] = $this->completedBulkOrder('400.00');
        Sanctum::actingAs($this->customer);
        $this->getJson('/api/v1/customer/catering/'.$order->reference)->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.financial_summary.status', 'partially_paid')
            ->assertJsonPath('data.financial_summary.outstanding', '800.00')
            ->assertJsonPath('data.invoice.invoice_payment.can_pay', true);
        $this->assertSame('pending', $order->order->fresh()->payment_status);

        $url = '/api/v1/customer/invoices/'.$invoice->id.'/payment';
        $this->postJson($url, ['amount' => '800.01'])->assertConflict();
        $this->postJson($url, ['amount' => '800.00'])->assertSuccessful();
        app(CustomerInvoicePaymentService::class)->applyVerified($this->latestPayment($invoice), 'prov-final');

        $this->getJson('/api/v1/customer/catering/'.$order->reference)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.financial_summary.status', 'fully_paid');
        $this->assertSame('paid', $order->order->fresh()->payment_status, 'The linked order stops showing cash as awaited.');
    }

    // ---- Notifications --------------------------------------------------------

    #[DataProvider('bookingModes')]
    public function test_a_verified_reservation_payment_notifies_staff_once(string $mode, string $type): void
    {
        $invoice = $this->reservationInvoice('5000.00', $this->reservation(['resource_mode' => $mode]));
        $finance = $this->staffWith(['financials.view']);
        $viewer = $this->staffWith(['reservations.view']);
        $payment = $this->pendingInvoicePayment($invoice, '2600.00');

        $this->webhook($payment);
        $this->webhook($payment);

        $notification = $this->notificationFor($this->staff, $payment);
        $this->assertSame('/admin/reservations?reservation='.$invoice->reservation_id, $notification->action_path);
        $this->assertSame(1, $this->serviceNotifications($this->staff));
        $this->assertSame(1, $this->serviceNotifications($finance));
        $this->assertSame('/admin/commercial-documents?document='.$invoice->id, $this->notificationFor($finance, $payment)->action_path);
        $this->assertSame(0, $this->serviceNotifications($viewer), 'Staff without financial access are not told amounts.');
        $this->assertSame(1, PaymentAllocation::count());

        $details = $notification->details;
        $this->assertSame($type, $details['service_type']);
        foreach ([
            'customer_name' => 'Ama Mensah', 'service_reference' => $invoice->reservation->reference, 'payment_reference' => $payment->transaction_reference,
            'invoice_reference' => $invoice->document_number, 'currency' => 'GHS', 'payment_method' => 'Paystack', 'amount' => '2600.00',
            'previously_paid' => '0.00', 'paid' => '2600.00', 'total' => '5000.00', 'outstanding' => '2400.00', 'financial_status' => 'partially_paid',
        ] as $field => $value) {
            $this->assertSame($value, $details[$field], $field);
        }

        $second = $this->pendingInvoicePayment($invoice, '2400.00');
        $this->webhook($second);
        $details = $this->notificationFor($this->staff, $second)->details;
        $this->assertSame(['2600.00', '5000.00', '0.00', 'fully_paid'], [$details['previously_paid'], $details['paid'], $details['outstanding'], $details['financial_status']]);
    }

    public static function bookingModes(): array
    {
        return ['reservation' => ['table', 'Reservation'], 'venue booking' => ['venue', 'Venue booking']];
    }

    public function test_a_bulk_order_payment_links_to_the_order(): void
    {
        $kitchen = $this->staffWith(['catering.requests.view', 'commercial_documents.view']);
        [$order, $invoice] = $this->completedBulkOrder('400.00');
        $payment = $this->payment(['commercial_document_id' => $invoice->id, 'payment_purpose' => 'invoice', 'amount' => '300.00']);
        $this->webhook($payment);
        $this->webhook($payment);

        $notification = $this->notificationFor($kitchen, $payment);
        $this->assertSame('/admin/catering?request='.$order->id, $notification->action_path);
        $this->assertSame(['400.00', '700.00', '500.00'], [$notification->details['previously_paid'], $notification->details['paid'], $notification->details['outstanding']]);
        $this->assertSame(1, StaffNotification::where('user_id', $kitchen->id)->where('subject_id', $order->id)->where('event', 'like', 'service_payment%')
            ->whereJsonContains('details->payment_reference', $payment->transaction_reference)->count());
    }

    public function test_a_browser_return_without_a_verified_charge_notifies_nobody(): void
    {
        $invoice = $this->reservationInvoice('5000.00');
        $payment = $this->pendingInvoicePayment($invoice, '2500.00');
        Sanctum::actingAs($this->customer);

        $this->getJson('/api/v1/customer/reservations/'.$invoice->reservation->reference.'/invoice/payment/verify?reference='.$payment->transaction_reference);

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, StaffNotification::where('event', 'like', 'service_payment%')->count());
    }

    public function test_amounts_disappear_when_financial_access_is_withdrawn(): void
    {
        $invoice = $this->reservationInvoice('5000.00');
        $payment = $this->pendingInvoicePayment($invoice, '2500.00');
        $this->webhook($payment);
        $notification = $this->notificationFor($this->staff, $payment);

        Sanctum::actingAs($this->staff);
        $this->getJson('/api/v1/admin/dashboard/services')->assertJsonPath('data.recent_payments.0.id', $notification->id);
        $this->getJson('/api/v1/admin/notifications/'.$notification->id)->assertOk()->assertJsonPath('data.details.amount', '2500.00')->assertJsonPath('data.customer', null);

        $role = $this->staff->roles->first();
        $role->permissions()->detach($role->permissions->whereIn('slug', ['reservations.financials.view'])->pluck('id'));
        Sanctum::actingAs($this->staff->fresh());
        $response = $this->getJson('/api/v1/admin/notifications/'.$notification->id)->assertOk()->assertJsonPath('data.details', null);
        $this->assertStringNotContainsString('2,500', $response->getContent());
        $this->getJson('/api/v1/admin/dashboard/services')->assertJsonPath('data.recent_payments', []);
    }

    // ---- Dashboard ------------------------------------------------------------

    public function test_the_dashboard_reports_counts_and_ledger_totals(): void
    {
        $partly = $this->reservationInvoice('5000.00');
        $this->payReservation($partly, '2500.00');
        $this->complete($partly);
        $this->reservation(['status' => Reservation::STATUS_PENDING, 'price_total' => '900.00']);
        $cancelled = $this->reservationInvoice('700.00');
        $cancelled->reservation->forceFill(['status' => Reservation::STATUS_CANCELLED])->save();
        $venue = $this->reservationInvoice('1000.00', $this->reservation(['resource_mode' => 'venue']));
        $this->payReservation($venue, '1000.00');
        [$bulk] = $this->completedBulkOrder('400.00');

        Sanctum::actingAs($this->staffWith([...self::RESERVATION_STAFF, 'catering.requests.view']));
        $sections = $this->getJson('/api/v1/admin/dashboard/services')->assertOk()->json('data.sections');

        $this->assertSame([3, 1, 0, 1, 1], $this->pick($sections['reservations'], ['total', 'pending', 'confirmed', 'completed', 'closed']));
        // The cancelled GHS 700 and the unreviewed GHS 900 are not money owed.
        $this->assertSame(['2500.00', '2500.00', 1, 1, 1, 0], $this->pick($sections['reservations']['money'], ['paid', 'outstanding', 'owing', 'completed_owing', 'partially_paid', 'fully_paid']));
        $this->assertSame([1, 1, 1], $this->pick($sections['bookings'], ['total', 'confirmed', 'upcoming']));
        $this->assertSame(['1000.00', '0.00', 1], $this->pick($sections['bookings']['money'], ['paid', 'outstanding', 'fully_paid']));
        $this->assertSame([1, 1], $this->pick($sections['bulk'], ['total', 'completed']));
        $this->assertSame(['1200.00', '400.00', '800.00'], $this->pick($sections['bulk']['money'], ['invoiced', 'paid', 'outstanding']));

        $row = $this->getJson('/api/v1/admin/dashboard/services/bulk')->assertOk()->json('data.0');
        $this->assertSame([$bulk->reference, 'completed', '/admin/catering?request='.$bulk->id], $this->pick($row, ['reference', 'state', 'path']));
        $this->assertSame(['partially_paid', '800.00', true], $this->pick($row['financials'], ['status', 'outstanding', 'completed_with_balance']));

        $history = $this->getJson('/api/v1/admin/dashboard/services/reservation/'.$partly->reservation_id.'/payments')->assertOk()->json('data.payments');
        $this->assertSame([['2500.00', 'succeeded', '2500.00']], array_map(fn (array $payment) => $this->pick($payment, ['amount', 'status', 'applied']), $history));
    }

    public function test_the_dashboard_hides_money_and_sections_by_permission(): void
    {
        $invoice = $this->reservationInvoice('5000.00');
        $this->payReservation($invoice, '2500.00');
        $this->completedBulkOrder('400.00');

        Sanctum::actingAs($this->staffWith(['reservations.view']));
        $response = $this->getJson('/api/v1/admin/dashboard/services')->assertOk()
            ->assertJsonPath('data.sections.reservations.total', 1)
            ->assertJsonPath('data.sections.reservations.money', null)
            ->assertJsonPath('data.sections.bulk', null);
        $list = $this->getJson('/api/v1/admin/dashboard/services/reservations')->assertOk()
            ->assertJsonPath('data.0.financials', null)->assertJsonPath('data.0.invoice', null);
        foreach (['5000.00', '2500.00', $invoice->document_number] as $private) {
            $this->assertStringNotContainsString($private, $response->getContent().$list->getContent());
        }
        $this->getJson('/api/v1/admin/dashboard/services/reservations?search='.$invoice->document_number)->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/dashboard/services/reservations?outstanding=1')->assertForbidden();
        $this->getJson('/api/v1/admin/dashboard/services/reservations?financial_status=unpaid')->assertForbidden();
        $this->getJson('/api/v1/admin/dashboard/services/bulk')->assertForbidden();
        $this->getJson('/api/v1/admin/dashboard/services/reservation/'.$invoice->reservation_id.'/payments')->assertForbidden();

        Sanctum::actingAs($this->customer);
        $this->assertContains($this->getJson('/api/v1/admin/dashboard/services')->status(), [401, 403]);
    }

    public function test_dashboard_filters_search_and_pages(): void
    {
        $partly = $this->reservationInvoice('5000.00');
        $this->payReservation($partly, '2600.00');
        $unpaid = $this->reservationInvoice('800.00');
        $this->reservation(['status' => Reservation::STATUS_CANCELLED]);
        Sanctum::actingAs($this->staff);
        $references = fn (string $query): array => array_column($this->getJson('/api/v1/admin/dashboard/services/reservations?'.$query)->assertOk()->json('data'), 'reference');

        $this->assertSame([$partly->reservation->reference], $references('financial_status=partially_paid'));
        $this->assertSame([$unpaid->reservation->reference], $references('financial_status=unpaid&outstanding=1'));
        $this->assertCount(1, $references('state=closed'));
        $this->assertSame([$unpaid->reservation->reference], $references('search='.$unpaid->document_number));
        $this->assertSame([], $references('search=%25'), 'A wildcard is searched for literally.');
        $this->getJson('/api/v1/admin/dashboard/services/reservations?per_page=2&page=2')->assertJsonPath('meta.total', 3)->assertJsonPath('meta.last_page', 2)->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/dashboard/services/reservations?state=nonsense')->assertUnprocessable();
    }

    // ---- Helpers --------------------------------------------------------------

    private function pick(array $values, array $keys): array
    {
        return array_map(fn (string $key) => $values[$key], $keys);
    }

    private function row(string $kind, string $reference): array
    {
        Sanctum::actingAs($this->staff);

        return $this->getJson("/api/v1/admin/dashboard/services/$kind?search=$reference")->assertOk()->json('data.0');
    }

    private function reservation(array $overrides = []): Reservation
    {
        $category = ReservationCategory::query()->first() ?? $this->reservationCategory(ReservationCategory::CODE_TABLE);

        return Reservation::create($overrides + [
            'reference' => 'RSV-'.Str::upper(Str::random(8)), 'reservation_category_id' => $category->id, 'customer_id' => $this->customer->id,
            'resource_mode' => Reservation::MODE_TABLE, 'status' => Reservation::STATUS_PENDING, 'payment_status' => Reservation::PAYMENT_NOT_REQUIRED,
            'party_size' => 4, 'starts_at' => now()->addDays(3)->setTime(18, 0), 'ends_at' => now()->addDays(3)->setTime(20, 0),
            'contact_name' => $this->customer->name, 'contact_phone' => $this->customer->phone, 'contact_email' => $this->customer->email,
            'price_total' => '0.00', 'currency' => 'GHS', 'deposit_percentage' => '0.00', 'deposit_required' => '0.00', 'amount_paid' => '0.00', 'submitted_at' => now(),
        ]);
    }

    /** An issued, accepted invoice with a 10% minimum first payment. */
    private function reservationInvoice(string $total, ?Reservation $reservation = null): CommercialDocument
    {
        $reservation ??= $this->reservation();
        Sanctum::actingAs($this->staff);
        $base = "/api/v1/admin/reservations/{$reservation->id}/invoice";
        $this->postJson($base, ['minimum_payment_percentage' => '10', 'lines' => [['description' => 'Service', 'quantity' => '1', 'unit_price' => $total]]])->assertOk();
        $this->postJson("$base/send")->assertOk();
        Sanctum::actingAs($this->customer);
        $this->postJson('/api/v1/customer/reservations/'.$reservation->reference.'/invoice/accept')->assertOk();

        return CommercialDocument::where('reservation_id', $reservation->id)->latest('id')->firstOrFail();
    }

    private function complete(CommercialDocument $invoice): Reservation
    {
        Sanctum::actingAs($this->staff);
        $this->postJson('/api/v1/admin/reservations/'.$invoice->reservation_id.'/complete')->assertOk();

        return $invoice->reservation->fresh();
    }

    /** @return array{0: CateringRequest, 1: CommercialDocument} a GHS 1,200 collection order, delivered and closed */
    private function completedBulkOrder(string $paid): array
    {
        $staff = $this->staffWith(['catering.requests.manage']);
        $order = $this->approvedRequest($this->customer, $staff, ['request_type' => CateringRequest::TYPE_BULK, 'event_type' => 'bulk_order']);
        $invoice = $order->invoice;
        app(CustomerInvoicePaymentService::class)->applyVerified(
            $this->payment(['commercial_document_id' => $invoice->id, 'payment_purpose' => 'invoice', 'amount' => $paid]), 'prov-'.Str::random(6));
        $schedule = $invoice->paymentSchedules()->create(['position' => 1, 'kind' => 'deposit', 'amount' => $paid]);
        app(CateringOrderService::class)->confirm($staff, $order->fresh(), request());
        $this->assertNotNull($schedule);
        foreach ([
            CateringOrderDetail::STAGE_SCHEDULED, CateringOrderDetail::STAGE_PREPARING, CateringOrderDetail::STAGE_QUALITY_CHECK, CateringOrderDetail::STAGE_PACKED,
            CateringOrderDetail::STAGE_READY_COLLECTION, CateringOrderDetail::STAGE_COLLECTED, CateringOrderDetail::STAGE_COMPLETED,
        ] as $stage) {
            app(CateringFulfilmentService::class)->advance($staff, $order->fresh(), $stage, [], request());
        }

        return [$order->fresh(['order']), $invoice->fresh()];
    }

    private function payment(array $overrides): PaymentTransaction
    {
        return PaymentTransaction::create($overrides + [
            'customer_id' => $this->customer->id, 'transaction_reference' => 'TEST-'.Str::upper(Str::random(12)), 'provider' => 'paystack',
            'payment_method' => 'gateway', 'currency' => 'GHS', 'status' => 'pending', 'reporting_date' => now()->toDateString(),
            'metadata' => ['gateway_id' => PaymentGateway::firstOrFail()->id],
        ]);
    }

    private function pendingInvoicePayment(CommercialDocument $invoice, string $amount): PaymentTransaction
    {
        return $this->payment([
            'reservation_id' => $invoice->reservation_id, 'commercial_document_id' => $invoice->id,
            'payment_purpose' => ReservationInvoiceService::PURPOSE, 'amount' => $amount,
        ]);
    }

    private function payReservation(CommercialDocument $invoice, string $amount): void
    {
        $this->settle($this->pendingInvoicePayment($invoice, $amount));
    }

    private function settle(PaymentTransaction $payment): void
    {
        app(ReservationInvoiceService::class)->applyVerified($payment, 'prov-'.$payment->id);
    }

    private function latestPayment(CommercialDocument $invoice): PaymentTransaction
    {
        return PaymentTransaction::where('commercial_document_id', $invoice->id)->latest('id')->firstOrFail();
    }

    private function webhook(PaymentTransaction $payment): void
    {
        $payload = json_encode(['event' => 'charge.success', 'data' => [
            'id' => 900 + $payment->id, 'reference' => $payment->transaction_reference, 'status' => 'success', 'currency' => 'GHS',
            'amount' => PaymentAllocationService::toMinorUnits((string) $payment->amount),
        ]]);
        $this->call('POST', '/api/v1/payments/paystack/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $payload, 'sk_test'),
        ], $payload)->assertSuccessful();
        $this->assertSame('succeeded', $payment->fresh()->status);
    }

    private function notificationFor(User $user, PaymentTransaction $payment): StaffNotification
    {
        return StaffNotification::where('user_id', $user->id)->get()
            ->firstOrFail(fn (StaffNotification $row) => ($row->details['payment_reference'] ?? null) === $payment->transaction_reference);
    }

    private function serviceNotifications(User $user): int
    {
        return StaffNotification::where('user_id', $user->id)->where('event', 'like', 'service_payment%')->count();
    }
}
