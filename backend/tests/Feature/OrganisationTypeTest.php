<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerAuditLog;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 11B.5 — organisation classification (corporate/school).
 */
class OrganisationTypeTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_create_a_corporate_organisation_by_default(): void
    {
        $owner = $this->customer('0203000001');
        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/customer/organisations', ['name' => 'Amina Catering'])
            ->assertCreated()
            ->assertJsonPath('data.type', Organisation::TYPE_CORPORATE);

        $this->assertDatabaseHas('organisations', ['name' => 'Amina Catering', 'type' => 'corporate']);
    }

    public function test_customer_can_create_a_school_organisation(): void
    {
        $owner = $this->customer('0203000002');
        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/customer/organisations', ['name' => 'Ridge International School', 'type' => 'school'])
            ->assertCreated()
            ->assertJsonPath('data.type', 'school');

        $organisation = Organisation::firstOrFail();
        $this->assertSame(Organisation::TYPE_SCHOOL, $organisation->type);
        $this->assertDatabaseHas('customer_audit_logs', [
            'organisation_id' => $organisation->id,
            'action' => 'organisation.created',
        ]);
        $this->assertSame($owner->id, $organisation->owner_customer_id);
    }

    public function test_unsupported_organisation_type_is_rejected_on_create(): void
    {
        Sanctum::actingAs($this->customer('0203000002'));

        $this->postJson('/api/v1/customer/organisations', ['name' => 'Charity Group', 'type' => 'charity'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');

        $this->assertSame(0, Organisation::count());
    }

    public function test_unsupported_organisation_type_is_rejected_on_update(): void
    {
        $owner = $this->customer('0203000003');
        $organisation = $this->createOrganisation($owner);
        Sanctum::actingAs($owner);

        $this->patchJson("/api/v1/customer/organisations/{$organisation->id}", ['type' => 'government'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');

        $this->assertSame(Organisation::TYPE_CORPORATE, $organisation->fresh()->type);
    }

    public function test_owner_and_administrator_can_change_the_organisation_type(): void
    {
        $owner = $this->customer('0203000004');
        $administrator = $this->customer('0203000005');
        $organisation = $this->createOrganisation($owner);
        $organisation->memberships()->create(['customer_id' => $administrator->id, 'role' => OrganisationMembership::ROLE_ADMINISTRATOR, 'status' => OrganisationMembership::STATUS_ACTIVE, 'joined_at' => now()]);

        Sanctum::actingAs($owner);
        $this->patchJson("/api/v1/customer/organisations/{$organisation->id}", ['type' => 'school'])
            ->assertOk()
            ->assertJsonPath('data.type', 'school');
        $this->assertSame('school', $organisation->fresh()->type);

        Sanctum::actingAs($administrator);
        $this->patchJson("/api/v1/customer/organisations/{$organisation->id}", ['type' => 'corporate'])
            ->assertOk()
            ->assertJsonPath('data.type', 'corporate');
        $this->assertSame('corporate', $organisation->fresh()->type);

        $this->assertSame(2, CustomerAuditLog::where('organisation_id', $organisation->id)
            ->where('action', 'organisation.profile_updated')
            ->count());
    }

    public function test_ordinary_member_and_outsider_cannot_change_the_organisation_type(): void
    {
        $owner = $this->customer('0203000006');
        $member = $this->customer('0203000007');
        $outsider = $this->customer('0203000008');
        $organisation = $this->createOrganisation($owner);
        $organisation->memberships()->create(['customer_id' => $member->id, 'role' => OrganisationMembership::ROLE_MEMBER, 'status' => OrganisationMembership::STATUS_ACTIVE, 'joined_at' => now()]);

        Sanctum::actingAs($member);
        $this->patchJson("/api/v1/customer/organisations/{$organisation->id}", ['type' => 'school'])->assertForbidden();

        Sanctum::actingAs($outsider);
        $this->patchJson("/api/v1/customer/organisations/{$organisation->id}", ['type' => 'school'])->assertNotFound();

        $this->assertSame(Organisation::TYPE_CORPORATE, $organisation->fresh()->type);
    }

    public function test_changing_the_type_preserves_memberships_and_other_profile_fields(): void
    {
        $owner = $this->customer('0203000009');
        $member = $this->customer('0203000010');
        $organisation = $this->createOrganisation($owner, 'Preserved Business');
        $organisation->memberships()->create(['customer_id' => $member->id, 'role' => OrganisationMembership::ROLE_MANAGER, 'status' => OrganisationMembership::STATUS_ACTIVE, 'joined_at' => now()]);
        Sanctum::actingAs($owner);

        $this->patchJson("/api/v1/customer/organisations/{$organisation->id}", ['type' => 'school'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Preserved Business');

        $this->assertSame(2, $organisation->memberships()->count());
        $this->assertDatabaseHas('organisation_memberships', [
            'organisation_id' => $organisation->id,
            'customer_id' => $member->id,
            'role' => OrganisationMembership::ROLE_MANAGER,
            'status' => OrganisationMembership::STATUS_ACTIVE,
        ]);
        $this->assertSame($owner->id, $organisation->fresh()->owner_customer_id);
    }

    public function test_existing_organisation_without_a_stored_type_reads_as_corporate(): void
    {
        $owner = $this->customer('0203000011');
        // Simulates a row written before the classification column existed: the
        // additive migration's default applies and the API must not break.
        $id = DB::table('organisations')->insertGetId([
            'reference' => 'ORG-LEGACY0001',
            'owner_customer_id' => $owner->id,
            'name' => 'Legacy Organisation',
            'status' => Organisation::STATUS_ACTIVE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        OrganisationMembership::create([
            'organisation_id' => $id,
            'customer_id' => $owner->id,
            'role' => OrganisationMembership::ROLE_OWNER,
            'status' => OrganisationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);
        Sanctum::actingAs($owner);

        $this->getJson("/api/v1/customer/organisations/{$id}")
            ->assertOk()
            ->assertJsonPath('data.type', 'corporate');
    }

    public function test_organisation_list_exposes_the_classification(): void
    {
        $owner = $this->customer('0203000012');
        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/customer/organisations', ['name' => 'School One', 'type' => 'school'])->assertCreated();
        $this->postJson('/api/v1/customer/organisations', ['name' => 'Company One'])->assertCreated();

        $types = collect($this->getJson('/api/v1/customer/organisations')->assertOk()->json('data'))
            ->pluck('type', 'name')
            ->all();

        $this->assertSame(['School One' => 'school', 'Company One' => 'corporate'], $types);
    }

    private function customer(string $phone): Customer
    {
        static $number = 0;
        $number++;

        return Customer::create([
            'name' => 'Customer '.$number,
            'phone' => $phone,
            'email' => "customer{$number}@example.test",
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ]);
    }

    private function createOrganisation(Customer $owner, string $name = 'Example Organisation'): Organisation
    {
        $organisation = Organisation::create([
            'reference' => 'ORG-'.strtoupper(bin2hex(random_bytes(8))),
            'owner_customer_id' => $owner->id,
            'name' => $name,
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
}
