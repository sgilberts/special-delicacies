<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerAuditLog;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\SchoolDeliveryLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesCorporateFixtures;
use Tests\TestCase;

/**
 * Phase 14 (P14.2) — school account foundation.
 *
 * Covers staff-created school accounts, the school portal, school-only roles,
 * delivery locations, cross-school isolation and the audit trail.
 */
class SchoolAccountTest extends TestCase
{
    use RefreshDatabase, CreatesCorporateFixtures;

    private function staff(): \App\Models\User
    {
        return $this->corporateStaff([
            'school_accounts.view', 'school_accounts.manage', 'school_representatives.manage',
        ]);
    }

    private function school(Customer $owner, string $name = 'Ridge International School'): Organisation
    {
        return $this->corporateOrganisation($owner, $name, OrganisationMembership::ROLE_OWNER, [
            'type' => Organisation::TYPE_SCHOOL,
        ]);
    }

    public function test_staff_create_a_school_account_with_its_owner_representative(): void
    {
        $staff = $this->staff();
        $owner = $this->corporateCustomer('0260000001');
        Sanctum::actingAs($staff);

        $response = $this->postJson('/api/v1/admin/schools', [
            'name' => 'Ridge International School',
            'owner_email' => $owner->email,
            'registration_reference' => 'GES-2026-001',
            'student_population' => 640,
            'meal_coordinator_name' => 'Ama Mensah',
            'meal_coordinator_phone' => '0244000111',
            'meal_service_notes' => 'Lunch served 12:00-13:00 in the dining hall.',
            'packaging_instructions' => 'Label each class tray.',
        ])->assertCreated();

        $school = Organisation::firstOrFail();
        $this->assertSame(Organisation::TYPE_SCHOOL, $school->type);
        $this->assertStringStartsWith('SCH-', $school->reference);
        $this->assertSame($owner->id, $school->owner_customer_id);

        $response->assertJsonPath('data.profile.registration_reference', 'GES-2026-001')
            ->assertJsonPath('data.profile.student_population', 640)
            ->assertJsonPath('data.representatives.0.role', OrganisationMembership::ROLE_OWNER);

        $this->assertDatabaseHas('school_profiles', [
            'organisation_id' => $school->id,
            'registration_reference' => 'GES-2026-001',
            'student_population' => 640,
        ]);
        $this->assertDatabaseHas('organisation_memberships', [
            'organisation_id' => $school->id,
            'customer_id' => $owner->id,
            'role' => OrganisationMembership::ROLE_OWNER,
            'status' => OrganisationMembership::STATUS_ACTIVE,
        ]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'school.account.created']);
    }

    public function test_a_school_account_needs_an_existing_customer_as_owner(): void
    {
        Sanctum::actingAs($this->staff());

        $this->postJson('/api/v1/admin/schools', [
            'name' => 'Unregistered School',
            'owner_email' => 'nobody@example.test',
        ])->assertStatus(422)->assertJsonValidationErrors('email');

        $this->assertSame(0, Organisation::where('type', Organisation::TYPE_SCHOOL)->count());
    }

    public function test_school_account_management_requires_the_staff_permission(): void
    {
        $owner = $this->corporateCustomer('0260000002');
        Sanctum::actingAs($this->corporateStaff(['weekly_menus.view']));

        $this->postJson('/api/v1/admin/schools', [
            'name' => 'Blocked School',
            'owner_email' => $owner->email,
        ])->assertForbidden();
    }

    public function test_a_representative_only_ever_reaches_their_own_school(): void
    {
        $this->staff();
        $ownerA = $this->corporateCustomer('0260000003');
        $ownerB = $this->corporateCustomer('0260000004');
        $schoolA = $this->school($ownerA, 'School A');
        $schoolB = $this->school($ownerB, 'School B');

        Sanctum::actingAs($ownerA);

        $this->getJson("/api/v1/customer/organisations/{$schoolA->id}/school")->assertOk();
        $this->getJson("/api/v1/customer/organisations/{$schoolB->id}/school")->assertNotFound();
        $this->patchJson("/api/v1/customer/organisations/{$schoolB->id}/school", ['name' => 'Hijacked'])->assertNotFound();

        $listed = collect($this->getJson('/api/v1/customer/schools')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$schoolA->id], $listed);
        $this->assertSame('School B', $schoolB->fresh()->name);
    }

    public function test_the_school_can_update_its_profile_and_add_delivery_locations(): void
    {
        $owner = $this->corporateCustomer('0260000005');
        $school = $this->school($owner);
        $zone = $this->corporateZone('35.00');

        Sanctum::actingAs($owner);

        $this->patchJson("/api/v1/customer/organisations/{$school->id}/school", [
            'meal_service_notes' => 'Two sittings: 11:30 and 12:30.',
            'meal_coordinator_name' => 'Kofi Boateng',
        ])->assertOk()->assertJsonPath('data.profile.meal_coordinator_name', 'Kofi Boateng');

        $this->postJson("/api/v1/customer/organisations/{$school->id}/school/locations", [
            'label' => 'Junior block',
            'address_line' => '12 Ridge Road',
            'city' => 'Accra',
            'delivery_zone_id' => $zone->id,
            'is_default' => true,
        ])->assertCreated()->assertJsonPath('data.is_default', true);

        $this->postJson("/api/v1/customer/organisations/{$school->id}/school/locations", [
            'label' => 'Senior block',
            'address_line' => '14 Ridge Road',
            'city' => 'Accra',
            'is_default' => true,
        ])->assertCreated();

        // Only one location may be the default.
        $this->assertSame(1, SchoolDeliveryLocation::where('organisation_id', $school->id)->where('is_default', true)->count());
        $this->assertSame('Senior block', SchoolDeliveryLocation::where('organisation_id', $school->id)->where('is_default', true)->value('label'));

        $this->assertDatabaseHas('customer_audit_logs', ['organisation_id' => $school->id, 'action' => 'school.profile_updated']);
        $this->assertSame(2, CustomerAuditLog::where('organisation_id', $school->id)->where('action', 'school.location_created')->count());
    }

    public function test_a_deactivated_location_is_retained_for_history(): void
    {
        $owner = $this->corporateCustomer('0260000006');
        $school = $this->school($owner);
        Sanctum::actingAs($owner);

        $locationId = $this->postJson("/api/v1/customer/organisations/{$school->id}/school/locations", [
            'label' => 'Annex',
            'address_line' => '3 Annex Lane',
            'city' => 'Accra',
        ])->assertCreated()->json('data.id');

        $this->deleteJson("/api/v1/customer/organisations/{$school->id}/school/locations/{$locationId}")->assertOk();

        $this->assertDatabaseHas('school_delivery_locations', ['id' => $locationId, 'is_active' => false]);
        $this->assertDatabaseHas('customer_audit_logs', ['organisation_id' => $school->id, 'action' => 'school.location_deactivated']);
    }

    public function test_a_meal_coordinator_can_maintain_the_profile_but_not_the_representatives(): void
    {
        $owner = $this->corporateCustomer('0260000007');
        $coordinator = $this->corporateCustomer('0260000008');
        $school = $this->school($owner);
        $this->addMember($school, $coordinator, OrganisationMembership::ROLE_MEAL_COORDINATOR);

        Sanctum::actingAs($coordinator);

        $this->patchJson("/api/v1/customer/organisations/{$school->id}/school", [
            'packaging_instructions' => 'Name label on every tray.',
        ])->assertOk();

        $this->postJson("/api/v1/customer/organisations/{$school->id}/school/representatives", [
            'email' => $this->corporateCustomer('0260000009')->email,
            'role' => OrganisationMembership::ROLE_SCHOOL_REPRESENTATIVE,
        ])->assertForbidden();
    }

    public function test_a_read_only_representative_cannot_change_the_school(): void
    {
        $owner = $this->corporateCustomer('0260000010');
        $reader = $this->corporateCustomer('0260000011');
        $school = $this->school($owner);
        $this->addMember($school, $reader, OrganisationMembership::ROLE_SCHOOL_REPRESENTATIVE);

        Sanctum::actingAs($reader);

        $this->getJson("/api/v1/customer/organisations/{$school->id}/school")->assertOk();
        $this->patchJson("/api/v1/customer/organisations/{$school->id}/school", ['name' => 'Renamed'])->assertForbidden();
        $this->postJson("/api/v1/customer/organisations/{$school->id}/school/locations", [
            'label' => 'Nope',
            'address_line' => '1 Nowhere',
            'city' => 'Accra',
        ])->assertForbidden();
    }

    public function test_school_roles_are_rejected_on_a_corporate_organisation(): void
    {
        $owner = $this->corporateCustomer('0260000012');
        $corporate = $this->corporateOrganisation($owner, 'Corporate Ltd');
        $person = $this->corporateCustomer('0260000013');
        Sanctum::actingAs($owner);

        $this->postJson("/api/v1/customer/organisations/{$corporate->id}/school/representatives", [
            'email' => $person->email,
            'role' => OrganisationMembership::ROLE_MEAL_COORDINATOR,
        ])->assertStatus(422);

        // The school resource itself does not exist on a corporate account.
        $this->getJson("/api/v1/customer/organisations/{$corporate->id}/school")->assertNotFound();
        $this->assertSame(0, $corporate->memberships()->where('role', OrganisationMembership::ROLE_MEAL_COORDINATOR)->count());
    }

    public function test_a_corporate_only_role_is_rejected_on_a_school(): void
    {
        $owner = $this->corporateCustomer('0260000014');
        $person = $this->corporateCustomer('0260000015');
        $school = $this->school($owner);
        Sanctum::actingAs($owner);

        $this->postJson("/api/v1/customer/organisations/{$school->id}/school/representatives", [
            'email' => $person->email,
            'role' => OrganisationMembership::ROLE_MANAGER,
        ])->assertStatus(422)->assertJsonValidationErrors('role');
    }

    public function test_staff_add_a_representative_and_change_their_role_and_status(): void
    {
        $staff = $this->staff();
        $owner = $this->corporateCustomer('0260000016');
        $person = $this->corporateCustomer('0260000017');
        $school = $this->school($owner);

        Sanctum::actingAs($staff);

        $membershipId = $this->postJson("/api/v1/admin/schools/{$school->id}/representatives", [
            'email' => $person->email,
            'role' => OrganisationMembership::ROLE_MEAL_COORDINATOR,
        ])->assertCreated()->assertJsonPath('data.role', OrganisationMembership::ROLE_MEAL_COORDINATOR)->json('data.id');

        $this->patchJson("/api/v1/admin/schools/{$school->id}/representatives/{$membershipId}/role", [
            'role' => OrganisationMembership::ROLE_SCHOOL_ADMINISTRATOR,
        ])->assertOk()->assertJsonPath('data.role', OrganisationMembership::ROLE_SCHOOL_ADMINISTRATOR);

        $this->patchJson("/api/v1/admin/schools/{$school->id}/representatives/{$membershipId}/status", [
            'status' => OrganisationMembership::STATUS_SUSPENDED,
        ])->assertOk()->assertJsonPath('data.status', OrganisationMembership::STATUS_SUSPENDED);

        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'school.representative_added']);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'school.representative_role_changed']);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'school.representative_status_changed']);
    }

    public function test_the_school_owner_cannot_be_re_roled_or_suspended_from_the_representative_endpoints(): void
    {
        $owner = $this->corporateCustomer('0260000018');
        $admin = $this->corporateCustomer('0260000019');
        $school = $this->school($owner);
        $this->addMember($school, $admin, OrganisationMembership::ROLE_SCHOOL_ADMINISTRATOR);
        $ownerMembership = $school->memberships()->where('customer_id', $owner->id)->firstOrFail();

        Sanctum::actingAs($admin);

        $this->patchJson("/api/v1/customer/organisations/{$school->id}/school/representatives/{$ownerMembership->id}/role", [
            'role' => OrganisationMembership::ROLE_SCHOOL_REPRESENTATIVE,
        ])->assertStatus(422);

        $this->patchJson("/api/v1/customer/organisations/{$school->id}/school/representatives/{$ownerMembership->id}/status", [
            'status' => OrganisationMembership::STATUS_SUSPENDED,
        ])->assertStatus(422);

        $this->assertSame(OrganisationMembership::ROLE_OWNER, $ownerMembership->fresh()->role);
        $this->assertSame(OrganisationMembership::STATUS_ACTIVE, $ownerMembership->fresh()->status);
    }

    public function test_staff_can_suspend_a_school_account_and_the_school_then_reads_only_its_own_view(): void
    {
        $staff = $this->staff();
        $owner = $this->corporateCustomer('0260000020');
        $school = $this->school($owner);

        Sanctum::actingAs($staff);
        $this->patchJson("/api/v1/admin/schools/{$school->id}/status", ['status' => Organisation::STATUS_SUSPENDED])
            ->assertOk()
            ->assertJsonPath('data.status', Organisation::STATUS_SUSPENDED);

        Sanctum::actingAs($owner);
        $this->getJson("/api/v1/customer/organisations/{$school->id}/school")->assertOk();
        $this->patchJson("/api/v1/customer/organisations/{$school->id}/school", ['name' => 'Still Mine'])->assertForbidden();
    }
}
