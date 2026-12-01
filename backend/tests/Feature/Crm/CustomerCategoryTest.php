<?php

namespace Tests\Feature\Crm;

use App\Models\AdminAuditLog;
use App\Models\CustomerAuditLog;
use App\Models\CustomerCategoryAssignment;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Phase 20 — decision C1 (owner approved): several categories per customer and
 * `individual` stored explicitly rather than implied.
 */
class CustomerCategoryTest extends TestCase
{
    use CreatesCrmFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_the_five_approved_categories_are_seeded_and_individual_is_explicit(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/crm/categories')
            ->assertOk()
            ->assertJsonPath('data.0.slug', 'individual')
            ->assertJsonCount(5, 'data');
    }

    public function test_a_new_customer_account_holds_an_explicit_individual_assignment(): void
    {
        $customer = $this->customer('0244001001');

        $this->assertSame(1, CustomerCategoryAssignment::query()->where('customer_id', $customer->id)->count());
        $this->assertSame('individual', CustomerCategoryAssignment::query()
            ->where('customer_id', $customer->id)->first()->category->slug);
    }

    public function test_self_registration_records_the_individual_category(): void
    {
        $this->postJson('/api/v1/customers/register', [
            'name' => 'Ama Serwaa',
            'phone' => '0244001002',
            'email' => 'ama@example.test',
            'password' => 'correct-horse-2026',
            'password_confirmation' => 'correct-horse-2026',
        ])->assertCreated();

        $customer = \App\Models\Customer::query()->where('phone', '0244001002')->firstOrFail();

        $this->assertTrue($customer->categoryAssignments()->whereHas('category', fn ($query) => $query->where('slug', 'individual'))->exists());
    }

    public function test_an_administratively_created_customer_holds_the_individual_category(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum')
            ->postJson('/api/v1/admin/customers', ['name' => 'Kofi Mensah', 'phone' => '0244001003', 'email' => 'kofi1003@example.test'])
            ->assertCreated();

        // The phone is stored normalized by the customer service.
        $customer = \App\Models\Customer::query()->where('email', 'kofi1003@example.test')->firstOrFail();

        $this->assertTrue($customer->categoryAssignments()->whereHas('category', fn ($query) => $query->where('slug', 'individual'))->exists());
    }

    public function test_a_customer_may_hold_several_categories_and_the_change_is_audited(): void
    {
        $customer = $this->customer('0244001004');
        $actor = $this->superAdmin();

        $this->actingAs($actor, 'sanctum')
            ->postJson('/api/v1/admin/crm/customers/'.$customer->id.'/categories', ['category' => 'vip'])
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertTrue(CustomerCategoryAssignment::query()
            ->where('customer_id', $customer->id)->whereHas('category', fn ($query) => $query->where('slug', 'vip'))->exists());

        $this->assertTrue(CustomerAuditLog::query()
            ->where('customer_id', $customer->id)->where('action', 'customer.category.assigned')->exists());
        $this->assertTrue(AdminAuditLog::query()->where('action', 'customer.category.assigned')->exists());
    }

    public function test_assigning_the_same_category_twice_does_not_duplicate_it(): void
    {
        $customer = $this->customer('0244001005');
        $actor = $this->superAdmin();

        $this->actingAs($actor, 'sanctum')
            ->postJson('/api/v1/admin/crm/customers/'.$customer->id.'/categories', ['category' => 'vip'])->assertOk();
        $this->actingAs($actor, 'sanctum')
            ->postJson('/api/v1/admin/crm/customers/'.$customer->id.'/categories', ['category' => 'vip'])->assertOk();

        $this->assertSame(2, CustomerCategoryAssignment::query()->where('customer_id', $customer->id)->count());
    }

    public function test_an_unknown_category_is_rejected(): void
    {
        $customer = $this->customer('0244001006');

        $this->actingAs($this->superAdmin(), 'sanctum')
            ->postJson('/api/v1/admin/crm/customers/'.$customer->id.'/categories', ['category' => 'platinum'])
            ->assertStatus(422);
    }

    public function test_the_last_category_cannot_be_removed(): void
    {
        $customer = $this->customer('0244001007');

        $this->actingAs($this->superAdmin(), 'sanctum')
            ->deleteJson('/api/v1/admin/crm/customers/'.$customer->id.'/categories/individual')
            ->assertStatus(409);

        $this->assertSame(1, CustomerCategoryAssignment::query()->where('customer_id', $customer->id)->count());
    }

    public function test_a_category_can_be_removed_when_another_remains(): void
    {
        $customer = $this->customer('0244001008');
        $actor = $this->superAdmin();

        $this->actingAs($actor, 'sanctum')
            ->postJson('/api/v1/admin/crm/customers/'.$customer->id.'/categories', ['category' => 'vip'])->assertOk();

        $this->actingAs($actor, 'sanctum')
            ->deleteJson('/api/v1/admin/crm/customers/'.$customer->id.'/categories/individual')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->assertTrue(CustomerAuditLog::query()
            ->where('customer_id', $customer->id)->where('action', 'customer.category.removed')->exists());
    }

    public function test_category_management_requires_its_own_permission(): void
    {
        $customer = $this->customer('0244001009');
        $viewer = $this->staffWith(['crm.view']);

        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/v1/admin/crm/customers/'.$customer->id.'/categories', ['category' => 'vip'])
            ->assertForbidden();

        $this->actingAs($this->staffWith([]), 'sanctum')
            ->getJson('/api/v1/admin/crm/customers/'.$customer->id)
            ->assertForbidden();
    }

    public function test_categories_are_not_derived_from_organisation_type(): void
    {
        $owner = $this->customer('0244001010');
        $organisation = \App\Models\Organisation::create([
            'reference' => 'ORG-CRM-01',
            'owner_customer_id' => $owner->id,
            'name' => 'Corporate Client',
            'type' => \App\Models\Organisation::TYPE_CORPORATE,
            'status' => \App\Models\Organisation::STATUS_ACTIVE,
        ]);
        $organisation->memberships()->create([
            'customer_id' => $owner->id,
            'role' => \App\Models\OrganisationMembership::ROLE_OWNER,
            'status' => \App\Models\OrganisationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/crm/customers/'.$owner->id)
            ->assertOk()
            ->assertJsonPath('data.customer.categories.0.slug', 'individual')
            ->assertJsonCount(1, 'data.customer.categories');
    }
}
