<?php

namespace Tests\Feature;

use App\Events\CustomerAccountUpdated;
use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\PaymentTransaction;
use App\Services\CustomerAccountBroadcaster;
use App\Services\CustomerInvoicePaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Feature\Concerns\CreatesReservationFixtures;
use Tests\TestCase;

/**
 * The customer account real-time layer: one private channel per customer, a
 * payload that names only the dataset that changed, announcements made after a
 * successful commit, and strict separation from the staff channels.
 */
class CustomerAccountRealtimeTest extends TestCase
{
    use RefreshDatabase, CreatesReservationFixtures;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = $this->customer('0206000202');
    }

    // ------------------------------------------------------------------
    // Private channel authorization
    // ------------------------------------------------------------------

    public function test_a_customer_may_authorise_only_their_own_account_channel(): void
    {
        $this->assertTrue($this->resolveAccountChannel($this->customer, $this->customer->id));
        $this->assertFalse($this->resolveAccountChannel($this->customer, $this->customer->id + 1000));
    }

    public function test_a_staff_member_can_never_authorise_a_customer_account_channel(): void
    {
        $staff = $this->staffWith(['financials.view']);

        $this->assertFalse($this->resolveAccountChannel($staff, $this->customer->id));
    }

    public function test_an_inactive_customer_can_never_subscribe(): void
    {
        $this->customer->forceFill(['is_active' => false])->save();

        $this->assertFalse($this->resolveAccountChannel($this->customer->fresh(), $this->customer->id));
    }

    public function test_an_unauthenticated_request_cannot_authorise_a_customer_account_channel(): void
    {
        $this->postJson('/api/v1/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-customer.account.'.$this->customer->id,
        ])->assertUnauthorized();
    }

    // ------------------------------------------------------------------
    // Event shape
    // ------------------------------------------------------------------

    public function test_the_signal_carries_only_a_resource_name_and_record_id(): void
    {
        $event = new CustomerAccountUpdated($this->customer->id, 'invoices', 42);

        $this->assertSame('account.updated', $event->broadcastAs());
        $this->assertSame('private-customer.account.'.$this->customer->id, $event->broadcastOn()[0]->name);
        $this->assertSame(['resource' => 'invoices', 'id' => 42], $event->broadcastWith());
    }

    // ------------------------------------------------------------------
    // Announcements
    // ------------------------------------------------------------------

    public function test_a_verified_invoice_payment_announces_the_invoice_and_payment_history(): void
    {
        Event::fake([CustomerAccountUpdated::class]);
        $invoice = $this->invoice('1000.00');
        $transaction = $this->pendingPayment($invoice, '400.00');

        app(CustomerInvoicePaymentService::class)->applyVerified($transaction, 'provider-ref');

        Event::assertDispatched(CustomerAccountUpdated::class, fn (CustomerAccountUpdated $event) => $event->resource === 'invoices' && $event->recordId === $invoice->id);
        Event::assertDispatched(CustomerAccountUpdated::class, fn (CustomerAccountUpdated $event) => $event->resource === 'payments');
    }

    public function test_a_cash_request_announces_the_customer_invoice(): void
    {
        Event::fake([CustomerAccountUpdated::class]);
        $invoice = $this->invoice('1000.00');

        app(CustomerInvoicePaymentService::class)->requestCash($this->customer, $invoice, '200.00', Request::create('/', 'POST'));

        Event::assertDispatched(CustomerAccountUpdated::class, fn (CustomerAccountUpdated $event) => $event->resource === 'invoices' && $event->recordId === $invoice->id);
    }

    public function test_a_profile_update_announces_the_profile(): void
    {
        Event::fake([CustomerAccountUpdated::class]);
        Sanctum::actingAs($this->customer);

        $this->patchJson('/api/v1/customer/profile', ['name' => 'Renamed Customer'])->assertOk();

        Event::assertDispatched(CustomerAccountUpdated::class, fn (CustomerAccountUpdated $event) => $event->resource === 'profile');
    }

    public function test_an_address_change_announces_the_address_book(): void
    {
        Event::fake([CustomerAccountUpdated::class]);
        Sanctum::actingAs($this->customer);

        $this->postJson('/api/v1/customer/addresses', [
            'label' => 'Home',
            'contact_name' => 'Ama Mensah',
            'contact_phone' => '+233244000111',
            'address_line' => 'House 14, Agostino Neto Rd',
            'city' => 'Accra',
        ])->assertCreated();

        Event::assertDispatched(CustomerAccountUpdated::class, fn (CustomerAccountUpdated $event) => $event->resource === 'addresses');
    }

    public function test_the_signal_is_never_sent_before_the_transaction_commits(): void
    {
        $fired = 0;
        Event::listen(CustomerAccountUpdated::class, function () use (&$fired): void {
            $fired++;
        });

        try {
            DB::transaction(function (): void {
                app(CustomerAccountBroadcaster::class)->updated($this->customer, 'profile');
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
            // Expected: the unit of work is rolled back.
        }

        $this->assertSame(0, $fired);

        app(CustomerAccountBroadcaster::class)->updated($this->customer, 'profile');
        $this->assertSame(1, $fired);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Resolve the registered channel callback directly, independently of the
     * configured broadcaster driver (the test suite runs with the null driver).
     *
     * @param  \App\Models\Customer|\App\Models\User  $user
     */
    private function resolveAccountChannel($user, int $customerId): bool
    {
        $broadcaster = app(\Illuminate\Broadcasting\BroadcastManager::class)->connection();
        $reflection = new \ReflectionObject($broadcaster);
        $property = $reflection->getProperty('channels');
        $property->setAccessible(true);
        $channels = $property->getValue($broadcaster);

        $callback = $channels['customer.account.{customerId}'] ?? null;

        return $callback ? (bool) $callback($user, $customerId) : false;
    }

    private function customer(string $phone): Customer
    {
        $customer = Customer::create([
            'name' => 'Realtime Customer '.$phone,
            'phone' => $phone,
            'email' => $phone.'@example.test',
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ]);
        $customer->forceFill(['email_verified_at' => now(), 'phone_verified_at' => now()])->save();

        return $customer;
    }

    private function invoice(string $total): CommercialDocument
    {
        return CommercialDocument::create([
            'document_number' => 'INV-'.Str::upper(Str::random(10)),
            'document_type' => CommercialDocument::TYPE_INVOICE,
            'status' => CommercialDocument::STATUS_ISSUED,
            'customer_id' => $this->customer->id,
            'issue_date' => now()->toDateString(),
            'issued_at' => now(),
            'currency' => 'GHS',
            'subtotal' => $total,
            'total' => $total,
        ]);
    }

    private function pendingPayment(CommercialDocument $invoice, string $amount): PaymentTransaction
    {
        return PaymentTransaction::create([
            'order_id' => null,
            'reservation_id' => null,
            'commercial_document_id' => $invoice->id,
            'customer_id' => $this->customer->id,
            'organisation_id' => null,
            'payment_purpose' => CustomerInvoicePaymentService::PURPOSE,
            'transaction_reference' => 'INVPAY-TEST-'.Str::upper(Str::random(8)),
            'provider' => 'paystack',
            'payment_method' => 'gateway',
            'amount' => $amount,
            'currency' => 'GHS',
            'status' => 'pending',
            'reporting_date' => now()->toDateString(),
        ]);
    }
}
