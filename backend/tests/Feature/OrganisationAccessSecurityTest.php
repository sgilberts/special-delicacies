<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\OrganisationMembership;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 11B.5 Task C — customer/organisation access integration.
 *
 * These tests pin the existing separation rather than changing it: membership
 * scoping, administrator limits, invitation single-use and the staff/customer
 * authentication boundary.
 */
class OrganisationAccessSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_ordinary_member_can_view_but_not_manage_the_organisation(): void
    {
        $owner = $this->customer('0201400001');
        $member = $this->customer('0201400002');
        $organisation = $this->organisation($owner, 'corporate');
        $this->join($organisation, $member, OrganisationMembership::ROLE_MEMBER);
        Sanctum::actingAs($member);

        $this->getJson("/api/v1/customer/organisations/{$organisation->id}")->assertOk();
        $this->getJson("/api/v1/customer/organisations/{$organisation->id}/members")->assertOk();
        $this->patchJson("/api/v1/customer/organisations/{$organisation->id}", ['name' => 'Renamed'])->assertForbidden();
        $this->getJson("/api/v1/customer/organisations/{$organisation->id}/invitations")->assertForbidden();

        $this->assertSame('Organisation', $organisation->fresh()->name);
    }

    public function test_administrator_manages_the_profile_but_not_the_organisation_status(): void
    {
        $owner = $this->customer('0201400003');
        $administrator = $this->customer('0201400004');
        $organisation = $this->organisation($owner, 'school');
        $this->join($organisation, $administrator, OrganisationMembership::ROLE_ADMINISTRATOR);
        Sanctum::actingAs($administrator);

        $this->patchJson("/api/v1/customer/organisations/{$organisation->id}", ['name' => 'Renamed School'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Renamed School');
        $this->patchJson("/api/v1/customer/organisations/{$organisation->id}/status", ['status' => 'suspended'])
            ->assertForbidden();

        $this->assertSame(Organisation::STATUS_ACTIVE, $organisation->fresh()->status);
    }

    public function test_cross_organisation_access_is_rejected(): void
    {
        $ownerA = $this->customer('0201400005');
        $ownerB = $this->customer('0201400006');
        $organisationA = $this->organisation($ownerA, 'corporate');
        $organisationB = $this->organisation($ownerB, 'school');
        Sanctum::actingAs($ownerB);

        $this->getJson("/api/v1/customer/organisations/{$organisationA->id}")->assertNotFound();
        $this->getJson("/api/v1/customer/organisations/{$organisationA->id}/members")->assertNotFound();
        $this->patchJson("/api/v1/customer/organisations/{$organisationA->id}", ['type' => 'school'])->assertNotFound();

        $this->assertSame('corporate', $organisationA->fresh()->type);
        $this->assertSame($organisationB->id, Organisation::query()->where('owner_customer_id', $ownerB->id)->value('id'));
    }

    public function test_accepted_invitation_cannot_be_used_again(): void
    {
        $owner = $this->customer('0201400007');
        $invitee = $this->customer('0201400008');
        $organisation = $this->organisation($owner, 'corporate');
        $invitation = $this->invitation($organisation, $owner, $invitee);
        Sanctum::actingAs($invitee);

        $this->postJson("/api/v1/customer/invitations/{$invitation->id}/accept")->assertOk();
        $this->postJson("/api/v1/customer/invitations/{$invitation->id}/accept")->assertStatus(409);

        $this->assertSame(OrganisationInvitation::STATUS_ACCEPTED, $invitation->fresh()->status);
        $this->assertSame(1, $organisation->memberships()->where('customer_id', $invitee->id)->count());
    }

    public function test_cancelled_invitation_cannot_be_accepted_later(): void
    {
        $owner = $this->customer('0201400009');
        $invitee = $this->customer('0201400010');
        $organisation = $this->organisation($owner, 'school');
        $invitation = $this->invitation($organisation, $owner, $invitee);
        $invitation->forceFill([
            'status' => OrganisationInvitation::STATUS_CANCELLED,
            'cancelled_at' => now(),
        ])->save();
        Sanctum::actingAs($invitee);

        $this->postJson("/api/v1/customer/invitations/{$invitation->id}/accept")->assertStatus(409);
        $this->assertSame(0, $organisation->memberships()->where('customer_id', $invitee->id)->count());
    }

    public function test_expired_invitation_remains_invalid(): void
    {
        $owner = $this->customer('0201400011');
        $invitee = $this->customer('0201400012');
        $organisation = $this->organisation($owner, 'corporate');
        $invitation = $this->invitation($organisation, $owner, $invitee, now()->subDay());
        Sanctum::actingAs($invitee);

        $this->postJson("/api/v1/customer/invitations/{$invitation->id}/accept")->assertStatus(410);

        $this->assertSame(OrganisationInvitation::STATUS_EXPIRED, $invitation->fresh()->status);
        $this->assertSame(0, $organisation->memberships()->where('customer_id', $invitee->id)->count());
    }

    public function test_invitation_for_another_customer_is_not_disclosed(): void
    {
        $owner = $this->customer('0201400013');
        $invitee = $this->customer('0201400014');
        $outsider = $this->customer('0201400015');
        $organisation = $this->organisation($owner, 'school');
        $invitation = $this->invitation($organisation, $owner, $invitee);
        Sanctum::actingAs($outsider);

        $this->postJson("/api/v1/customer/invitations/{$invitation->id}/accept")->assertNotFound();

        $this->assertSame(OrganisationInvitation::STATUS_PENDING, $invitation->fresh()->status);
    }

    public function test_staff_session_cannot_act_as_a_customer(): void
    {
        $staff = User::create([
            'name' => 'Staff User',
            'email' => 'org-staff@example.test',
            'password' => bcrypt('secret'),
            'is_active' => true,
        ]);
        $staff->roles()->attach(Role::create(['name' => 'Org Staff', 'slug' => 'org-staff-'.uniqid()]));
        Sanctum::actingAs($staff);

        $this->getJson('/api/v1/customer/organisations')->assertForbidden();
        $this->getJson('/api/v1/customer/profile')->assertForbidden();
    }

    public function test_customer_session_cannot_reach_staff_administration(): void
    {
        Sanctum::actingAs($this->customer('0201400016'));

        $this->getJson('/api/v1/admin/customers')->assertForbidden();
        $this->getJson('/api/v1/user')->assertForbidden();
    }

    private function organisation(Customer $owner, ?string $type): Organisation
    {
        $organisation = Organisation::create([
            'reference' => 'ORG-'.uniqid(),
            'owner_customer_id' => $owner->id,
            'name' => 'Organisation',
            'type' => $type,
            'status' => Organisation::STATUS_ACTIVE,
        ]);
        $this->join($organisation, $owner, OrganisationMembership::ROLE_OWNER);

        return $organisation;
    }

    private function join(Organisation $organisation, Customer $customer, string $role): OrganisationMembership
    {
        return $organisation->memberships()->create([
            'customer_id' => $customer->id,
            'role' => $role,
            'status' => OrganisationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
            'approved_at' => now(),
        ]);
    }

    private function invitation(Organisation $organisation, Customer $inviter, Customer $invitee, $expiresAt = null): OrganisationInvitation
    {
        return OrganisationInvitation::create([
            'organisation_id' => $organisation->id,
            'customer_id' => $invitee->id,
            'invited_by' => $inviter->id,
            'status' => OrganisationInvitation::STATUS_PENDING,
            'expires_at' => $expiresAt ?? now()->addDays(7),
        ]);
    }

    private function customer(string $phone): Customer
    {
        static $number = 0;
        $number++;

        return Customer::create([
            'name' => 'Customer '.$number,
            'phone' => $phone,
            'email' => "orgaccess{$number}@example.test",
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ]);
    }
}
