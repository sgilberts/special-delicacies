<?php

namespace Tests\Feature;

use App\Models\CorporateMealOrder;
use App\Models\Order;
use App\Models\OrganisationMembership;
use App\Models\PaymentTransaction;
use App\Services\PaymentAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesCorporateFixtures;
use Tests\TestCase;

/** Phase 13 — corporate weekly meal ordering, approval, invoicing and isolation. */
class CorporateMealOrderTest extends TestCase
{
    use RefreshDatabase, CreatesCorporateFixtures;

    /** @return array<string, mixed> */
    private function bootstrap(array $organisationOverrides = []): array
    {
        $staff = $this->corporateStaff([
            'weekly_menus.view', 'weekly_menus.manage',
            'corporate_orders.view', 'corporate_orders.manage',
        ]);
        $owner = $this->corporateCustomer('0244'.str_pad((string) random_int(0, 9999999), 7, '0'));
        $organisation = $this->corporateOrganisation($owner, 'Corporate Client Ltd', OrganisationMembership::ROLE_OWNER, $organisationOverrides);

        $jollof = $this->corporateMenuItem('Jollof Rice', '25.00');
        $salad = $this->corporateMenuItem('Garden Salad', '10.00');
        $menu = $this->publishedMenu($staff, [
            ['menu_item_id' => $jollof->id, 'unit_price' => '25.00', 'available_days' => [1, 2, 3, 4, 5]],
            ['menu_item_id' => $salad->id, 'unit_price' => '10.00', 'available_days' => [1]],
        ]);

        return [
            'staff' => $staff,
            'owner' => $owner,
            'organisation' => $organisation,
            'menu' => $menu->fresh('items'),
            'jollof' => $menu->fresh('items')->items->firstWhere('name', 'Jollof Rice'),
            'salad' => $menu->fresh('items')->items->firstWhere('name', 'Garden Salad'),
            'zone' => $this->corporateZone('20.00'),
            'monday' => $this->nextMonday(),
        ];
    }

    private function day(string $date, array $items, array $overrides = []): array
    {
        return array_merge(['service_date' => $date, 'items' => $items], $overrides);
    }

    private function payload(array $fixture, array $days, array $overrides = []): array
    {
        return array_merge([
            'weekly_menu_id' => $fixture['menu']->id,
            'fulfilment_method' => 'collection',
            'contact_name' => 'Ama Mensah',
            'contact_phone' => '0244000111',
            'contact_email' => 'ama@example.test',
            'days' => $days,
        ], $overrides);
    }

    public function test_a_direct_order_creates_an_ordinary_order_with_server_side_totals(): void
    {
        $f = $this->bootstrap();
        Sanctum::actingAs($f['owner']);

        $response = $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders", $this->payload($f, [
            $this->day($f['monday']->toDateString(), [
                // A client-supplied price is ignored: only the weekly menu price counts.
                ['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 10, 'unit_price' => '1.00'],
            ]),
        ]))->assertCreated();

        $response->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.subtotal', '250.00')
            ->assertJsonPath('data.delivery_fee', '0.00')
            ->assertJsonPath('data.total', '250.00')
            ->assertJsonPath('data.order.status', 'pending');

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('order_items', ['item_name' => 'Jollof Rice', 'unit_price' => '25.00', 'quantity' => 10, 'line_total' => '250.00']);
        $this->assertDatabaseHas('corporate_meal_order_items', ['item_name' => 'Jollof Rice', 'unit_price' => '25.00', 'quantity' => 10, 'recipient_name' => null]);

        $corporate = CorporateMealOrder::firstOrFail();
        $this->assertNotNull($corporate->order_id);
        $this->assertSame('approved', $corporate->status);
        $this->assertDatabaseHas('corporate_meal_order_events', ['action' => 'submitted']);
        $this->assertDatabaseHas('corporate_meal_order_events', ['action' => 'auto_approved']);
    }

    public function test_a_multi_day_delivery_order_uses_the_existing_zone_fee_per_delivered_date(): void
    {
        $f = $this->bootstrap();
        Sanctum::actingAs($f['owner']);

        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders", $this->payload($f, [
            $this->day($f['monday']->toDateString(), [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 5]], [
                'fulfilment_method' => 'delivery', 'delivery_zone_id' => $f['zone']->id, 'delivery_address' => '12 Liberation Road',
            ]),
            $this->day($f['monday']->copy()->addDay()->toDateString(), [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 5]], [
                'fulfilment_method' => 'delivery', 'delivery_zone_id' => $f['zone']->id, 'delivery_address' => '12 Liberation Road',
            ]),
        ], ['fulfilment_method' => 'delivery', 'delivery_zone_id' => $f['zone']->id, 'delivery_address' => '12 Liberation Road']))
            ->assertCreated()
            ->assertJsonPath('data.subtotal', '250.00')
            ->assertJsonPath('data.delivery_fee', '40.00')
            ->assertJsonPath('data.total', '290.00')
            ->assertJsonCount(2, 'data.days');

        $order = Order::firstOrFail();
        $this->assertSame(Order::TYPE_DELIVERY, $order->order_type);
        $this->assertSame('40.00', (string) $order->delivery_fee);
        $this->assertSame('290.00', (string) $order->total);
    }

    public function test_a_service_date_outside_the_published_week_is_rejected(): void
    {
        $f = $this->bootstrap();
        Sanctum::actingAs($f['owner']);

        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders", $this->payload($f, [
            $this->day($f['monday']->copy()->addDays(8)->toDateString(), [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 1]]),
        ]))->assertStatus(409);

        $this->assertDatabaseCount('corporate_meal_orders', 0);
    }

    public function test_a_meal_not_served_on_the_requested_day_is_rejected(): void
    {
        $f = $this->bootstrap();
        Sanctum::actingAs($f['owner']);

        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders", $this->payload($f, [
            $this->day($f['monday']->copy()->addDay()->toDateString(), [['weekly_menu_item_id' => $f['salad']->id, 'quantity' => 2]]),
        ]))->assertStatus(409);
    }

    public function test_duplicate_submissions_are_idempotent(): void
    {
        $f = $this->bootstrap();
        Sanctum::actingAs($f['owner']);
        $payload = $this->payload($f, [
            $this->day($f['monday']->toDateString(), [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 3]]),
        ], ['idempotency_key' => 'corp-submit-0001']);

        $first = $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders", $payload)->assertCreated();
        $second = $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders", $payload)->assertCreated();

        $this->assertSame($first->json('data.reference'), $second->json('data.reference'));
        $this->assertDatabaseCount('corporate_meal_orders', 1);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_organisation_scoping_blocks_members_and_strangers(): void
    {
        $f = $this->bootstrap();
        $member = $this->corporateCustomer('0244000201');
        $this->addMember($f['organisation'], $member, OrganisationMembership::ROLE_MEMBER);
        $stranger = $this->corporateCustomer('0244000202');

        $payload = $this->payload($f, [
            $this->day($f['monday']->toDateString(), [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 1]]),
        ]);

        Sanctum::actingAs($member);
        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders", $payload)->assertForbidden();

        Sanctum::actingAs($stranger);
        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders", $payload)->assertNotFound();
        $this->getJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders")->assertNotFound();
    }

    public function test_an_order_requiring_approval_needs_a_different_authorised_approver(): void
    {
        $f = $this->bootstrap(['requires_order_approval' => true]);
        $approver = $this->corporateCustomer('0244000301');
        $this->addMember($f['organisation'], $approver, OrganisationMembership::ROLE_ADMINISTRATOR);

        Sanctum::actingAs($f['owner']);
        $response = $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders", $this->payload($f, [
            $this->day($f['monday']->toDateString(), [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 4]]),
        ]))->assertCreated()->assertJsonPath('data.status', 'pending_approval');

        $reference = $response->json('data.reference');
        $this->assertNull(CorporateMealOrder::firstOrFail()->order_id);
        $this->assertDatabaseCount('orders', 0);

        // The submitter cannot approve their own order.
        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$reference}/approve")->assertStatus(409);

        Sanctum::actingAs($approver);
        $this->getJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$reference}")
            ->assertOk()
            ->assertJsonPath('data.abilities.approve', true);

        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$reference}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.order.status', 'pending');

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('corporate_meal_order_events', ['action' => 'approved']);
    }

    public function test_a_manager_cannot_approve_and_rejection_records_the_reason(): void
    {
        $f = $this->bootstrap(['requires_order_approval' => true]);
        $manager = $this->corporateCustomer('0244000401');
        $this->addMember($f['organisation'], $manager, OrganisationMembership::ROLE_MANAGER);
        $approver = $this->corporateCustomer('0244000402');
        $this->addMember($f['organisation'], $approver, OrganisationMembership::ROLE_ADMINISTRATOR);

        Sanctum::actingAs($f['owner']);
        $reference = $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders", $this->payload($f, [
            $this->day($f['monday']->toDateString(), [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 2]]),
        ]))->assertCreated()->json('data.reference');

        Sanctum::actingAs($manager);
        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$reference}/approve")->assertForbidden();

        Sanctum::actingAs($approver);
        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$reference}/reject", ['reason' => 'Budget not approved this week'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejection_reason', 'Budget not approved this week');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('corporate_meal_order_events', ['action' => 'rejected']);
    }

    public function test_corporate_orders_are_isolated_between_organisations(): void
    {
        $f = $this->bootstrap();
        Sanctum::actingAs($f['owner']);
        $reference = $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders", $this->payload($f, [
            $this->day($f['monday']->toDateString(), [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 2]]),
        ]))->assertCreated()->json('data.reference');

        $otherOwner = $this->corporateCustomer('0244000501');
        $other = $this->corporateOrganisation($otherOwner, 'Other Corporate Ltd');
        Sanctum::actingAs($otherOwner);

        $this->getJson("/api/v1/customer/organisations/{$other->id}/corporate-orders/{$reference}")->assertNotFound();
        $this->getJson("/api/v1/customer/organisations/{$other->id}/corporate-orders")->assertJsonCount(0, 'data');
    }

    public function test_internal_notes_stay_in_the_staff_workspace(): void
    {
        $f = $this->bootstrap();
        Sanctum::actingAs($f['owner']);
        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders", $this->payload($f, [
            $this->day($f['monday']->toDateString(), [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 2]]),
        ]))->assertCreated();

        $corporate = CorporateMealOrder::firstOrFail();

        $this->actingAs($f['staff'], 'sanctum')->patchJson("/api/v1/admin/corporate-orders/{$corporate->id}/internal", [
            'internal_notes' => 'Use the rear entrance for delivery.',
        ])->assertOk()->assertJsonPath('data.internal_notes', 'Use the rear entrance for delivery.');

        Sanctum::actingAs($f['owner']);
        $customer = $this->getJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$corporate->reference}")->assertOk();
        $this->assertArrayNotHasKey('internal_notes', $customer->json('data'));
        $this->assertStringNotContainsString('rear entrance', json_encode($customer->json('data')));

        $kitchen = $this->corporateStaff(['corporate_orders.view']);
        $this->actingAs($kitchen, 'sanctum')->getJson('/api/v1/admin/corporate-orders')->assertOk();
        $this->actingAs($kitchen, 'sanctum')->patchJson("/api/v1/admin/corporate-orders/{$corporate->id}/internal", [
            'internal_notes' => 'Not allowed.',
        ])->assertForbidden();
    }

    public function test_the_invoice_and_verified_allocations_drive_the_outstanding_balance(): void
    {
        $f = $this->bootstrap();
        Sanctum::actingAs($f['owner']);
        $reference = $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders", $this->payload($f, [
            $this->day($f['monday']->toDateString(), [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 10]]),
        ]))->assertCreated()->json('data.reference');

        $corporate = CorporateMealOrder::firstOrFail();

        $this->actingAs($f['staff'], 'sanctum')->postJson("/api/v1/admin/corporate-orders/{$corporate->id}/invoice")
            ->assertCreated()
            ->assertJsonPath('invoice.total', '250.00');

        $invoice = $corporate->fresh()->invoice;
        $this->assertNotNull($invoice);
        $this->assertSame('issued', $invoice->status);
        $this->assertSame('250.00', (string) $invoice->total);

        Sanctum::actingAs($f['owner']);
        $customer = $this->getJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$reference}")->assertOk();
        $this->assertSame('250.00', $customer->json('data.financials.outstanding_balance'));
        $this->assertSame('unpaid', $customer->json('data.financials.payment_state'));

        $allocations = app(PaymentAllocationService::class);
        $first = $this->organisationPayment($f['organisation']->id, '100.00', 'CORP-PAY-0001');
        $allocations->allocate($first->id, [['commercial_document_id' => $invoice->id, 'amount' => '100.00']], 'ALLOC-CORP-0001', $f['staff']);

        $partial = $this->getJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$reference}")->assertOk();
        $this->assertSame('150.00', $partial->json('data.financials.outstanding_balance'));
        $this->assertSame('partially_paid', $partial->json('data.financials.payment_state'));

        $second = $this->organisationPayment($f['organisation']->id, '150.00', 'CORP-PAY-0002');
        $allocations->allocate($second->id, [['commercial_document_id' => $invoice->id, 'amount' => '150.00']], 'ALLOC-CORP-0002', $f['staff']);

        $settled = $this->getJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$reference}")->assertOk();
        $this->assertSame('0.00', $settled->json('data.financials.outstanding_balance'));
        $this->assertSame('fully_paid', $settled->json('data.financials.payment_state'));

        $this->actingAs($f['staff'], 'sanctum')->postJson("/api/v1/admin/corporate-orders/{$corporate->id}/sync-payment")->assertOk();
        $this->assertSame(Order::PAYMENT_STATUS_PAID, $corporate->fresh()->order->payment_status);
    }

    public function test_cancellation_is_allowed_before_payment_only(): void
    {
        $f = $this->bootstrap();
        Sanctum::actingAs($f['owner']);
        $reference = $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders", $this->payload($f, [
            $this->day($f['monday']->toDateString(), [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 2]]),
        ]))->assertCreated()->json('data.reference');

        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$reference}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertSame(Order::STATUS_CANCELLED, Order::firstOrFail()->status);
    }

    public function test_the_corporate_dashboard_reports_representative_abilities(): void
    {
        $f = $this->bootstrap();
        Sanctum::actingAs($f['owner']);

        $this->getJson('/api/v1/customer/corporate')
            ->assertOk()
            ->assertJsonPath('data.0.id', $f['organisation']->id)
            ->assertJsonPath('data.0.abilities.place_orders', true)
            ->assertJsonPath('data.0.abilities.approve_orders', true)
            ->assertJsonPath('data.0.abilities.view_menus', true);
    }

    private function organisationPayment(int $organisationId, string $amount, string $reference): PaymentTransaction
    {
        return PaymentTransaction::create([
            'order_id' => null,
            'customer_id' => null,
            'organisation_id' => $organisationId,
            'payment_purpose' => 'invoice',
            'transaction_reference' => $reference,
            'provider' => 'cash',
            'payment_method' => 'cash',
            'amount' => $amount,
            'currency' => 'GHS',
            'status' => 'succeeded',
            'verified_at' => now(),
            'received_at' => now(),
            'reporting_date' => now()->toDateString(),
        ]);
    }
}
