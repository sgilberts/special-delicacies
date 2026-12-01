<?php

namespace Tests\Feature;

use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * DEC-03 — organisation-to-order linking acceptance tests.
 */
class OrganisationOrderTest extends TestCase
{
    use RefreshDatabase;

    private MenuItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        $category = MenuCategory::create(['name' => 'Organisation Catering', 'slug' => 'organisation-catering']);
        $this->item = MenuItem::create([
            'category_id' => $category->id,
            'name' => 'Jollof Tray',
            'slug' => 'jollof-tray',
            'price' => '25.00',
            'is_available' => true,
        ]);
    }

    public function test_guest_and_personal_orders_keep_no_organisation(): void
    {
        $this->postJson('/api/v1/orders', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.organisation_id', null);

        $guest = Order::latest('id')->firstOrFail();
        $this->assertNull($guest->customer_id);
        $this->assertNull($guest->organisation_id);

        $customer = $this->customer('0244000101');
        $organisation = $this->organisation($customer, 'Personal Customer Ltd');
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/orders', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.organisation_id', null);

        $personal = Order::latest('id')->firstOrFail();
        $this->assertSame($customer->id, $personal->customer_id);
        $this->assertNull($personal->organisation_id);
        // Belonging to an organisation never converts an ordinary order.
        $this->assertTrue($organisation->memberships()->where('customer_id', $customer->id)->exists());
    }

    public function test_authorised_owner_places_an_organisation_order(): void
    {
        $owner = $this->customer('0244000102');
        $organisation = $this->organisation($owner, 'Amina Catering');
        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/orders', $this->payload(['organisation_id' => $organisation->id]))
            ->assertCreated()
            ->assertJsonPath('data.organisation_id', $organisation->id);

        $order = Order::latest('id')->firstOrFail();
        $this->assertSame($organisation->id, $order->organisation_id);
        $this->assertSame($owner->id, $order->customer_id);
        $this->assertSame('pending', $order->status);
    }

    public function test_unrelated_organisation_identifier_is_rejected(): void
    {
        $owner = $this->customer('0244000103');
        $stranger = $this->customer('0244000104');
        $organisation = $this->organisation($stranger, 'Other Business');
        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/orders', $this->payload(['organisation_id' => $organisation->id]))
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertSame(0, Order::count());
    }

    public function test_pending_and_suspended_memberships_are_rejected(): void
    {
        $owner = $this->customer('0244000105');
        $organisation = $this->organisation($owner, 'Membership Check Ltd');

        $pending = $this->customer('0244000106');
        $organisation->memberships()->create([
            'customer_id' => $pending->id,
            'role' => OrganisationMembership::ROLE_ADMINISTRATOR,
            'status' => OrganisationMembership::STATUS_PENDING,
        ]);
        Sanctum::actingAs($pending);
        $this->postJson('/api/v1/orders', $this->payload(['organisation_id' => $organisation->id]))->assertStatus(422);

        $suspended = $this->customer('0244000107');
        $organisation->memberships()->create([
            'customer_id' => $suspended->id,
            'role' => OrganisationMembership::ROLE_ADMINISTRATOR,
            'status' => OrganisationMembership::STATUS_SUSPENDED,
        ]);
        Sanctum::actingAs($suspended);
        $this->postJson('/api/v1/orders', $this->payload(['organisation_id' => $organisation->id]))->assertStatus(422);

        $this->assertSame(0, Order::count());
    }

    public function test_suspended_organisation_cannot_receive_new_orders(): void
    {
        $owner = $this->customer('0244000108');
        $organisation = $this->organisation($owner, 'Suspended Business');
        $organisation->update(['status' => Organisation::STATUS_SUSPENDED]);
        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/orders', $this->payload(['organisation_id' => $organisation->id]))->assertStatus(422);
        $this->assertSame(0, Order::count());
    }

    public function test_ordinary_member_cannot_place_an_organisation_order(): void
    {
        $owner = $this->customer('0244000109');
        $member = $this->customer('0244000110');
        $organisation = $this->organisation($owner, 'Member Restriction Ltd');
        $organisation->memberships()->create([
            'customer_id' => $member->id,
            'role' => OrganisationMembership::ROLE_MEMBER,
            'status' => OrganisationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);
        Sanctum::actingAs($member);

        $this->postJson('/api/v1/orders', $this->payload(['organisation_id' => $organisation->id]))
            ->assertStatus(422)
            ->assertJsonPath('message', 'You do not have permission to place orders for this organisation.');

        $this->assertSame(0, Order::count());
    }

    public function test_guest_cannot_place_an_organisation_order(): void
    {
        $owner = $this->customer('0244000111');
        $organisation = $this->organisation($owner, 'Guest Blocked Ltd');

        $this->postJson('/api/v1/orders', $this->payload(['organisation_id' => $organisation->id]))
            ->assertForbidden();

        $this->assertSame(0, Order::count());
    }

    public function test_organisation_order_visibility_follows_membership_permissions(): void
    {
        $owner = $this->customer('0244000112');
        $manager = $this->customer('0244000113');
        $member = $this->customer('0244000114');
        $outsider = $this->customer('0244000115');

        $organisation = $this->organisation($owner, 'Visibility Ltd');
        $organisation->memberships()->create(['customer_id' => $manager->id, 'role' => OrganisationMembership::ROLE_MANAGER, 'status' => OrganisationMembership::STATUS_ACTIVE, 'joined_at' => now()]);
        $organisation->memberships()->create(['customer_id' => $member->id, 'role' => OrganisationMembership::ROLE_MEMBER, 'status' => OrganisationMembership::STATUS_ACTIVE, 'joined_at' => now()]);
        $otherOrganisation = $this->organisation($outsider, 'Isolated Business');

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/orders', $this->payload(['organisation_id' => $organisation->id]))->assertCreated();
        $organisationOrder = Order::latest('id')->firstOrFail();

        // The owner sees the organisation order in the customer history.
        $this->getJson('/api/v1/customer/orders')->assertOk()
            ->assertJsonPath('data.0.ownership', 'organisation')
            ->assertJsonPath('data.0.organisation.name', 'Visibility Ltd');

        // A manager holds orders.view, so the organisation order is visible.
        Sanctum::actingAs($manager);
        $this->getJson('/api/v1/customer/orders')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/customer/organisations/{$organisation->id}/orders")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $organisationOrder->id);

        // An ordinary member sees only their own personal orders.
        Sanctum::actingAs($member);
        $this->getJson('/api/v1/customer/orders')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/customer/organisations/{$organisation->id}/orders")->assertForbidden();

        // Another organisation's orders are invisible, and a non-member gets no hint.
        Sanctum::actingAs($outsider);
        $this->getJson("/api/v1/customer/organisations/{$organisation->id}/orders")->assertNotFound();
        $this->getJson("/api/v1/customer/organisations/{$otherOrganisation->id}/orders")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_order_organisation_cannot_be_reassigned(): void
    {
        $this->seed(\Database\Seeders\RoleAndPermissionSeeder::class);
        $owner = $this->customer('0244000116');
        $organisation = $this->organisation($owner, 'Fixed Ownership Ltd');
        $second = $this->organisation($owner, 'Second Business Ltd');
        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/orders', $this->payload(['organisation_id' => $organisation->id]))->assertCreated();
        $order = Order::latest('id')->firstOrFail();

        $role = Role::where('slug', 'super-admin')->firstOrFail();
        $staff = User::factory()->create(['is_active' => true]);
        $staff->roles()->attach($role);
        Sanctum::actingAs($staff);

        // A status update that carries an organisation identifier is ignored:
        // no request can move an order between organisations.
        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", [
            'status' => Order::STATUS_CONFIRMED,
            'organisation_id' => $second->id,
        ])->assertOk();

        $this->assertSame($organisation->id, $order->fresh()->organisation_id);
    }

    public function test_organisation_order_tracking_and_historical_orders_are_preserved(): void
    {
        $legacy = Order::create([
            'order_number' => 'SD-LEGACY-0001',
            'order_type' => Order::TYPE_PICKUP,
            'customer_name' => 'Legacy Guest',
            'customer_phone' => '0244000117',
            'status' => Order::STATUS_COMPLETED,
            'subtotal' => '10.00',
            'delivery_fee' => '0.00',
            'total' => '10.00',
            'grand_total' => '10.00',
            'payment_method' => Order::PAYMENT_METHOD_CASH,
            'payment_status' => Order::PAYMENT_STATUS_PAID,
        ]);

        $owner = $this->customer('0244000118');
        $organisation = $this->organisation($owner, 'Tracking Ltd');
        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/orders', $this->payload(['organisation_id' => $organisation->id]))->assertCreated();
        $order = Order::latest('id')->firstOrFail();

        $this->getJson('/api/v1/orders/track/'.$order->order_number)
            ->assertOk()
            ->assertJsonPath('data.order_number', $order->order_number)
            ->assertJsonPath('data.status', 'pending');

        $this->assertNull($legacy->fresh()->organisation_id);
        $this->assertNull($legacy->fresh()->commercial_document_id);
    }

    public function test_order_can_only_link_a_commercial_document_it_owns(): void
    {
        $customer = $this->customer('0244000119');
        $other = $this->customer('0244000120');
        $organisation = $this->organisation($customer, 'Document Link Ltd');

        $ownDocument = $this->issuedDocument($customer, null);
        $foreignDocument = $this->issuedDocument($other, null);
        $organisationDocument = $this->issuedDocument($customer, $organisation->id);
        $personalDocumentOfMember = $this->issuedDocument($customer, null);

        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/orders', $this->payload(['commercial_document_id' => $foreignDocument->id]))
            ->assertStatus(422);
        $this->assertSame(0, Order::count());

        $this->postJson('/api/v1/orders', $this->payload(['commercial_document_id' => $organisationDocument->id]))
            ->assertStatus(422);
        $this->assertSame(0, Order::count());

        $this->postJson('/api/v1/orders', $this->payload(['commercial_document_id' => $ownDocument->id]))
            ->assertCreated()
            ->assertJsonPath('data.commercial_document_id', $ownDocument->id);
        $personal = Order::latest('id')->firstOrFail();
        $this->assertNull($personal->organisation_id);
        $this->assertDatabaseHas('commercial_document_histories', [
            'commercial_document_id' => $ownDocument->id,
            'action' => 'order_linked',
        ]);

        $this->postJson('/api/v1/orders', $this->payload([
            'organisation_id' => $organisation->id,
            'commercial_document_id' => $organisationDocument->id,
        ]))->assertCreated()->assertJsonPath('data.organisation_id', $organisation->id);

        $this->postJson('/api/v1/orders', $this->payload([
            'organisation_id' => $organisation->id,
            'commercial_document_id' => $personalDocumentOfMember->id,
        ]))->assertStatus(422);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            // A unique key keeps each submission a distinct order in the suite.
            'idempotency_key' => 'org-order-test-'.bin2hex(random_bytes(8)),
            'order_type' => Order::TYPE_PICKUP,
            'payment_method' => Order::PAYMENT_METHOD_CASH,
            'customer_name' => 'Ama Mensah',
            'customer_phone' => '0244000001',
            'items' => [['menu_item_id' => $this->item->id, 'quantity' => 2]],
        ], $overrides);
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

    private function organisation(Customer $owner, string $name): Organisation
    {
        $organisation = Organisation::create([
            'reference' => 'ORG-'.strtoupper(bin2hex(random_bytes(8))),
            'owner_customer_id' => $owner->id,
            'name' => $name,
            'status' => Organisation::STATUS_ACTIVE,
        ]);
        $organisation->memberships()->create([
            'customer_id' => $owner->id,
            'role' => OrganisationMembership::ROLE_OWNER,
            'status' => OrganisationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
            'approved_at' => now(),
        ]);

        return $organisation;
    }

    private function issuedDocument(Customer $customer, ?int $organisationId): CommercialDocument
    {
        static $sequence = 0;
        $sequence++;

        return CommercialDocument::create([
            'document_number' => 'INV-TEST-'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT),
            'document_type' => CommercialDocument::TYPE_INVOICE,
            'status' => CommercialDocument::STATUS_ISSUED,
            'customer_id' => $customer->id,
            'organisation_id' => $organisationId,
            'currency' => 'GHS',
            'subtotal' => '10.00',
            'total' => '10.00',
            'issue_date' => now()->toDateString(),
            'issued_at' => now(),
        ]);
    }
}
