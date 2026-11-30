<?php

namespace Tests\Feature;

use App\Models\CommercialDocument;
use App\Models\OrganisationMembership;
use App\Models\PaymentTransaction;
use App\Models\SchoolMealOrder;
use App\Services\PaymentAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesSchoolFixtures;
use Tests\TestCase;

/**
 * Phase 14 (P14.6/P14.7) — kitchen production, delivery occurrences, invoices,
 * quotations, payments and the permission boundary around them.
 */
class SchoolOrderCommercialAndProductionTest extends TestCase
{
    use RefreshDatabase, CreatesSchoolFixtures;

    /** @return array<string, mixed> */
    private function bootstrap(): array
    {
        $staff = $this->schoolStaff([
            'weekly_menus.view', 'weekly_menus.manage',
            'school_orders.view', 'school_orders.manage', 'school_orders.production.view',
        ]);
        $owner = $this->schoolCustomer('0244'.str_pad((string) random_int(0, 9999999), 7, '0'));
        $school = $this->schoolAccount($owner, 'Ridge School');
        $zone = $this->schoolZone('25.00');
        $location = $this->schoolDeliveryLocation($school, $zone, 'Junior Block');
        $annex = $this->schoolDeliveryLocation($school, $zone, 'Annex');

        $jollof = $this->schoolMenuItem('Jollof Rice', '25.00');
        $menu = $this->publishedSchoolMenu($staff, [[
            'menu_item_id' => $jollof->id, 'unit_price' => '25.00', 'available_days' => [1, 2, 3, 4, 5],
            'ingredients' => 'Rice, tomato, chicken',
        ]]);

        $group = $this->schoolGroup($school);
        $student = $this->schoolStudent($school, $group, 'K.O.');
        $this->studentAllergy($school, $student);

        return [
            'staff' => $staff,
            'owner' => $owner,
            'school' => $school,
            'zone' => $zone,
            'location' => $location,
            'annex' => $annex,
            'menu' => $menu->fresh('items'),
            'jollof' => $menu->fresh('items')->items->firstWhere('name', 'Jollof Rice'),
            'group' => $group,
            'student' => $student,
            'monday' => $this->nextMonday(),
        ];
    }

    /** @param array<string, mixed> $f */
    private function submit(array $f, array $days, array $overrides = [])
    {
        Sanctum::actingAs($f['owner']);

        return $this->postJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders", array_merge([
            'weekly_menu_id' => $f['menu']->id,
            'contact_name' => 'Ama Mensah',
            'contact_phone' => '0244000111',
            'days' => $days,
        ], $overrides));
    }

    public function test_the_invoice_has_one_delivery_line_per_occurrence_and_is_never_issued_twice(): void
    {
        $f = $this->bootstrap();
        $this->submit($f, [
            [
                'service_date' => $f['monday']->toDateString(), 'fulfilment_method' => 'delivery',
                'school_delivery_location_id' => $f['location']->id,
                'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 10, 'meal_group_id' => $f['group']->id]],
            ],
            [
                'service_date' => $f['monday']->toDateString(), 'fulfilment_method' => 'delivery',
                'school_delivery_location_id' => $f['annex']->id,
                'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 5, 'meal_group_id' => $f['group']->id]],
            ],
            [
                'service_date' => $f['monday']->copy()->addDay()->toDateString(), 'fulfilment_method' => 'collection',
                'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 4]],
            ],
        ])->assertCreated();

        $order = SchoolMealOrder::firstOrFail();

        Sanctum::actingAs($f['staff']);
        $response = $this->postJson("/api/v1/admin/school-orders/{$order->id}/invoice")->assertCreated();

        $invoice = CommercialDocument::query()->where('document_type', CommercialDocument::TYPE_INVOICE)->firstOrFail();
        $this->assertSame($order->id, (int) $invoice->school_meal_order_id);
        $this->assertSame($order->total, (string) $invoice->total);

        $deliveryLines = $invoice->lines->filter(fn ($line) => str_starts_with($line->description, 'Delivery —'));
        $this->assertCount(2, $deliveryLines, 'Two actual deliveries must produce two delivery lines.');
        $this->assertSame(50.00, (float) $deliveryLines->sum(fn ($line) => (float) $line->line_total));

        // A second invoice for the same order is refused.
        $this->postJson("/api/v1/admin/school-orders/{$order->id}/invoice")->assertStatus(409);
        $this->assertSame(1, CommercialDocument::query()->where('document_type', CommercialDocument::TYPE_INVOICE)->count());
    }

    public function test_default_quotation_lines_charge_each_delivery_and_match_the_order_total(): void
    {
        $f = $this->bootstrap();
        $this->submit($f, [
            [
                'service_date' => $f['monday']->toDateString(), 'fulfilment_method' => 'delivery',
                'school_delivery_location_id' => $f['location']->id,
                'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 6, 'meal_group_id' => $f['group']->id]],
            ],
            [
                'service_date' => $f['monday']->copy()->addDay()->toDateString(), 'fulfilment_method' => 'delivery',
                'school_delivery_location_id' => $f['annex']->id,
                'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 4, 'meal_group_id' => $f['group']->id]],
            ],
            [
                'service_date' => $f['monday']->copy()->addDays(2)->toDateString(), 'fulfilment_method' => 'collection',
                'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 2]],
            ],
        ])->assertCreated();
        $order = SchoolMealOrder::firstOrFail();

        Sanctum::actingAs($f['staff']);
        $this->postJson("/api/v1/admin/school-orders/{$order->id}/quotation")->assertCreated();

        $quotation = CommercialDocument::query()->where('document_type', CommercialDocument::TYPE_QUOTATION)->firstOrFail();
        $deliveryLines = $quotation->lines->filter(fn ($line) => str_starts_with($line->description, 'Delivery —'));
        $this->assertCount(2, $deliveryLines, 'Two actual deliveries must produce two delivery lines on the quotation.');
        $this->assertSame(50.00, (float) $deliveryLines->sum(fn ($line) => (float) $line->line_total));
        // The school must accept the same total it will later be invoiced.
        $this->assertSame($order->total, (string) $quotation->total);

        $this->postJson("/api/v1/admin/school-orders/{$order->id}/quotation/issue")->assertOk();
        Sanctum::actingAs($f['owner']);
        $this->postJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders/{$order->reference}/quotation/respond", [
            'action' => 'accept',
        ])->assertOk();
        Sanctum::actingAs($f['staff']);
        $this->postJson("/api/v1/admin/school-orders/{$order->id}/quotation/promote")->assertCreated();

        $invoice = CommercialDocument::query()->where('document_type', CommercialDocument::TYPE_INVOICE)->firstOrFail();
        $this->assertSame($order->total, (string) $invoice->total);
    }

    public function test_a_partial_payment_is_derived_from_verified_allocations_not_from_the_browser(): void
    {
        $f = $this->bootstrap();
        $this->submit($f, [[
            'service_date' => $f['monday']->toDateString(), 'fulfilment_method' => 'collection',
            'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 4]],
        ]])->assertCreated();
        $order = SchoolMealOrder::firstOrFail();

        Sanctum::actingAs($f['staff']);
        $this->postJson("/api/v1/admin/school-orders/{$order->id}/invoice")->assertCreated();
        $invoice = CommercialDocument::query()->where('document_type', CommercialDocument::TYPE_INVOICE)->firstOrFail();

        $payment = PaymentTransaction::create([
            'order_id' => null,
            // The school organisation is the single identified payer.
            'customer_id' => null,
            'organisation_id' => $f['school']->id,
            'payment_purpose' => 'invoice',
            'transaction_reference' => 'SCH-PAY-'.strtoupper(bin2hex(random_bytes(5))),
            'payment_method' => 'cash',
            'amount' => '40.00',
            'currency' => 'GHS',
            'status' => 'succeeded',
            'verified_at' => now(),
            'received_at' => now(),
            'reporting_date' => now()->toDateString(),
        ]);

        app(PaymentAllocationService::class)->allocate($payment->id, [
            ['commercial_document_id' => $invoice->id, 'amount' => '40.00'],
        ], 'school-alloc-'.strtoupper(bin2hex(random_bytes(4))), $f['staff']);

        $this->postJson("/api/v1/admin/school-orders/{$order->id}/sync-payment")
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'partially_paid')
            ->assertJsonPath('data.financials.outstanding_balance', '60.00');

        // The ordinary order stays unpaid until the invoice is fully settled.
        $this->assertSame('pending', $order->fresh()->order->payment_status);
    }

    public function test_a_quotation_is_accepted_and_promoted_to_a_single_invoice(): void
    {
        $f = $this->bootstrap();
        $this->submit($f, [[
            'service_date' => $f['monday']->toDateString(), 'fulfilment_method' => 'collection',
            'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 6]],
        ]])->assertCreated();
        $order = SchoolMealOrder::firstOrFail();

        Sanctum::actingAs($f['staff']);
        $this->postJson("/api/v1/admin/school-orders/{$order->id}/quotation", [
            'terms' => 'Payment on invoice',
            'lines' => [
                ['description' => 'School lunches', 'quantity' => 6, 'unit_price' => '25.00'],
            ],
        ])->assertCreated()->assertJsonPath('quotation.revision', 1);

        $this->postJson("/api/v1/admin/school-orders/{$order->id}/quotation/issue")->assertOk();

        Sanctum::actingAs($f['owner']);
        $this->postJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders/{$order->reference}/quotation/respond", [
            'action' => 'accept',
        ])->assertOk()->assertJsonPath('quotation.status', 'accepted');

        Sanctum::actingAs($f['staff']);
        $this->postJson("/api/v1/admin/school-orders/{$order->id}/quotation/promote")->assertCreated();
        // Promoting twice returns the same invoice instead of creating a second one.
        $this->postJson("/api/v1/admin/school-orders/{$order->id}/quotation/promote")->assertCreated();

        $this->assertSame(1, CommercialDocument::query()->where('document_type', CommercialDocument::TYPE_INVOICE)->count());
        $this->assertSame(
            $order->id,
            (int) CommercialDocument::query()->where('document_type', CommercialDocument::TYPE_INVOICE)->firstOrFail()->school_meal_order_id,
        );
    }

    public function test_kitchen_production_keeps_safety_critical_allocations_apart_from_totals(): void
    {
        $f = $this->bootstrap();
        $this->submit($f, [[
            'service_date' => $f['monday']->toDateString(), 'fulfilment_method' => 'collection',
            'items' => [
                // A class allocation of 30 covers a child with a peanut allergy.
                ['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 30, 'meal_group_id' => $f['group']->id],
                // A separate individual meal for the same child.
                ['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 1, 'student_id' => $f['student']->id],
            ],
        ]])->assertCreated();

        Sanctum::actingAs($f['staff']);
        $response = $this->getJson('/api/v1/admin/school-orders/production?service_date='.$f['monday']->toDateString())->assertOk();

        $response->assertJsonPath('data.service_date', $f['monday']->toDateString())
            ->assertJsonPath('data.schools.0.organisation.name', 'Ridge School')
            ->assertJsonPath('data.schools.0.orders.0.meals.0.total_quantity', 31);

        $allocations = $response->json('data.schools.0.orders.0.meals.0.allocations');
        $this->assertCount(2, $allocations);
        $this->assertTrue(collect($allocations)->contains(fn ($row) => $row['safety_critical'] === true && $row['student_label'] === 'K.O.'));

        $warnings = $response->json('data.schools.0.orders.0.safety_warnings');
        $this->assertNotEmpty($warnings);
        $this->assertSame('peanuts', $warnings[0]['allergen']);
        $this->assertSame('Prepare on a separate board.', $warnings[0]['preparation_instructions']);
        $this->assertSame('Seal in a labelled box.', $warnings[0]['packaging_instructions']);
        $this->assertStringContainsString('does not certify a meal as allergy-safe', $response->json('data.notice'));

        // Collection must never carry a delivery charge.
        $this->assertSame(0.0, (float) SchoolMealOrder::firstOrFail()->delivery_fee);
    }

    public function test_dispatch_status_is_distinct_from_preparation_status(): void
    {
        $f = $this->bootstrap();
        $this->submit($f, [[
            'service_date' => $f['monday']->toDateString(), 'fulfilment_method' => 'delivery',
            'school_delivery_location_id' => $f['location']->id,
            'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 5, 'meal_group_id' => $f['group']->id]],
        ]])->assertCreated();
        $order = SchoolMealOrder::firstOrFail();
        $day = $order->days()->firstOrFail();

        Sanctum::actingAs($f['staff']);
        $this->patchJson("/api/v1/admin/school-orders/{$order->id}/occurrences/{$day->id}", ['status' => 'dispatched'])
            ->assertOk()
            ->assertJsonPath('occurrence.status', 'dispatched');

        $production = $this->getJson('/api/v1/admin/school-orders/production?service_date='.$f['monday']->toDateString())->assertOk();

        $production->assertJsonPath('data.schools.0.orders.0.preparation_status', 'pending')
            ->assertJsonPath('data.schools.0.orders.0.occurrences.0.dispatch_status', 'dispatched');

        // The school sees fulfilment progress without the kitchen's internal data.
        Sanctum::actingAs($f['owner']);
        $this->getJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders/{$order->reference}")
            ->assertOk()
            ->assertJsonPath('data.fulfilment_status', 'in_progress');
    }

    public function test_kitchen_staff_cannot_read_school_financial_or_order_lists(): void
    {
        $f = $this->bootstrap();
        $kitchen = $this->schoolStaff(['school_orders.production.view']);

        Sanctum::actingAs($kitchen);
        $this->getJson('/api/v1/admin/school-orders')->assertForbidden();
        $this->getJson('/api/v1/admin/school-orders/production?service_date='.$f['monday']->toDateString())->assertOk();
    }

    public function test_a_meal_coordinator_cannot_approve_a_school_order(): void
    {
        $f = $this->bootstrap();
        $order = SchoolMealOrder::query()->findOrFail($this->submit($f, [[
            'service_date' => $f['monday']->toDateString(), 'fulfilment_method' => 'collection',
            'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 2]],
        ]])->json('data.id'));

        $coordinator = $this->schoolCustomer('0249'.str_pad((string) random_int(0, 9999999), 7, '0'));
        $this->addSchoolMember($f['school'], $coordinator, OrganisationMembership::ROLE_MEAL_COORDINATOR);
        $order->forceFill(['status' => SchoolMealOrder::STATUS_PENDING_APPROVAL, 'approval_required' => true])->save();

        Sanctum::actingAs($coordinator);
        $this->postJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders/{$order->reference}/approve")
            ->assertForbidden();
    }
}
