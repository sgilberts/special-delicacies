<?php

namespace Tests\Feature;

use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StaffNotification;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\StaffNotificationService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Notification detail views, deep linking and universal deletion.
 *
 * Deleting a notification removes that record only: the order, invoice,
 * reservation or customer it describes is never modified, and one recipient can
 * never read or delete another recipient's notification.
 */
class NotificationDetailAndDeletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_a_staff_member_opens_their_notification_detail_with_record_context(): void
    {
        $staff = $this->staff('desk-one', ['orders.view', 'customers.view']);
        $customer = $this->customer('0244001001');
        $order = $this->order(['customer_id' => $customer->id]);

        $notification = $this->staffNotification($staff, [
            'category' => StaffNotification::CATEGORY_ORDER,
            'event' => 'order.placed',
            'title' => 'New order — '.$order->order_number,
            'body' => 'A new order has been placed and is awaiting confirmation.',
            'subject_type' => Order::class,
            'subject_id' => $order->id,
            'subject_reference' => $order->order_number,
            'action_path' => '/admin/orders?order='.$order->id,
            'action_label' => 'View Order',
            'customer_id' => $customer->id,
        ]);

        Sanctum::actingAs($staff);

        $response = $this->getJson('/api/v1/admin/notifications/'.$notification->id)
            ->assertOk()
            ->assertJsonPath('data.id', $notification->id)
            ->assertJsonPath('data.category_label', 'Order')
            ->assertJsonPath('data.action_label', 'View Order')
            ->assertJsonPath('data.action_path', '/admin/orders?order='.$order->id)
            ->assertJsonPath('data.subject_type', 'Order')
            ->assertJsonPath('data.status', 'Pending')
            ->assertJsonPath('data.customer.name', $customer->name)
            ->assertJsonPath('data.reference', $order->order_number);

        // Opening the detail view marks the notification read.
        $this->assertNotNull($notification->fresh()->read_at);
        $this->assertStringContainsString('New order', $response->getContent());
    }

    public function test_staff_customer_contact_details_require_the_customer_permission(): void
    {
        $staff = $this->staff('desk-no-customers', ['orders.view']);
        $customer = $this->customer('0244001002');
        $order = $this->order(['customer_id' => $customer->id]);

        $notification = $this->staffNotification($staff, [
            'category' => StaffNotification::CATEGORY_ORDER,
            'event' => 'order.placed',
            'title' => 'New order — '.$order->order_number,
            'subject_type' => Order::class,
            'subject_id' => $order->id,
            'customer_id' => $customer->id,
        ]);

        Sanctum::actingAs($staff);

        $this->getJson('/api/v1/admin/notifications/'.$notification->id)
            ->assertOk()
            ->assertJsonPath('data.customer', null)
            ->assertJsonPath('data.can_view_customer', false)
            ->assertJsonMissingPath('data.customer.phone');
    }

    public function test_a_staff_member_cannot_read_or_delete_another_staff_members_notification(): void
    {
        $owner = $this->staff('desk-owner', ['orders.view']);
        $intruder = $this->staff('desk-intruder', ['orders.view']);

        $notification = $this->staffNotification($owner, [
            'category' => StaffNotification::CATEGORY_ORDER,
            'event' => 'order.placed',
            'title' => 'New order — SD-INTRUDER',
        ]);

        Sanctum::actingAs($intruder);

        $this->getJson('/api/v1/admin/notifications/'.$notification->id)->assertNotFound();
        $this->deleteJson('/api/v1/admin/notifications/'.$notification->id)->assertNotFound();
        $this->postJson('/api/v1/admin/notifications/'.$notification->id.'/read')->assertNotFound();
        $this->postJson('/api/v1/admin/notifications/bulk-delete', ['notification_ids' => [$notification->id]])
            ->assertOk()
            ->assertJsonPath('data.deleted_ids', []);

        $this->assertDatabaseHas('staff_notifications', ['id' => $notification->id]);
    }

    public function test_deleting_a_staff_notification_never_deletes_the_business_record(): void
    {
        $staff = $this->staff('desk-delete', ['orders.view']);
        $order = $this->order();

        $notification = $this->staffNotification($staff, [
            'category' => StaffNotification::CATEGORY_ORDER,
            'event' => 'order.placed',
            'title' => 'New order — '.$order->order_number,
            'subject_type' => Order::class,
            'subject_id' => $order->id,
            'subject_reference' => $order->order_number,
        ]);

        Sanctum::actingAs($staff);

        $this->deleteJson('/api/v1/admin/notifications/'.$notification->id)
            ->assertOk()
            ->assertJsonPath('data.deleted_id', $notification->id)
            ->assertJsonPath('data.unread_count', 0);

        $this->assertDatabaseMissing('staff_notifications', ['id' => $notification->id]);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => Order::STATUS_PENDING]);
    }

    public function test_staff_bulk_deletion_by_selection_and_by_category(): void
    {
        $staff = $this->staff('desk-bulk', ['orders.view']);
        $first = $this->staffNotification($staff, ['category' => 'order', 'event' => 'order.placed', 'title' => 'Order A']);
        $second = $this->staffNotification($staff, ['category' => 'order', 'event' => 'order.placed', 'title' => 'Order B']);
        $third = $this->staffNotification($staff, ['category' => 'customer', 'event' => 'customer.registered', 'title' => 'Customer C']);

        Sanctum::actingAs($staff);

        $this->postJson('/api/v1/admin/notifications/bulk-delete', ['notification_ids' => [$first->id, $second->id]])
            ->assertOk()
            ->assertJsonPath('data.unread_count', 1);

        $this->assertDatabaseMissing('staff_notifications', ['id' => $first->id]);
        $this->assertDatabaseMissing('staff_notifications', ['id' => $second->id]);
        $this->assertDatabaseHas('staff_notifications', ['id' => $third->id]);

        // An unrestricted delete-all is refused; a named category is required.
        $this->postJson('/api/v1/admin/notifications/bulk-delete', ['delete_all' => true])->assertStatus(422);

        $this->postJson('/api/v1/admin/notifications/bulk-delete', ['delete_all' => true, 'category' => 'customer'])
            ->assertOk()
            ->assertJsonPath('data.unread_count', 0);

        $this->assertSame(0, StaffNotification::query()->where('user_id', $staff->id)->count());
    }

    public function test_the_contextual_action_label_follows_the_document_type(): void
    {
        $staff = $this->staff('desk-docs', ['commercial_documents.view']);
        $customer = $this->customer('0244001003');

        $invoice = $this->document($customer, 'INV-ACTION-1', CommercialDocument::TYPE_INVOICE);
        $quotation = $this->document($customer, 'QUO-ACTION-1', CommercialDocument::TYPE_QUOTATION);

        $invoiceNotification = $this->staffNotification($staff, [
            'category' => 'document', 'event' => 'document.issued',
            'title' => 'Invoice '.$invoice->document_number.' issued',
            'subject_type' => CommercialDocument::class, 'subject_id' => $invoice->id,
            'action_path' => '/admin/commercial-documents?document='.$invoice->id,
        ]);

        $quotationNotification = $this->staffNotification($staff, [
            'category' => 'document', 'event' => 'document.issued',
            'title' => 'Quotation '.$quotation->document_number.' issued',
            'subject_type' => CommercialDocument::class, 'subject_id' => $quotation->id,
            'action_path' => '/admin/commercial-documents?document='.$quotation->id,
        ]);

        Sanctum::actingAs($staff);

        $this->getJson('/api/v1/admin/notifications/'.$invoiceNotification->id)
            ->assertOk()
            ->assertJsonPath('data.action_label', 'View Invoice');

        $this->getJson('/api/v1/admin/notifications/'.$quotationNotification->id)
            ->assertOk()
            ->assertJsonPath('data.action_label', 'View Quotation');
    }

    public function test_staff_awareness_is_fanned_out_only_to_the_entitled_module(): void
    {
        $reservationsDesk = $this->staff('desk-reservations', ['reservations.view']);
        $ordersDesk = $this->staff('desk-orders', ['orders.view']);

        app(NotificationService::class)->dispatch([
            'category' => CustomerNotification::CATEGORY_RESERVATION,
            'event' => 'reservation.submitted',
            'title' => 'New reservation request — SD-RES-1',
            'reference' => 'SD-RES-1',
            'dedupe_key' => 'reservation.fanout.test',
            'staff' => [
                'permission' => 'reservations.view',
                'event' => 'reservation.submitted',
                'title' => 'New reservation request — SD-RES-1',
                'action_path' => '/admin/reservations?reservation=1',
                'label' => 'View Reservation',
            ],
        ]);

        $this->assertSame(1, StaffNotification::query()->where('user_id', $reservationsDesk->id)->count());
        $this->assertSame(0, StaffNotification::query()->where('user_id', $ordersDesk->id)->count());

        // The same milestone is never recorded twice for one recipient.
        app(NotificationService::class)->dispatch([
            'category' => CustomerNotification::CATEGORY_RESERVATION,
            'event' => 'reservation.submitted',
            'title' => 'New reservation request — SD-RES-1',
            'reference' => 'SD-RES-1',
            'dedupe_key' => 'reservation.fanout.test',
            'staff' => ['permission' => 'reservations.view', 'event' => 'reservation.submitted'],
        ]);

        $this->assertSame(1, StaffNotification::query()->where('user_id', $reservationsDesk->id)->count());
    }

    public function test_a_customer_opens_their_own_notification_detail_and_deletes_it(): void
    {
        $customer = $this->customer('0244001004');
        $order = $this->order(['customer_id' => $customer->id]);

        $notification = $this->customerNotification($customer, [
            'category' => 'order',
            'event' => 'order.confirmed',
            'title' => 'Order confirmed — '.$order->order_number,
            'subject_type' => Order::class,
            'subject_id' => $order->id,
            'subject_reference' => $order->order_number,
            'action_path' => '/track-order?order_number='.$order->order_number,
        ]);

        Sanctum::actingAs($customer);

        $this->getJson('/api/v1/customer/notifications/'.$notification->id)
            ->assertOk()
            ->assertJsonPath('data.action_label', 'View Order')
            ->assertJsonPath('data.action_path', '/track-order?order_number='.$order->order_number)
            ->assertJsonPath('data.category_label', 'Order');

        $this->assertNotNull($notification->fresh()->read_at);

        $this->deleteJson('/api/v1/customer/notifications/'.$notification->id)
            ->assertOk()
            ->assertJsonPath('data.unread_count', 0);

        $this->assertDatabaseMissing('customer_notifications', ['id' => $notification->id]);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'order_number' => $order->order_number]);
    }

    public function test_a_customer_cannot_touch_another_customers_notification(): void
    {
        $owner = $this->customer('0244001005');
        $stranger = $this->customer('0244001006');

        $notification = $this->customerNotification($owner, [
            'category' => 'order', 'event' => 'order.confirmed', 'title' => 'Order confirmed — SD-OWNED',
        ]);

        Sanctum::actingAs($stranger);

        $this->getJson('/api/v1/customer/notifications/'.$notification->id)->assertNotFound();
        $this->deleteJson('/api/v1/customer/notifications/'.$notification->id)->assertNotFound();
        $this->postJson('/api/v1/customer/notifications/bulk-delete', ['notification_ids' => [$notification->id]])
            ->assertOk()
            ->assertJsonPath('data.deleted_ids', []);

        $this->assertDatabaseHas('customer_notifications', ['id' => $notification->id]);
    }

    public function test_customer_bulk_deletion_keeps_the_unread_count_accurate(): void
    {
        $customer = $this->customer('0244001007');
        $first = $this->customerNotification($customer, ['category' => 'order', 'event' => 'order.confirmed', 'title' => 'One']);
        $second = $this->customerNotification($customer, ['category' => 'payment', 'event' => 'payment.received', 'title' => 'Two']);

        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/customer/notifications/bulk-delete', ['notification_ids' => [$first->id, $second->id]])
            ->assertOk()
            ->assertJsonPath('data.unread_count', 0);

        $this->getJson('/api/v1/customer/notifications')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 0)
            ->assertJsonCount(0, 'data.notifications');
    }

    public function test_staff_notification_centre_is_scoped_to_the_signed_in_recipient(): void
    {
        $staff = $this->staff('desk-list', ['orders.view']);
        $other = $this->staff('desk-other', ['orders.view']);

        $this->staffNotification($staff, ['category' => 'order', 'event' => 'order.placed', 'title' => 'Mine']);
        $this->staffNotification($other, ['category' => 'order', 'event' => 'order.placed', 'title' => 'Theirs']);

        Sanctum::actingAs($staff);

        $this->getJson('/api/v1/admin/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data.notifications')
            ->assertJsonPath('data.notifications.0.title', 'Mine')
            ->assertJsonPath('data.unread_count', 1);

        $this->postJson('/api/v1/admin/notifications/read-all')->assertOk();
        $this->assertSame(0, StaffNotification::query()->where('user_id', $staff->id)->whereNull('read_at')->count());
        $this->assertSame(1, StaffNotification::query()->where('user_id', $other->id)->whereNull('read_at')->count());
    }

    private function staff(string $slug, array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => ucfirst($slug), 'slug' => $slug]);

        foreach ($permissions as $permission) {
            $role->permissions()->attach(Permission::where('slug', $permission)->firstOrFail());
        }

        $user->roles()->attach($role);

        return $user;
    }

    private function customer(string $phone): Customer
    {
        return Customer::create([
            'name' => 'Customer '.$phone,
            'phone' => $phone,
            'email' => $phone.'@example.test',
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ]);
    }

    private function order(array $overrides = []): Order
    {
        static $sequence = 0;
        $sequence++;

        return Order::create(array_merge([
            'order_number' => 'SD-20261204-NOT'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT),
            'order_type' => Order::TYPE_PICKUP,
            'customer_name' => 'Test Guest',
            'customer_phone' => '0244001999',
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

    private function document(Customer $customer, string $number, string $type): CommercialDocument
    {
        return CommercialDocument::create([
            'document_number' => $number,
            'document_type' => $type,
            'status' => CommercialDocument::STATUS_ISSUED,
            'customer_id' => $customer->id,
            'currency' => 'GHS',
            'subtotal' => '100.00',
            'discount_amount' => '0.00',
            'tax_amount' => '0.00',
            'total' => '100.00',
            'issue_date' => today(),
            'issued_at' => now(),
        ]);
    }

    private function staffNotification(User $user, array $attributes): StaffNotification
    {
        static $sequence = 0;
        $sequence++;

        return StaffNotification::create(array_merge([
            'user_id' => $user->id,
            'category' => 'order',
            'event' => 'order.placed',
            'title' => 'Notification '.$sequence,
            'dedupe_key' => 'test.staff.'.$sequence.'.'.$user->id,
        ], $attributes));
    }

    private function customerNotification(Customer $customer, array $attributes): CustomerNotification
    {
        static $sequence = 0;
        $sequence++;

        return CustomerNotification::create(array_merge([
            'customer_id' => $customer->id,
            'recipient_type' => CustomerNotification::RECIPIENT_CUSTOMER,
            'category' => 'order',
            'event' => 'order.confirmed',
            'title' => 'Notification '.$sequence,
            'dedupe_key' => 'test.customer.'.$sequence.'.'.$customer->id,
        ], $attributes));
    }
}
