<?php

namespace Tests\Feature;

use App\Models\OrganisationMembership;
use App\Models\StaffNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesCorporateFixtures;
use Tests\TestCase;

/**
 * Task A — the organisation notification destination.
 *
 * Creating an organisation notifies the staff who look after corporate
 * accounts, and the notification's action opens the exact organisation through
 * a read-only staff endpoint that enforces the existing corporate-order
 * permissions.
 */
class OrganisationNotificationDestinationTest extends TestCase
{
    use RefreshDatabase, CreatesCorporateFixtures;

    public function test_creating_an_organisation_notifies_staff_and_points_at_that_record(): void
    {
        $staff = $this->corporateStaff(['corporate_orders.view']);
        $owner = $this->corporateCustomer('0250'.str_pad((string) random_int(0, 9999999), 7, '0'));

        Sanctum::actingAs($owner);
        $created = $this->postJson('/api/v1/customer/organisations', [
            'name' => 'Accra Textiles Ltd',
            'type' => 'corporate',
        ])->assertCreated();

        $organisationId = (int) $created->json('data.id');

        $notification = StaffNotification::query()->where('user_id', $staff->id)->first();
        $this->assertNotNull($notification, 'Staff with corporate_orders.view receive the organisation notification.');
        $this->assertSame(StaffNotification::CATEGORY_ORGANISATION, $notification->category);
        $this->assertSame('/admin/organisations/'.$organisationId, $notification->action_path);
        $this->assertSame('View Organisation', $notification->action_label);
        $this->assertSame('organisation.created', $notification->event);

        Sanctum::actingAs($staff);
        $this->getJson('/api/v1/admin/notifications')
            ->assertOk()
            ->assertJsonPath('data.notifications.0.action_path', '/admin/organisations/'.$organisationId)
            ->assertJsonPath('data.notifications.0.action_label', 'View Organisation');

        $this->getJson('/api/v1/admin/organisations/'.$organisationId)
            ->assertOk()
            ->assertJsonPath('data.name', 'Accra Textiles Ltd')
            ->assertJsonPath('data.reference', $created->json('data.reference'))
            ->assertJsonPath('data.counts.active_memberships', 1);
    }

    public function test_the_destination_enforces_the_corporate_order_permissions(): void
    {
        $owner = $this->corporateCustomer('0251'.str_pad((string) random_int(0, 9999999), 7, '0'));
        $organisation = $this->corporateOrganisation($owner, 'Permission Check Ltd');

        $viewer = $this->corporateStaff(['corporate_orders.view']);
        Sanctum::actingAs($viewer);
        $this->getJson('/api/v1/admin/organisations/'.$organisation->id)->assertOk();

        $outsider = $this->corporateStaff(['orders.view']);
        Sanctum::actingAs($outsider);
        $this->getJson('/api/v1/admin/organisations/'.$organisation->id)->assertForbidden();

        Sanctum::actingAs($viewer);
        $this->getJson('/api/v1/admin/organisations/999999')->assertNotFound();
    }

    public function test_member_records_are_only_returned_to_staff_who_may_read_customers(): void
    {
        $owner = $this->corporateCustomer('0252'.str_pad((string) random_int(0, 9999999), 7, '0'));
        $organisation = $this->corporateOrganisation($owner, 'Member Visibility Ltd', OrganisationMembership::ROLE_OWNER);

        $withoutCustomerAccess = $this->corporateStaff(['corporate_orders.view']);
        Sanctum::actingAs($withoutCustomerAccess);
        $this->getJson('/api/v1/admin/organisations/'.$organisation->id)
            ->assertOk()
            ->assertJsonPath('data.members', [])
            ->assertJsonPath('data.counts.memberships', 1);

        $withCustomerAccess = $this->corporateStaff(['corporate_orders.view', 'customers.view']);
        Sanctum::actingAs($withCustomerAccess);
        $this->getJson('/api/v1/admin/organisations/'.$organisation->id)
            ->assertOk()
            ->assertJsonPath('data.members.0.role', OrganisationMembership::ROLE_OWNER);
    }
}
