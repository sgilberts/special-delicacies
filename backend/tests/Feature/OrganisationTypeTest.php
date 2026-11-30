<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 11B.5 Task A — organisation classification (corporate / school).
 */
class OrganisationTypeTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_create_a_corporate_organisation(): void
    {
        Sanctum::actingAs($this->customer('0201200001'));

        $this->postJson('/api/v1/customer/organisations', ['name' => 'Accra Foods Ltd', 'type' => 'corporate'])
            ->assertCreated()
            ->assertJsonPath('data.type', 'corporate');

        $this->assertDatabaseHas('organisations', ['name' => 'Accra Foods Ltd', 'type' => 'corporate']);
    }

    public function test_customer_can_create_a_school_organisation(): void
    {
        Sanctum::actingAs($this->customer('0201200002'));

        $this->postJson('/api/v1/customer/organisations', ['name' => 'St Marys Academy', 'type' => 'school'])
            ->assertCreated()
            ->assertJsonPath('data.type', 'school');

        $this->assertDatabaseHas('organisations', ['name' => 'St Marys Academy', 'type' => 'school']);
    }

    public function test_unsupported_organisation_type_is_rejected(): void
    {
        Sanctum::actingAs($this->customer('0201200003'));

        $this->postJson('/api/v1/customer/organisations', ['name' => 'Charity Group', 'type' => 'charity'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');

        $this->assertDatabaseMissing('organisations', ['name' => 'Charity Group']);
    }

    public function test_organisation_type_is_optional_and_existing_records_keep_working(): void
    {
        $owner = $this->customer('0201200004');
        $legacy = Organisation::create([
            'reference' => 'ORG-LEGACY-0001',
            'owner_customer_id' => $owner->id,
            'name' => 'Pre-11B.5 Business',
            'status' => Organisation::STATUS_ACTIVE,
        ]);
        $legacy->memberships()->create([
            'customer_id' => $owner->id,
            'role' => OrganisationMembership::ROLE_OWNER,
            'status' => OrganisationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
            'approved_at' => now(),
        ]);
        Sanctum::actingAs($owner);

        $this->getJson("/api/v1/customer/organisations/{$legacy->id}")
            ->assertOk()
            ->assertJsonPath('data.type', null)
            ->assertJsonPath('data.role', 'owner');

        $this->getJson('/api/v1/customer/organisations')
            ->assertOk()
            ->assertJsonPath('data.0.type', null);

        $this->assertSame(1, $legacy->memberships()->count());
    }

    public function test_owner_can_change_the_organisation_type(): void
    {
        $owner = $this->customer('0201200005');
        $organisation = $this->organisation($owner, 'corporate');
        Sanctum::actingAs($owner);

        $this->patchJson("/api/v1/customer/organisations/{$organisation->id}", ['type' => 'school'])
            ->assertOk()
            ->assertJsonPath('data.type', 'school');

        $this->assertSame('school', $organisation->fresh()->type);
        $this->assertDatabaseHas('customer_audit_logs', [
            'organisation_id' => $organisation->id,
            'action' => 'organisation.profile_updated',
        ]);
    }

    public function test_administrator_can_change_the_organisation_type(): void
    {
        $owner = $this->customer('0201200006');
        $administrator = $this->customer('0201200007');
        $organisation = $this->organisation($owner, 'corporate');
        $this->member($organisation, $administrator, OrganisationMembership::ROLE_ADMINISTRATOR);
        Sanctum::actingAs($administrator);

        $this->patchJson("/api/v1/customer/organisations/{$organisation->id}", ['type' => 'school'])
            ->assertOk()
            ->assertJsonPath('data.type', 'school');
    }

    public function test_ordinary_member_cannot_change_the_organisation_type(): void
    {
        $owner = $this->customer('0201200008');
        $member = $this->customer('0201200009');
        $organisation = $this->organisation($owner, 'corporate');
        $this->member($organisation, $member, OrganisationMembership::ROLE_MEMBER);
        Sanctum::actingAs($member);

        $this->patchJson("/api/v1/customer/organisations/{$organisation->id}", ['type' => 'school'])
            ->assertForbidden();

        $this->assertSame('corporate', $organisation->fresh()->type);
    }

    public function test_outsider_cannot_change_the_organisation_type(): void
    {
        $owner = $this->customer('0201200010');
        $outsider = $this->customer('0201200011');
        $organisation = $this->organisation($owner, 'school');
        Sanctum::actingAs($outsider);

        $this->patchJson("/api/v1/customer/organisations/{$organisation->id}", ['type' => 'corporate'])
            ->assertNotFound();

        $this->assertSame('school', $organisation->fresh()->type);
    }

    public function test_unsupported_type_is_rejected_on_update(): void
    {
        $owner = $this->customer('0201200012');
        $organisation = $this->organisation($owner, 'corporate');
        Sanctum::actingAs($owner);

        $this->patchJson("/api/v1/customer/organisations/{$organisation->id}", ['type' => 'hospital'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');

        $this->assertSame('corporate', $organisation->fresh()->type);
    }

    private function organisation(Customer $owner, ?string $type): Organisation
    {
        $organisation = Organisation::create([
            'reference' => 'ORG-'.uniqid(),
            'owner_customer_id' => $owner->id,
            'name' => 'Organisation '.uniqid(),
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

        return $organisation;
    }

    private function member(Organisation $organisation, Customer $customer, string $role): OrganisationMembership
    {
        return $organisation->memberships()->create([
            'customer_id' => $customer->id,
            'role' => $role,
            'status' => OrganisationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
            'approved_at' => now(),
        ]);
    }

    private function customer(string $phone): Customer
    {
        static $number = 0;
        $number++;

        return Customer::create([
            'name' => 'Customer '.$number,
            'phone' => $phone,
            'email' => "orgtype{$number}@example.test",
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ]);
    }
}
