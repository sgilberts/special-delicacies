<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentAllocation;
use App\Models\PaymentTransaction;
use App\Models\Reservation;
use App\Models\Role;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PaymentTransactionService;
use App\Services\ReservationInvoiceService;
use App\Services\ReservationPaymentService;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesPaymentFixtures;
use Tests\TestCase;

class SettlementRemediationTest extends TestCase
{
    use CreatesPaymentFixtures;
    use RefreshDatabase;

    public function test_confirming_cash_on_an_order_already_paid_by_invoice_records_no_second_receipt(): void
    {
        $customer = $this->customer();
        $invoice = $this->issuedInvoiceFor($customer, '50.00');
        $order = $this->order(['payment_status' => Order::PAYMENT_STATUS_PAID]);
        $order->forceFill(['commercial_document_id' => $invoice->id])->save();

        app(OrderService::class)->confirmPayment($order, $this->admin());

        $this->assertSame(0, PaymentTransaction::where('order_id', $order->id)->count());
    }

    public function test_an_order_is_marked_paid_in_the_same_commit_as_its_cash_receipt(): void
    {
        $order = $this->order();
        $admin = $this->admin();
        $seen = null;
        Event::listen(TransactionCommitted::class, function () use (&$seen, $order): void {
            // Outermost commits only; released savepoints are not visible to other requests.
            if ($seen === null && DB::transactionLevel() === 1 && $order->fresh()->payment_status === Order::PAYMENT_STATUS_PAID) {
                $seen = PaymentTransaction::where('order_id', $order->id)->value('status') ?? 'missing';
            }
        });

        app(OrderService::class)->confirmPayment($order, $admin);

        // Anything committing in between (a cancellation) would otherwise see a paid order with no money.
        $this->assertSame('succeeded', $seen);
    }

    public function test_a_deposit_arriving_after_the_hold_lapsed_is_recorded_but_not_applied(): void
    {
        $reservation = $this->reservationOf($this->customer(), ['status' => Reservation::STATUS_AWAITING_PAYMENT, 'deposit_required' => '100.00']);
        $reservation->forceFill(['hold_expires_at' => now()->subMinute()])->save();
        $invoice = $this->issuedInvoiceFor($reservation->customer, '500.00', $reservation);
        $deposit = $this->depositCheckout($reservation, '100.00');

        app(ReservationPaymentService::class)->applyVerified($deposit, 'p-1');

        $this->assertSame('succeeded', $deposit->fresh()->status);
        $this->assertSame(Reservation::STATUS_EXPIRED, $reservation->fresh()->status);
        $this->assertSame(0, PaymentAllocation::where('commercial_document_id', $invoice->id)->count());
    }

    public function test_an_invoice_payment_arriving_after_the_hold_lapsed_never_confirms_the_booking(): void
    {
        $reservation = $this->reservationOf($this->customer(), ['status' => Reservation::STATUS_AWAITING_PAYMENT]);
        $reservation->forceFill(['hold_expires_at' => now()->subMinute()])->save();
        $invoice = $this->issuedInvoiceFor($reservation->customer, '500.00', $reservation);
        $payment = $this->reservationCheckout($invoice, '500.00');

        app(ReservationInvoiceService::class)->applyVerified($payment, 'p-1');

        $this->assertSame('succeeded', $payment->fresh()->status);
        $this->assertSame(Reservation::STATUS_EXPIRED, $reservation->fresh()->status);
        $this->assertSame(0, PaymentAllocation::where('commercial_document_id', $invoice->id)->count());
    }

    public function test_a_replayed_provider_message_never_undoes_a_refund(): void
    {
        $order = $this->order(['payment_method' => Order::PAYMENT_METHOD_GATEWAY, 'payment_reference' => 'SD-REPLAY']);
        $payments = app(PaymentTransactionService::class);
        $payments->recordGatewaySuccess($order, 'p-1')->forceFill(['status' => 'refunded'])->save();

        $payments->recordGatewaySuccess($order->fresh(), 'p-1');
        $payments->recordGatewayStatus($order->fresh(), 'failed', 'p-1');

        $this->assertSame('refunded', PaymentTransaction::where('order_id', $order->id)->sole()->status);
    }

    public function test_a_number_stored_with_a_dialled_international_prefix_is_still_owned(): void
    {
        Customer::create(['name' => 'First', 'phone' => '00233241234567', 'email' => 'first@example.test', 'password' => 'password-123', 'is_active' => true])
            ->forceFill(['phone_verified_at' => now()])->save();

        $this->postJson('/api/v1/customers/register', [
            'name' => 'Second', 'phone' => '0241234567', 'email' => 'second@example.test',
            'password' => 'password-123', 'password_confirmation' => 'password-123',
        ])->assertUnprocessable()->assertJsonPath('code', 'phone_already_verified');
    }

    public function test_a_staff_member_changing_their_own_number_is_audited(): void
    {
        $staff = User::factory()->create(['phone' => '0207654321']);
        Sanctum::actingAs($staff);

        $this->postJson('/api/v1/auth/profile', ['phone' => '0209999999'])->assertOk();

        $log = AdminAuditLog::where('action', 'staff.phone_change')->sole();
        $this->assertSame([['phone' => '0207654321'], ['phone' => '0209999999']], [$log->old_values, $log->new_values]);
    }

    private function customer(): Customer
    {
        return Customer::create(['name' => 'Ama', 'phone' => '0200000777', 'email' => 'ama@example.test', 'password' => 'password-123', 'is_active' => true]);
    }

    private function admin(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->sync([Role::query()->firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Administrator', 'description' => 'All'])->id]);

        return $user;
    }

    private function order(array $overrides = []): Order
    {
        return Order::create($overrides + [
            'order_number' => 'ORD-'.Str::upper(Str::random(10)), 'order_type' => Order::TYPE_DELIVERY,
            'customer_name' => 'Ama', 'customer_phone' => '+233200000777', 'delivery_address' => 'Accra',
            'status' => Order::STATUS_PENDING, 'subtotal' => '50.00', 'delivery_fee' => '0.00', 'total' => '50.00',
            'payment_method' => Order::PAYMENT_METHOD_CASH, 'payment_status' => Order::PAYMENT_STATUS_PENDING,
        ]);
    }
}
