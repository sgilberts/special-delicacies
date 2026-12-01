<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\SchoolMealOrder;
use App\Models\SchoolMealOrderItemDietaryInstruction;
use App\Models\WeeklyMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesSchoolFixtures;
use Tests\TestCase;

/**
 * Phase 14 (P14.4/P14.5) — school weekly menus and school meal ordering.
 */
class SchoolWeeklyMenuAndOrderTest extends TestCase
{
    use RefreshDatabase, CreatesSchoolFixtures;

    /** @return array<string, mixed> */
    private function bootstrap(array $schoolOverrides = []): array
    {
        $staff = $this->schoolStaff(['weekly_menus.view', 'weekly_menus.manage', 'school_orders.view', 'school_orders.manage']);
        $owner = $this->schoolCustomer('0244'.str_pad((string) random_int(0, 9999999), 7, '0'));
        $school = $this->schoolAccount($owner, 'Sunrise Basic School', $schoolOverrides);

        $jollof = $this->schoolMenuItem('Jollof Rice', '25.00');
        $salad = $this->schoolMenuItem('Garden Salad', '10.00');

        $menu = $this->publishedSchoolMenu($staff, [
            [
                'menu_item_id' => $jollof->id, 'unit_price' => '25.00', 'available_days' => [1, 2, 3, 4, 5],
                'ingredients' => 'Rice, tomato, chicken', 'capacity' => 100, 'dietary_tags' => ['contains-chicken'],
            ],
            [
                'menu_item_id' => $salad->id, 'unit_price' => '10.00', 'available_days' => [1, 2, 3, 4, 5],
                'ingredients' => 'Lettuce, cucumber', 'dietary_tags' => ['vegetarian'],
            ],
        ]);

        $group = $this->schoolGroup($school);
        $student = $this->schoolStudent($school, $group, 'A.M.');
        $this->studentAllergy($school, $student);
        $this->schoolRequirement($school, 'vegetarian', 'Vegetarian option every day', ['instructions' => 'Offer a vegetarian alternative.']);

        return [
            'staff' => $staff,
            'owner' => $owner,
            'school' => $school,
            'menu' => $menu->fresh('items'),
            'jollof' => $menu->fresh('items')->items->firstWhere('name', 'Jollof Rice'),
            'salad' => $menu->fresh('items')->items->firstWhere('name', 'Garden Salad'),
            'group' => $group,
            'student' => $student,
            'monday' => $this->nextMonday(),
            'zone' => $this->schoolZone('25.00'),
        ];
    }

    /** @param array<string, mixed> $fixture */
    private function payload(array $fixture, array $days, array $overrides = []): array
    {
        return array_merge([
            'weekly_menu_id' => $fixture['menu']->id,
            'contact_name' => 'Ama Mensah',
            'contact_phone' => '0244000111',
            'contact_email' => 'ama@example.test',
            'days' => $days,
        ], $overrides);
    }

    public function test_staff_create_a_school_menu_with_service_dates_and_menu_item_detail(): void
    {
        $staff = $this->schoolStaff(['weekly_menus.manage']);
        Sanctum::actingAs($staff);
        $monday = $this->nextMonday();
        $item = $this->schoolMenuItem('Banku', '22.00');

        $response = $this->postJson('/api/v1/admin/weekly-menus', [
            'title' => 'School week',
            'programme' => 'school',
            'week_start' => $monday->toDateString(),
            'week_end' => $monday->copy()->addDays(4)->toDateString(),
            'service_dates' => [$monday->toDateString(), $monday->copy()->addDays(2)->toDateString()],
            'visibility' => 'all_corporate',
            'publication_notes' => 'Served from the junior block kitchen.',
            'items' => [[
                'menu_item_id' => $item->id,
                'unit_price' => '22.00',
                'available_days' => [1, 3],
                'ingredients' => 'Corn dough, okro',
                'capacity' => 60,
                'dietary_tags' => ['vegetarian'],
            ]],
        ])->assertCreated();

        $response->assertJsonPath('data.programme', 'school')
            ->assertJsonPath('data.service_dates.0', $monday->toDateString())
            ->assertJsonPath('data.items.0.ingredients', 'Corn dough, okro')
            ->assertJsonPath('data.items.0.capacity', 60);

        $this->assertDatabaseHas('weekly_menus', ['programme' => 'school', 'publication_notes' => 'Served from the junior block kitchen.']);
    }

    public function test_a_service_date_outside_the_menu_week_is_rejected(): void
    {
        $staff = $this->schoolStaff(['weekly_menus.manage']);
        Sanctum::actingAs($staff);
        $monday = $this->nextMonday();
        $item = $this->schoolMenuItem('Banku', '22.00');

        $this->postJson('/api/v1/admin/weekly-menus', [
            'title' => 'Bad week',
            'programme' => 'school',
            'week_start' => $monday->toDateString(),
            'week_end' => $monday->copy()->addDays(4)->toDateString(),
            'service_dates' => [$monday->copy()->addDays(9)->toDateString()],
            'items' => [['menu_item_id' => $item->id, 'unit_price' => '22.00', 'available_days' => [1]]],
        ])->assertStatus(409);
    }

    public function test_the_school_sees_only_its_own_published_school_menus(): void
    {
        $f = $this->bootstrap();
        Sanctum::actingAs($f['owner']);

        $this->getJson("/api/v1/customer/organisations/{$f['school']->id}/school/weekly-menus")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $f['menu']->id);

        // A corporate organisation never receives a school menu, even when the
        // menu is published to all organisations.
        $corporateOwner = $this->schoolCustomer('0245'.str_pad((string) random_int(0, 9999999), 7, '0'));
        $corporate = $this->schoolAccount($corporateOwner, 'Corporate Client', ['type' => Organisation::TYPE_CORPORATE]);

        Sanctum::actingAs($corporateOwner);
        $this->getJson("/api/v1/customer/organisations/{$corporate->id}/weekly-menus")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_a_draft_school_menu_is_never_returned_to_the_school(): void
    {
        $f = $this->bootstrap();
        $menu = WeeklyMenu::query()->findOrFail($f['menu']->id);
        $menu->forceFill(['status' => WeeklyMenu::STATUS_DRAFT])->save();

        Sanctum::actingAs($f['owner']);
        $this->getJson("/api/v1/customer/organisations/{$f['school']->id}/school/weekly-menus")
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson("/api/v1/customer/organisations/{$f['school']->id}/school/weekly-menus/{$menu->id}")
            ->assertNotFound();
    }

    public function test_a_valid_school_order_freezes_prices_allocations_and_dietary_snapshots(): void
    {
        $f = $this->bootstrap();
        Sanctum::actingAs($f['owner']);

        $response = $this->postJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders", $this->payload($f, [[
            'service_date' => $f['monday']->toDateString(),
            'fulfilment_method' => 'collection',
            'items' => [
                // A client-supplied price is ignored: only the menu price counts.
                ['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 30, 'meal_group_id' => $f['group']->id, 'unit_price' => '1.00'],
                ['weekly_menu_item_id' => $f['salad']->id, 'quantity' => 1, 'student_id' => $f['student']->id],
            ],
        ]]))->assertCreated();

        $response->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.subtotal', '760.00')
            ->assertJsonPath('data.delivery_fee', '0.00')
            ->assertJsonPath('data.total', '760.00')
            ->assertJsonPath('data.payment_status', 'unpaid')
            ->assertJsonPath('data.fulfilment_status', 'scheduled')
            ->assertJsonPath('data.order.status', 'pending');

        $this->assertDatabaseHas('school_meal_order_items', ['item_name' => 'Jollof Rice', 'unit_price' => '25.00', 'quantity' => 30, 'line_total' => '750.00']);
        $this->assertDatabaseHas('school_meal_order_items', ['item_name' => 'Garden Salad', 'quantity' => 1, 'line_total' => '10.00']);

        // The allergy is snapshotted against the individual student line, and
        // school-wide requirements against every line.
        $this->assertDatabaseHas('school_meal_order_item_dietary_instructions', [
            'source_type' => 'student', 'allergen' => 'peanuts', 'severity' => 'safety_critical',
        ]);
        $this->assertDatabaseHas('school_meal_order_item_dietary_instructions', [
            'source_type' => 'school', 'restriction_type' => 'vegetarian', 'severity' => 'advisory',
        ]);

        $order = SchoolMealOrder::firstOrFail();
        $this->assertNotNull($order->order_id);
        $this->assertDatabaseHas('orders', ['id' => $order->order_id, 'school_meal_order_id' => $order->id]);
        $this->assertDatabaseHas('school_meal_order_events', ['action' => 'submitted']);
    }

    public function test_a_later_dietary_edit_never_rewrites_a_submitted_order_snapshot(): void
    {
        $f = $this->bootstrap();
        Sanctum::actingAs($f['owner']);

        $this->postJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders", $this->payload($f, [[
            'service_date' => $f['monday']->toDateString(),
            'fulfilment_method' => 'collection',
            'items' => [['weekly_menu_item_id' => $f['salad']->id, 'quantity' => 1, 'student_id' => $f['student']->id]],
        ]]))->assertCreated();

        $snapshot = SchoolMealOrderItemDietaryInstruction::query()->where('source_type', 'student')->firstOrFail();
        $this->assertSame('Prepare on a separate board.', $snapshot->preparation_instructions);

        // The school changes the allergy record after the order was submitted.
        $snapshot->student->dietaryRequirements()->update([
            'preparation_instructions' => 'CHANGED AFTER SUBMISSION',
        ]);

        $this->assertSame('Prepare on a separate board.', $snapshot->fresh()->preparation_instructions);
        $this->assertSame('peanuts', $snapshot->fresh()->allergen);
    }

    public function test_delivery_is_charged_once_per_actual_occurrence_at_the_school_location(): void
    {
        $f = $this->bootstrap();
        $location = $this->schoolDeliveryLocation($f['school'], $f['zone']);
        $annex = $this->schoolDeliveryLocation($f['school'], $f['zone'], 'Annex');

        Sanctum::actingAs($f['owner']);
        $response = $this->postJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders", $this->payload($f, [
            [
                'service_date' => $f['monday']->toDateString(),
                'fulfilment_method' => 'delivery',
                'school_delivery_location_id' => $location->id,
                'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 10, 'meal_group_id' => $f['group']->id]],
            ],
            [
                // Same date, second location: a second actual delivery.
                'service_date' => $f['monday']->toDateString(),
                'fulfilment_method' => 'delivery',
                'school_delivery_location_id' => $annex->id,
                'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 5, 'meal_group_id' => $f['group']->id]],
            ],
            [
                'service_date' => $f['monday']->copy()->addDay()->toDateString(),
                'fulfilment_method' => 'collection',
                'items' => [['weekly_menu_item_id' => $f['salad']->id, 'quantity' => 4]],
            ],
        ]))->assertCreated();

        // 15 jollof at 25.00 = 375.00, 4 salads at 10.00 = 40.00, two deliveries
        // at 25.00 = 50.00. Collection adds nothing.
        $response->assertJsonPath('data.subtotal', '415.00')
            ->assertJsonPath('data.delivery_fee', '50.00')
            ->assertJsonPath('data.total', '465.00')
            ->assertJsonCount(2, 'data.delivery_breakdown');

        $this->assertDatabaseCount('school_meal_order_days', 3);
    }

    public function test_a_duplicate_occurrence_on_the_same_date_and_location_is_rejected(): void
    {
        $f = $this->bootstrap();
        $location = $this->schoolDeliveryLocation($f['school'], $f['zone']);

        Sanctum::actingAs($f['owner']);
        $this->postJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders", $this->payload($f, [
            [
                'service_date' => $f['monday']->toDateString(), 'fulfilment_method' => 'delivery',
                'school_delivery_location_id' => $location->id,
                'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 5]],
            ],
            [
                'service_date' => $f['monday']->toDateString(), 'fulfilment_method' => 'delivery',
                'school_delivery_location_id' => $location->id,
                'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 5]],
            ],
        ]))->assertStatus(409);
    }

    public function test_capacity_limits_and_unavailable_days_are_enforced(): void
    {
        $f = $this->bootstrap();
        Sanctum::actingAs($f['owner']);

        // Jollof capacity is 100.
        $this->postJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders", $this->payload($f, [[
            'service_date' => $f['monday']->toDateString(),
            'fulfilment_method' => 'collection',
            'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 101]],
        ]]))->assertStatus(409);

        // A Saturday is outside the menu week and its service dates.
        $this->postJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders", $this->payload($f, [[
            'service_date' => $f['monday']->copy()->addDays(5)->toDateString(),
            'fulfilment_method' => 'collection',
            'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 1]],
        ]]))->assertStatus(409);
    }

    public function test_idempotency_returns_the_same_order_instead_of_a_duplicate(): void
    {
        $f = $this->bootstrap();
        Sanctum::actingAs($f['owner']);
        $payload = $this->payload($f, [[
            'service_date' => $f['monday']->toDateString(),
            'fulfilment_method' => 'collection',
            'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 2]],
        ]], ['idempotency_key' => 'school-submit-001']);

        $first = $this->postJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders", $payload)->assertCreated();
        $second = $this->postJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders", $payload)->assertCreated();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertDatabaseCount('school_meal_orders', 1);
    }

    public function test_approval_is_required_and_the_submitter_cannot_approve_their_own_order(): void
    {
        $f = $this->bootstrap(['requires_order_approval' => true]);
        $coordinator = $this->schoolCustomer('0246'.str_pad((string) random_int(0, 9999999), 7, '0'));
        $this->addSchoolMember($f['school'], $coordinator, OrganisationMembership::ROLE_SCHOOL_ADMINISTRATOR);

        Sanctum::actingAs($f['owner']);
        $order = $this->postJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders", $this->payload($f, [[
            'service_date' => $f['monday']->toDateString(),
            'fulfilment_method' => 'collection',
            'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 3]],
        ]]))->assertCreated()->assertJsonPath('data.status', 'pending_approval');

        $this->assertDatabaseCount('orders', 0);
        $reference = $order->json('data.reference');

        // The submitter holds orders.approve but must not approve their own order.
        $this->postJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders/{$reference}/approve")
            ->assertStatus(409);

        // Another authorised representative approves it.
        Sanctum::actingAs($coordinator);
        $this->postJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders/{$reference}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.order.status', 'pending');

        $this->assertDatabaseHas('school_meal_order_events', ['action' => 'approved']);
    }

    /**
     * The detail and list responses must report the viewer's real abilities:
     * the organisation travels with the order as a partial model, and the
     * authorisation map is selected by its type, so a missing `type` silently
     * turned every ability off.
     */
    public function test_the_order_detail_reports_approval_abilities_to_a_different_approver(): void
    {
        $f = $this->bootstrap(['requires_order_approval' => true]);
        $coordinator = $this->schoolCustomer('0248'.str_pad((string) random_int(0, 9999999), 7, '0'));
        $this->addSchoolMember($f['school'], $coordinator, OrganisationMembership::ROLE_SCHOOL_ADMINISTRATOR);

        Sanctum::actingAs($f['owner']);
        $reference = $this->postJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders", $this->payload($f, [[
            'service_date' => $f['monday']->toDateString(),
            'fulfilment_method' => 'collection',
            'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 3]],
        ]]))->assertCreated()
            ->assertJsonPath('data.abilities.approve', false)
            ->assertJsonPath('data.abilities.cancel', true)
            ->json('data.reference');

        Sanctum::actingAs($coordinator);
        $this->getJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders/{$reference}")
            ->assertOk()
            ->assertJsonPath('data.abilities.approve', true)
            ->assertJsonPath('data.abilities.reject', true);

        $this->getJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders")
            ->assertOk()
            ->assertJsonPath('data.0.abilities.approve', true);
    }

    public function test_a_school_never_reads_or_changes_another_schools_order(): void
    {
        $f = $this->bootstrap();
        Sanctum::actingAs($f['owner']);
        $reference = $this->postJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders", $this->payload($f, [[
            'service_date' => $f['monday']->toDateString(),
            'fulfilment_method' => 'collection',
            'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 2]],
        ]]))->assertCreated()->json('data.reference');

        $intruder = $this->schoolCustomer('0247'.str_pad((string) random_int(0, 9999999), 7, '0'));
        $otherSchool = $this->schoolAccount($intruder, 'Other School');
        Sanctum::actingAs($intruder);

        // The intruder's own school has no such order.
        $this->getJson("/api/v1/customer/organisations/{$otherSchool->id}/school/orders/{$reference}")->assertNotFound();
        // The intruder is not a member of the first school at all.
        $this->getJson("/api/v1/customer/organisations/{$f['school']->id}/school/orders/{$reference}")->assertNotFound();
        $this->getJson("/api/v1/customer/organisations/{$f['school']->id}/school/weekly-menus")->assertNotFound();
    }
}
