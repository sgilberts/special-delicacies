<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StaffNotification;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The organisation notification destination.
 *
 * Creating an organisation records a staff notification whose "View
 * Organisation" action opens the exact organisation. The read endpoint is
 * authorised by the module that owns the organisation type, and member contact
 * details stay behind `customers.view`.
 */
class OrganisationNotificationDestinationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_creating_an_organisation_notifies_customer_aware_staff_and_links_to_the_exact_organisation(): void
    {
        $crmDesk = $this->staff('crm-desk', ['customers.view']);
        $ordersDesk = $this->staff('orders-desk', ['corporate_orders.view']);
        $customer = $this->customer('0244100001');

        Sanctum::actingAs($customer);

        $created = $this->postJson('/api/v1/customer/organisations', [
            'name' => 'Accra Foods Limited',
            'type' => 'corporate',
        ])->assertCreated();

        $organisationId = (int) $created->json('data.id');

        $notification = StaffNotification::query()
            ->where('user_id', $crmDesk->id)
            ->where('category', StaffNotification::CATEGORY_ORGANISATION)
            ->firstOrFail();

        $this->assertSame('organisation.created', $notification->event);
        $this->assertSame(Organisation::class, $notification->subject_type);
        $this->assertSame($organisationId, (int) $notification->subject_id);
        $this->assertSame('/admin/organisations/'.$organisationId, $notification->action_path);
        $this->assertSame('View Organisation', $notification->action_label);
        $this->assertSame('ORG-', substr((string) $notification->subject_reference, 0, 4));

        // The notification only reaches staff entitled to customer records.
        $this->assertSame(0, StaffNotification::query()
            ->where('user_id', $ordersDesk->id)
            ->where('category', StaffNotification::CATEGORY_ORGANISATION)
            ->count());

        Sanctum::actingAs($crmDesk);

        $this->getJson('/api/v1/admin/notifications/'.$notification->id)
            ->assertOk()
            ->assertJsonPath('data.category_label', 'Organisation')
            ->assertJsonPath('data.action_label', 'View Organisation')
            ->assertJsonPath('data.action_path', '/admin/organisations/'.$organisationId)
            ->assertJsonPath('data.subject_type', 'Organisation')
            ->assertJsonPath('data.subject_id', $organisationId)
            ->assertJsonPath('data.status', 'Active');

        // Deleting the notification never deletes the organisation.
        $this->deleteJson('/api/v1/admin/notifications/'.$notification->id)->assertOk();
        $this->assertDatabaseHas('organisations', ['id' => $organisationId, 'name' => 'Accra Foods Limited']);
    }

    public function test_the_detail_endpoint_is_scoped_to_the_module_that_owns_the_organisation_type(): void
    {
        $corporate = $this->organisation('Acme Corporate', Organisation::TYPE_CORPORATE);
        $school = $this->organisation('Acme School', Organisation::TYPE_SCHOOL);

        $crm = $this->staff('crm-viewer', ['customers.view']);
        $corporateDesk = $this->staff('corporate-viewer', ['corporate_orders.view']);
        $schoolDesk = $this->staff('school-viewer', ['school_accounts.view']);
        $unrelated = $this->staff('kitchen-viewer', ['production.view']);

        Sanctum::actingAs($crm);
        $this->getJson('/api/v1/admin/organisations/'.$corporate->id)
            ->assertOk()
            ->assertJsonPath('data.id', $corporate->id)
            ->assertJsonPath('data.can_view_members', true)
            ->assertJsonPath('data.owner.name', 'Owner of Acme Corporate')
            ->assertJsonPath('data.members.0.customer.name', 'Owner of Acme Corporate');
        $this->getJson('/api/v1/admin/organisations/'.$school->id)
            ->assertOk()
            ->assertJsonPath('data.id', $school->id)
            ->assertJsonPath('data.can_view_members', true);

        Sanctum::actingAs($corporateDesk);
        $this->getJson('/api/v1/admin/organisations/'.$corporate->id)
            ->assertOk()
            ->assertJsonPath('data.can_view_members', false)
            ->assertJsonPath('data.owner', null)
            ->assertJsonPath('data.members', []);
        $this->getJson('/api/v1/admin/organisations/'.$school->id)->assertForbidden();

        Sanctum::actingAs($schoolDesk);
        $this->getJson('/api/v1/admin/organisations/'.$school->id)->assertOk();
        $this->getJson('/api/v1/admin/organisations/'.$corporate->id)->assertForbidden();

        Sanctum::actingAs($unrelated);
        $this->getJson('/api/v1/admin/organisations/'.$corporate->id)->assertForbidden();
        $this->getJson('/api/v1/admin/organisations/'.$school->id)->assertForbidden();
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

    private function organisation(string $name, string $type): Organisation
    {
        static $sequence = 0;
        $sequence++;

        $owner = $this->customer('0244'.str_pad((string) (500000 + $sequence), 6, '0', STR_PAD_LEFT));

        $organisation = Organisation::create([
            'reference' => 'ORG-'.strtoupper($type).'-'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT),
            'owner_customer_id' => $owner->id,
            'name' => $name,
            'type' => $type,
            'status' => Organisation::STATUS_ACTIVE,
        ]);

        $organisation->memberships()->create([
            'customer_id' => $owner->id,
            'role' => OrganisationMembership::ROLE_OWNER,
            'status' => OrganisationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
            'approved_at' => now(),
        ]);

        $owner->forceFill(['name' => 'Owner of '.$name])->save();

        return $organisation;
    }
}
