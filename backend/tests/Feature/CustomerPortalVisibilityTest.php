<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Corporate and school portal visibility and the server-side boundary that
 * backs it. Hiding a navigation tile is never the protection.
 */
class CustomerPortalVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_individual_customer_has_no_organisation_portals(): void
    {
        $customer = $this->customer('0207000101');
        Sanctum::actingAs($customer);

        $this->getJson('/api/v1/customer/portals')
            ->assertOk()
            ->assertJsonPath('data.corporate', false)
            ->assertJsonPath('data.school', false);
    }

    public function test_corporate_school_and_dual_affiliations_expose_only_their_own_portals(): void
    {
        $customer = $this->customer('0207000102');
        $corporate = $this->organisation($customer, Organisation::TYPE_CORPORATE);
        $school = $this->organisation($customer, Organisation::TYPE_SCHOOL);

        Sanctum::actingAs($customer);

        $this->getJson('/api/v1/customer/portals')
            ->assertOk()
            ->assertJsonPath('data.corporate', true)
            ->assertJsonPath('data.school', true);

        // The corporate dashboard no longer lists a school organisation.
        $this->getJson('/api/v1/customer/corporate')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $corporate->id);

        $this->getJson('/api/v1/customer/schools')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $school->id);
    }

    public function test_a_school_only_customer_sees_only_the_school_portal(): void
    {
        $customer = $this->customer('0207000103');
        $this->organisation($customer, Organisation::TYPE_SCHOOL);
        Sanctum::actingAs($customer);

        $this->getJson('/api/v1/customer/portals')
            ->assertOk()
            ->assertJsonPath('data.corporate', false)
            ->assertJsonPath('data.school', true);
    }

    public function test_inactive_or_removed_affiliations_do_not_grant_portal_access(): void
    {
        $customer = $this->customer('0207000104');
        $this->organisation($customer, Organisation::TYPE_CORPORATE, OrganisationMembership::STATUS_SUSPENDED);
        $this->organisation($customer, Organisation::TYPE_SCHOOL, OrganisationMembership::STATUS_REMOVED);
        Sanctum::actingAs($customer);

        $this->getJson('/api/v1/customer/portals')
            ->assertOk()
            ->assertJsonPath('data.corporate', false)
            ->assertJsonPath('data.school', false);
    }

    public function test_a_school_representative_cannot_reach_the_corporate_surface(): void
    {
        $customer = $this->customer('0207000105');
        $school = $this->organisation($customer, Organisation::TYPE_SCHOOL, OrganisationMembership::STATUS_ACTIVE, OrganisationMembership::ROLE_SCHOOL_ADMINISTRATOR);
        Sanctum::actingAs($customer);

        $this->getJson("/api/v1/customer/organisations/{$school->id}/weekly-menus")->assertNotFound();
        $this->getJson("/api/v1/customer/organisations/{$school->id}/corporate-orders")->assertNotFound();
    }

    public function test_a_corporate_representative_cannot_reach_the_school_surface(): void
    {
        $customer = $this->customer('0207000106');
        $corporate = $this->organisation($customer, Organisation::TYPE_CORPORATE);
        Sanctum::actingAs($customer);

        // School-only records sit behind EnsureSchoolOrganisation, which returns a
        // 404 before any permission check for a corporate organisation.
        $this->getJson("/api/v1/customer/organisations/{$corporate->id}/school/students")->assertNotFound();
        $this->postJson("/api/v1/customer/organisations/{$corporate->id}/school/meal-groups", [])->assertNotFound();
        // The corporate surface itself stays reachable for its own representative.
        $this->getJson("/api/v1/customer/organisations/{$corporate->id}/weekly-menus")->assertOk();
    }

    private function customer(string $phone): Customer
    {
        $customer = Customer::create([
            'name' => 'Portal Customer '.$phone,
            'phone' => $phone,
            'email' => $phone.'@example.test',
            'password' => 'portal-password-2026',
            'is_active' => true,
        ]);
        // Corporate/school routes require a fully verified account.
        $customer->forceFill(['email_verified_at' => now(), 'phone_verified_at' => now()])->save();

        return $customer;
    }

    private function organisation(
        Customer $owner,
        string $type,
        string $membershipStatus = OrganisationMembership::STATUS_ACTIVE,
        string $role = OrganisationMembership::ROLE_OWNER,
    ): Organisation {
        $organisation = Organisation::create([
            'reference' => 'ORG-'.Str::upper(Str::random(8)),
            'owner_customer_id' => $owner->id,
            'name' => Str::headline($type).' Organisation '.Str::random(4),
            'type' => $type,
            'status' => Organisation::STATUS_ACTIVE,
        ]);
        $organisation->memberships()->create([
            'customer_id' => $owner->id,
            'role' => $role,
            'status' => $membershipStatus,
            'joined_at' => now(),
        ]);

        return $organisation;
    }
}
