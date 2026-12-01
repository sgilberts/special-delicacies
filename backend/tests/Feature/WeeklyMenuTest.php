<?php

namespace Tests\Feature;

use App\Models\OrganisationMembership;
use App\Models\WeeklyMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesCorporateFixtures;
use Tests\TestCase;

/** Phase 13 — weekly menu management, publication and organisation visibility. */
class WeeklyMenuTest extends TestCase
{
    use RefreshDatabase, CreatesCorporateFixtures;

    public function test_staff_create_a_draft_weekly_menu_with_item_snapshots(): void
    {
        $staff = $this->corporateStaff(['weekly_menus.view', 'weekly_menus.manage']);
        $jollof = $this->corporateMenuItem('Jollof Rice', '30.00');
        $monday = $this->nextMonday();

        $response = $this->actingAs($staff, 'sanctum')->postJson('/api/v1/admin/weekly-menus', [
            'title' => 'Corporate Week 1',
            'week_start' => $monday->toDateString(),
            'week_end' => $monday->copy()->addDays(6)->toDateString(),
            'visibility' => WeeklyMenu::VISIBILITY_ALL,
            'items' => [
                ['menu_item_id' => $jollof->id, 'unit_price' => '27.50', 'available_days' => [1, 2, 3, 4, 5]],
            ],
        ])->assertCreated();

        $this->assertSame('draft', $response->json('data.status'));
        $this->assertSame('27.50', $response->json('data.items.0.unit_price'));
        $this->assertSame('Jollof Rice', $response->json('data.items.0.name'));
        $this->assertDatabaseHas('weekly_menu_items', ['name' => 'Jollof Rice', 'unit_price' => '27.50']);
    }

    public function test_a_draft_menu_is_hidden_from_corporate_customers_until_published(): void
    {
        $staff = $this->corporateStaff(['weekly_menus.manage']);
        $owner = $this->corporateCustomer('0244100001');
        $organisation = $this->corporateOrganisation($owner, 'Acme Ghana Ltd');
        $item = $this->corporateMenuItem('Waakye', '25.00');

        $monday = $this->nextMonday();
        $menu = app(\App\Services\WeeklyMenuService::class)->create($staff, [
            'title' => 'Draft Week',
            'week_start' => $monday->toDateString(),
            'week_end' => $monday->copy()->addDays(6)->toDateString(),
            'items' => [['menu_item_id' => $item->id, 'unit_price' => '25.00', 'available_days' => [1, 2, 3, 4, 5]]],
        ], request());

        Sanctum::actingAs($owner);
        $this->getJson("/api/v1/customer/organisations/{$organisation->id}/weekly-menus")
            ->assertOk()
            ->assertJsonCount(0, 'data');

        app(\App\Services\WeeklyMenuService::class)->publish($staff, $menu, request());

        $this->getJson("/api/v1/customer/organisations/{$organisation->id}/weekly-menus")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'published');
    }

    public function test_a_restricted_menu_is_visible_only_to_the_selected_organisations(): void
    {
        $staff = $this->corporateStaff(['weekly_menus.manage']);
        $includedOwner = $this->corporateCustomer('0244100002');
        $included = $this->corporateOrganisation($includedOwner, 'Included Ltd');
        $otherOwner = $this->corporateCustomer('0244100003');
        $other = $this->corporateOrganisation($otherOwner, 'Other Ltd');
        $item = $this->corporateMenuItem('Fried Rice', '28.00');

        $menu = $this->publishedMenu($staff, [
            ['menu_item_id' => $item->id, 'unit_price' => '28.00', 'available_days' => [1, 2, 3, 4, 5]],
        ], [
            'visibility' => WeeklyMenu::VISIBILITY_RESTRICTED,
            'organisation_ids' => [$included->id],
        ]);

        Sanctum::actingAs($includedOwner);
        $this->getJson("/api/v1/customer/organisations/{$included->id}/weekly-menus/{$menu->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $menu->id);

        Sanctum::actingAs($otherOwner);
        $this->getJson("/api/v1/customer/organisations/{$other->id}/weekly-menus/{$menu->id}")->assertNotFound();
        $this->getJson("/api/v1/customer/organisations/{$other->id}/weekly-menus")->assertJsonCount(0, 'data');
    }

    public function test_a_menu_without_enabled_items_cannot_be_published(): void
    {
        $staff = $this->corporateStaff(['weekly_menus.manage']);
        $item = $this->corporateMenuItem('Kelewele', '10.00');
        $monday = $this->nextMonday();

        $menu = app(\App\Services\WeeklyMenuService::class)->create($staff, [
            'title' => 'Empty Week',
            'week_start' => $monday->toDateString(),
            'week_end' => $monday->copy()->addDays(6)->toDateString(),
            'items' => [['menu_item_id' => $item->id, 'unit_price' => '10.00', 'available_days' => [1], 'is_enabled' => false]],
        ], request());

        $this->actingAs($staff, 'sanctum')
            ->postJson("/api/v1/admin/weekly-menus/{$menu->id}/publish")
            ->assertStatus(409);

        $this->assertSame('draft', $menu->fresh()->status);
    }

    public function test_a_published_menu_must_be_unpublished_before_editing(): void
    {
        $staff = $this->corporateStaff(['weekly_menus.manage']);
        $item = $this->corporateMenuItem('Banku', '32.00');
        $menu = $this->publishedMenu($staff, [
            ['menu_item_id' => $item->id, 'unit_price' => '32.00', 'available_days' => [1, 2, 3, 4, 5]],
        ]);

        $this->actingAs($staff, 'sanctum')->putJson("/api/v1/admin/weekly-menus/{$menu->id}", [
            'title' => 'Changed title',
            'week_start' => $menu->week_start->toDateString(),
            'week_end' => $menu->week_end->toDateString(),
            'items' => [['menu_item_id' => $item->id, 'unit_price' => '33.00', 'available_days' => [1, 2, 3, 4, 5]]],
        ])->assertStatus(409);

        $this->actingAs($staff, 'sanctum')
            ->postJson("/api/v1/admin/weekly-menus/{$menu->id}/unpublish")
            ->assertOk()
            ->assertJsonPath('data.status', 'draft');
    }

    public function test_staff_without_the_permission_cannot_manage_weekly_menus(): void
    {
        $waiter = $this->corporateStaff(['orders.view']);

        $this->actingAs($waiter, 'sanctum')->getJson('/api/v1/admin/weekly-menus')->assertForbidden();
        $this->actingAs($waiter, 'sanctum')->postJson('/api/v1/admin/weekly-menus', [])->assertForbidden();
    }

    public function test_a_plain_member_cannot_browse_the_corporate_weekly_menu(): void
    {
        $staff = $this->corporateStaff(['weekly_menus.manage']);
        $owner = $this->corporateCustomer('0244100004');
        $organisation = $this->corporateOrganisation($owner, 'Member Test Ltd');
        $member = $this->corporateCustomer('0244100005');
        $this->addMember($organisation, $member, OrganisationMembership::ROLE_MEMBER);
        $item = $this->corporateMenuItem('Tuo Zaafi', '30.00');
        $this->publishedMenu($staff, [['menu_item_id' => $item->id, 'unit_price' => '30.00', 'available_days' => [1, 2, 3, 4, 5]]]);

        Sanctum::actingAs($member);
        $this->getJson("/api/v1/customer/organisations/{$organisation->id}/weekly-menus")->assertForbidden();
    }
}
