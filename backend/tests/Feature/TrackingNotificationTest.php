<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\NotificationPreference;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\ProductionJob;
use App\Models\Role;
use App\Models\User;
use App\Services\LifecycleNotifier;
use App\Services\NotificationService;
use App\Services\OrderService;
use App\Services\PaymentTransactionService;
use App\Services\ProductionWorkflowService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 18 — unified tracking timeline, notification centre and communication
 * history. The tracking layer is presentation only: every event is derived from
 * an authoritative record and never mutates it.
 */
class TrackingNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_public_order_tracking_returns_the_timeline_and_next_step(): void
    {
        $order = $this->order(['status' => Order::STATUS_CONFIRMED]);
        OrderStatusHistory::create([
            'order_id' => $order->id,
            'previous_status' => Order::STATUS_PENDING,
            'new_status' => Order::STATUS_CONFIRMED,
            'changed_by' => null,
            'note' => null,
        ]);

        $response = $this->getJson('/api/v1/orders/track/'.$order->order_number);
        $response->assertOk()
            ->assertJsonPath('data.timeline.0.label', 'Order received')
            ->assertJsonPath('data.timeline.1.label', 'Order confirmed')
            ->assertJsonPath('data.next_step', 'Your order is confirmed and waiting for the kitchen.');

        // The public payload never exposes internal identifiers or contact data.
        $response->assertJsonMissingPath('data.customer_id');
        $this->assertStringNotContainsString('Test Guest', $response->getContent());
    }

    public function test_order_status_change_records_a_notification_for_the_linked_customer(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::where('slug', 'super-admin')->firstOrFail());

        $customer = $this->customer('0244000901');
        $order = $this->order(['status' => Order::STATUS_PENDING, 'customer_id' => $customer->id]);

        app(OrderService::class)->updateStatus($order, Order::STATUS_CONFIRMED, $admin);

        $notification = CustomerNotification::query()->where('customer_id', $customer->id)->firstOrFail();
        $this->assertSame('order', $notification->category);
        $this->assertSame('order.confirmed', $notification->event);
        $this->assertSame($order->order_number, $notification->subject_reference);
        $this->assertNull($notification->read_at);
        $this->assertDatabaseHas('notification_deliveries', [
            'customer_notification_id' => $notification->id,
            'channel' => 'in_app',
            'status' => 'sent',
        ]);

        // The same milestone is never recorded twice.
        app(LifecycleNotifier::class)->orderStatusChanged($order->fresh(), Order::STATUS_PENDING);
        $this->assertSame(1, CustomerNotification::query()->where('customer_id', $customer->id)->count());
    }

    public function test_guest_order_notification_is_recorded_without_an_account_inbox_entry(): void
    {
        $order = $this->order(['status' => Order::STATUS_PENDING]);

        $order->update(['status' => Order::STATUS_CONFIRMED]);
        app(LifecycleNotifier::class)->orderStatusChanged($order->fresh(), Order::STATUS_PENDING);

        $notification = CustomerNotification::query()->firstOrFail();
        $this->assertNull($notification->customer_id);
        $this->assertSame(CustomerNotification::RECIPIENT_GUEST, $notification->recipient_type);
        $this->assertSame('guest@example.test', $notification->recipient_email);
    }

    public function test_customer_notification_centre_lists_unread_and_marks_them_read(): void
    {
        $customer = $this->customer('0244000902');
        $other = $this->customer('0244000903');
        $this->notify($customer, 'order.confirmed', 'Order confirmed — SD-1');
        $this->notify($customer, 'order.ready', 'Order ready — SD-1');
        $this->notify($other, 'order.confirmed', 'Order confirmed — SD-2');

        Sanctum::actingAs($customer);

        $this->getJson('/api/v1/customer/notifications')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 2)
            ->assertJsonCount(2, 'data.notifications');

        $first = CustomerNotification::query()->where('customer_id', $customer->id)->firstOrFail();
        $this->postJson('/api/v1/customer/notifications/'.$first->id.'/read')
            ->assertOk()
            ->assertJsonPath('data.id', $first->id);
        $this->assertNotNull($first->fresh()->read_at);

        $this->postJson('/api/v1/customer/notifications/read-all')->assertOk();
        $this->assertSame(0, CustomerNotification::query()->where('customer_id', $customer->id)->whereNull('read_at')->count());

        // Another customer's notification is invisible.
        $foreign = CustomerNotification::query()->where('customer_id', $other->id)->firstOrFail();
        $this->postJson('/api/v1/customer/notifications/'.$foreign->id.'/read')->assertNotFound();
    }

    public function test_notification_preferences_are_saved_per_customer(): void
    {
        $customer = $this->customer('0244000904');
        Sanctum::actingAs($customer);

        $this->getJson('/api/v1/customer/notifications/preferences')
            ->assertOk()
            ->assertJsonPath('data.email_enabled', true)
            ->assertJsonPath('data.sms_enabled', true);

        $this->patchJson('/api/v1/customer/notifications/preferences', ['email_enabled' => false, 'sms_enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.email_enabled', false);

        $this->assertFalse(NotificationPreference::forCustomer($customer->id)->email_enabled);
    }

    public function test_organisation_notifications_are_visible_only_to_its_representatives(): void
    {
        $owner = $this->customer('0244000905', verified: true);
        $stranger = $this->customer('0244000906', verified: true);

        $organisation = Organisation::create([
            'reference' => 'ORG-TEST-01',
            'owner_customer_id' => $owner->id,
            'name' => 'Tracking Ltd',
            'type' => Organisation::TYPE_CORPORATE,
            'status' => Organisation::STATUS_ACTIVE,
        ]);
        OrganisationMembership::create([
            'organisation_id' => $organisation->id,
            'customer_id' => $owner->id,
            'role' => OrganisationMembership::ROLE_OWNER,
            'status' => OrganisationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        app(NotificationService::class)->dispatch([
            'category' => CustomerNotification::CATEGORY_CORPORATE,
            'event' => 'corporate.approved',
            'title' => 'Weekly order approved — COR-1',
            'organisation_id' => $organisation->id,
            'notify_organisation' => true,
            'dedupe_key' => 'corporate.test.approved',
        ]);

        $this->assertSame(1, CustomerNotification::query()->where('customer_id', $owner->id)->count());

        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/customer/organisations/'.$organisation->id.'/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data.notifications');

        Sanctum::actingAs($stranger);
        $this->getJson('/api/v1/customer/organisations/'.$organisation->id.'/notifications')->assertNotFound();
    }

    public function test_a_received_payment_records_a_receipt_notification(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::where('slug', 'super-admin')->firstOrFail());

        $customer = $this->customer('0244000907');
        $order = $this->order(['status' => Order::STATUS_CONFIRMED, 'customer_id' => $customer->id]);

        $transaction = app(PaymentTransactionService::class)->confirmCash($order, $admin);

        $notification = CustomerNotification::query()
            ->where('customer_id', $customer->id)
            ->where('category', CustomerNotification::CATEGORY_PAYMENT)
            ->firstOrFail();

        $this->assertSame('payment.received', $notification->event);
        $this->assertSame($order->order_number, $notification->subject_reference);
        $this->assertStringContainsString('GHS 20.00', (string) $notification->body);

        // A replay never records a second receipt message.
        app(LifecycleNotifier::class)->paymentReceived($transaction);
        $this->assertSame(1, CustomerNotification::query()
            ->where('category', CustomerNotification::CATEGORY_PAYMENT)->count());
    }

    public function test_a_kitchen_stage_records_a_production_notification(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $staff = User::factory()->create();
        $staff->roles()->attach(Role::where('slug', 'super-admin')->firstOrFail());

        $customer = $this->customer('0244000908');
        $order = $this->order(['status' => Order::STATUS_CONFIRMED, 'customer_id' => $customer->id]);

        $job = ProductionJob::create([
            'reference' => 'PRD-TEST-0001',
            'source_type' => ProductionJob::SOURCE_ORDER,
            'source_id' => $order->id,
            'source_order_id' => $order->id,
            'source_reference' => $order->order_number,
            'fulfilment_method' => ProductionJob::FULFILMENT_PICKUP,
            'status' => ProductionJob::STATUS_QUEUED,
            'customer_label' => $customer->name,
        ]);

        app(ProductionWorkflowService::class)->transition($staff, $job, ProductionJob::STATUS_ACCEPTED);

        $notification = CustomerNotification::query()
            ->where('category', CustomerNotification::CATEGORY_PRODUCTION)
            ->firstOrFail();
        $this->assertSame('production.accepted', $notification->event);
        $this->assertSame($customer->id, $notification->customer_id);
        $this->assertSame($job->reference, $notification->subject_reference);

        // The same kitchen stage is never recorded twice.
        app(LifecycleNotifier::class)->productionStageChanged($job->fresh());
        $this->assertSame(1, CustomerNotification::query()
            ->where('category', CustomerNotification::CATEGORY_PRODUCTION)->count());
    }

    private function notify(Customer $customer, string $event, string $title): CustomerNotification
    {
        $created = app(NotificationService::class)->dispatch([
            'category' => CustomerNotification::CATEGORY_ORDER,
            'event' => $event,
            'title' => $title,
            'customer_id' => $customer->id,
            'dedupe_key' => 'test.'.$event.'.'.$customer->id,
        ]);

        return $created[0];
    }

    private function customer(string $phone, bool $verified = false): Customer
    {
        $customer = Customer::create([
            'name' => 'Customer '.$phone,
            'phone' => $phone,
            'email' => $phone.'@example.test',
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ]);

        // Verification timestamps are not fillable: only the verification flow writes them.
        if ($verified) {
            $customer->forceFill(['email_verified_at' => now(), 'phone_verified_at' => now()])->save();
        }

        return $customer;
    }

    private function order(array $overrides = []): Order
    {
        static $sequence = 0;
        $sequence++;

        return Order::create(array_merge([
            'order_number' => 'SD-20261201-TEST'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT),
            'order_type' => Order::TYPE_PICKUP,
            'customer_name' => 'Test Guest',
            'customer_phone' => '0244000999',
            'customer_email' => 'guest@example.test',
            'status' => Order::STATUS_PENDING,
            'subtotal' => '20.00',
            'delivery_fee' => '0.00',
            'total' => '20.00',
            'grand_total' => '20.00',
            'payment_method' => Order::PAYMENT_METHOD_CASH,
            'payment_status' => Order::PAYMENT_STATUS_PENDING,
        ], $overrides));
    }
}
