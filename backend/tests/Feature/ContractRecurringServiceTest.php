<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\Permission;
use App\Models\RecurringServiceOccurrence;
use App\Models\RecurringServicePlan;
use App\Models\Role;
use App\Models\ServiceContract;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 26 — contracts, recurring meal plans and scheduled service occurrences.
 */
class ContractRecurringServiceTest extends TestCase
{
    use RefreshDatabase;

    private const CONTRACT_PERMISSIONS = [
        'contracts.view', 'contracts.manage', 'contracts.approve', 'contracts.amend',
        'recurring_meals.view', 'recurring_meals.manage', 'recurring_meals.confirm', 'recurring_meals.generate',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed', ['--class' => 'RoleAndPermissionSeeder']);
    }

    public function test_contract_lifecycle_requires_independent_approval_and_records_history(): void
    {
        $author = $this->staff();
        $approver = $this->staff();
        $organisation = $this->organisation($this->customer('0244000101'));

        Sanctum::actingAs($author);

        $contract = $this->createContract($organisation);
        $this->assertSame(ServiceContract::STATUS_DRAFT, $contract->status);

        $plan = $this->createPlan($contract);
        $this->assertSame(RecurringServicePlan::STATUS_DRAFT, $plan->status);

        $this->postJson("/api/v1/admin/contracts/{$contract->id}/submit")->assertOk();

        // The submitter cannot approve their own contract.
        $this->postJson("/api/v1/admin/contracts/{$contract->id}/approve")
            ->assertStatus(422)
            ->assertJsonPath('message', 'A contract must be approved by someone other than the person who submitted it.');

        Sanctum::actingAs($approver);

        $this->postJson("/api/v1/admin/contracts/{$contract->id}/approve")->assertOk();
        $this->postJson("/api/v1/admin/contracts/{$contract->id}/activate")->assertOk();
        $this->postJson("/api/v1/admin/recurring-plans/{$plan->id}/activate")->assertOk();

        $contract->refresh();
        $this->assertSame(ServiceContract::STATUS_ACTIVE, $contract->status);
        $this->assertNotNull($contract->activated_at);
        $this->assertSame($approver->id, $contract->approved_by);

        $actions = $contract->events()->pluck('action')->all();
        $this->assertContains('created', $actions);
        $this->assertContains('status_submitted', $actions);
        $this->assertContains('status_approved', $actions);
        $this->assertContains('status_active', $actions);
    }

    public function test_occurrence_generation_is_idempotent_and_never_duplicates(): void
    {
        [$contract, $plan, $date] = $this->activeContractWithPlan();

        Sanctum::actingAs($this->staff());

        $first = $this->postJson("/api/v1/admin/recurring-plans/{$plan->id}/generate", [
            'from' => $date->toDateString(),
            'to' => $date->toDateString(),
        ])->assertOk();

        $this->assertSame(1, $first->json('data.created'));
        $this->assertSame(0, $first->json('data.skipped'));

        $second = $this->postJson("/api/v1/admin/recurring-plans/{$plan->id}/generate", [
            'from' => $date->toDateString(),
            'to' => $date->toDateString(),
        ])->assertOk();

        $this->assertSame(0, $second->json('data.created'));
        $this->assertSame(1, $second->json('data.skipped'));

        $this->assertSame(1, RecurringServiceOccurrence::where('recurring_service_plan_id', $plan->id)->count());
    }

    public function test_quantity_confirmation_preserves_history_and_enforces_the_agreed_minimum(): void
    {
        [$contract, $plan, $date] = $this->activeContractWithPlan(['min_quantity' => 20, 'max_quantity' => 80]);

        Sanctum::actingAs($this->staff());
        $this->postJson("/api/v1/admin/recurring-plans/{$plan->id}/generate", [
            'from' => $date->toDateString(), 'to' => $date->toDateString(),
        ])->assertOk();

        $occurrence = RecurringServiceOccurrence::firstOrFail();

        $this->postJson("/api/v1/admin/recurring-occurrences/{$occurrence->id}/confirm", [
            'confirmed_quantity' => 10,
        ])->assertStatus(422);

        $this->postJson("/api/v1/admin/recurring-occurrences/{$occurrence->id}/confirm", [
            'confirmed_quantity' => 40,
        ])->assertOk()->assertJsonPath('data.confirmed_quantity', 40);

        $this->postJson("/api/v1/admin/recurring-occurrences/{$occurrence->id}/confirm", [
            'confirmed_quantity' => 45,
            'reason' => 'Extra visitors',
        ])->assertOk()->assertJsonPath('data.confirmed_quantity', 45);

        $events = $occurrence->fresh()->events()->orderBy('id')->pluck('action')->all();
        $this->assertSame(['generated', 'quantity_confirmed', 'quantity_changed'], $events);

        $change = $occurrence->fresh()->events()->where('action', 'quantity_changed')->firstOrFail();
        $this->assertSame(40, $change->metadata['previous_quantity']);
        $this->assertSame(45, $change->metadata['confirmed_quantity']);
    }

    public function test_occurrence_generates_exactly_one_order_and_is_idempotent(): void
    {
        [$contract, $plan, $date] = $this->activeContractWithPlan();

        Sanctum::actingAs($this->staff());
        $this->postJson("/api/v1/admin/recurring-plans/{$plan->id}/generate", [
            'from' => $date->toDateString(), 'to' => $date->toDateString(),
        ])->assertOk();

        $occurrence = RecurringServiceOccurrence::firstOrFail();

        // Not confirmed yet: no order may be generated.
        $this->postJson("/api/v1/admin/recurring-occurrences/{$occurrence->id}/generate-order")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Confirm the meal quantity before generating the order.');

        $this->postJson("/api/v1/admin/recurring-occurrences/{$occurrence->id}/confirm", [
            'confirmed_quantity' => 30,
        ])->assertOk();

        $first = $this->postJson("/api/v1/admin/recurring-occurrences/{$occurrence->id}/generate-order")
            ->assertOk();
        $this->assertTrue($first->json('created'));

        $second = $this->postJson("/api/v1/admin/recurring-occurrences/{$occurrence->id}/generate-order")
            ->assertOk();
        $this->assertFalse($second->json('created'));
        $this->assertSame($first->json('order.id'), $second->json('order.id'));

        $this->assertSame(1, Order::count());
        $order = Order::firstOrFail();
        $this->assertSame($contract->organisation_id, $order->organisation_id);
        $this->assertSame('30', (string) $order->items()->firstOrFail()->quantity);
        // The contract price snapshot is preserved, not the menu price.
        $this->assertSame('25.00', (string) $order->items()->firstOrFail()->unit_price);
        $this->assertSame($order->id, $occurrence->fresh()->order_id);
        $this->assertSame(RecurringServiceOccurrence::OPERATIONAL_ORDER_GENERATED, $occurrence->fresh()->operational_status);
    }

    public function test_organisation_representative_cannot_reach_another_organisations_contract(): void
    {
        [$contract] = $this->activeContractWithPlan();
        $otherOwner = $this->customer('0244000202');
        $otherOrganisation = $this->organisation($otherOwner, 'Other Corp');

        Sanctum::actingAs($otherOwner);

        $this->getJson("/api/v1/customer/organisations/{$otherOrganisation->id}/contracts/{$contract->id}")
            ->assertNotFound();

        // The other organisation's own (empty) register still works.
        $this->getJson("/api/v1/customer/organisations/{$otherOrganisation->id}/contracts")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_organisation_representative_confirms_quantity_for_their_own_contract(): void
    {
        [$contract, $plan, $date] = $this->activeContractWithPlan();
        $owner = Customer::findOrFail($contract->organisation->owner_customer_id);

        Sanctum::actingAs($this->staff());
        $this->postJson("/api/v1/admin/recurring-plans/{$plan->id}/generate", [
            'from' => $date->toDateString(), 'to' => $date->toDateString(),
        ])->assertOk();
        $occurrence = RecurringServiceOccurrence::firstOrFail();

        Sanctum::actingAs($owner);

        $this->postJson("/api/v1/customer/organisations/{$contract->organisation_id}/recurring-occurrences/{$occurrence->id}/confirm", [
            'confirmed_quantity' => 28,
        ])->assertOk()->assertJsonPath('data.confirmed_quantity', 28);

        $this->assertSame($owner->id, $occurrence->fresh()->confirmed_by_customer_id);
    }

    public function test_operational_role_without_contract_permission_is_refused(): void
    {
        $waiter = User::factory()->create(['is_active' => true]);
        $waiter->roles()->attach(Role::where('slug', 'waiter-waitress')->firstOrFail());

        Sanctum::actingAs($waiter);

        $this->getJson('/api/v1/admin/contracts')->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $planOverrides
     * @return array{0: ServiceContract, 1: RecurringServicePlan, 2: \Illuminate\Support\Carbon}
     */
    private function activeContractWithPlan(array $planOverrides = []): array
    {
        $author = $this->staff();
        $approver = $this->staff();
        $organisation = $this->organisation($this->customer('0244'.random_int(1000000, 9999999)));

        Sanctum::actingAs($author);
        $contract = $this->createContract($organisation);
        $plan = $this->createPlan($contract, $planOverrides);

        $this->postJson("/api/v1/admin/contracts/{$contract->id}/submit")->assertOk();

        Sanctum::actingAs($approver);
        $this->postJson("/api/v1/admin/contracts/{$contract->id}/approve")->assertOk();
        $this->postJson("/api/v1/admin/contracts/{$contract->id}/activate")->assertOk();
        $this->postJson("/api/v1/admin/recurring-plans/{$plan->id}/activate")->assertOk();

        return [$contract->fresh(), $plan->fresh(), today()->addDay()];
    }

    private function createContract(Organisation $organisation): ServiceContract
    {
        $response = $this->postJson('/api/v1/admin/contracts', [
            'title' => 'Weekday staff lunch',
            'contract_type' => ServiceContract::TYPE_CORPORATE,
            'organisation_id' => $organisation->id,
            'start_date' => today()->toDateString(),
            'billing_frequency' => ServiceContract::BILLING_MONTHLY,
            'price_basis' => ServiceContract::PRICE_PER_MEAL,
            'primary_contact_name' => 'Ama Mensah',
            'primary_contact_phone' => '0244000111',
            'primary_contact_email' => 'ama@example.test',
            'service_scope' => 'Weekday lunch for head office staff.',
            'locations' => [[
                'label' => 'Head office',
                'address' => '12 Independence Avenue, Accra',
                'is_primary' => true,
            ]],
        ])->assertCreated();

        return ServiceContract::findOrFail($response->json('data.id'));
    }

    /** @param array<string, mixed> $overrides */
    private function createPlan(ServiceContract $contract, array $overrides = []): RecurringServicePlan
    {
        $date = today()->addDay();

        $response = $this->postJson("/api/v1/admin/contracts/{$contract->id}/plans", array_merge([
            'name' => 'Weekday lunch service',
            'meal_type' => RecurringServicePlan::MEAL_LUNCH,
            'menu_item_id' => $this->menuItem()->id,
            'menu_name' => 'Jollof Rice',
            'unit_price' => '25.00',
            'default_quantity' => 40,
            'frequency' => RecurringServicePlan::FREQ_WEEKLY,
            'service_days' => [$date->isoWeekday()],
            'start_date' => $date->toDateString(),
            'confirmation_cutoff_hours' => 0,
        ], $overrides))->assertCreated();

        return RecurringServicePlan::findOrFail($response->json('data.id'));
    }

    private function menuItem(): MenuItem
    {
        $category = MenuCategory::firstOrCreate(
            ['slug' => 'contract-main'],
            ['name' => 'Contract Main', 'description' => 'Contract dishes', 'sort_order' => 1, 'is_active' => true]
        );

        return MenuItem::create([
            'category_id' => $category->id,
            'name' => 'Jollof Rice',
            'slug' => 'jollof-'.Str::lower(Str::random(6)),
            'description' => 'Freshly prepared',
            'price' => '30.00',
            'is_available' => true,
            'sort_order' => 1,
        ]);
    }

    private function staff(): User
    {
        $role = Role::create(['name' => 'Contract Role '.Str::random(6), 'slug' => 'contract-role-'.Str::random(8)]);
        $role->permissions()->sync(Permission::whereIn('slug', self::CONTRACT_PERMISSIONS)->pluck('id'));

        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    private function customer(string $phone): Customer
    {
        return tap(Customer::create([
            'name' => 'Owner '.$phone,
            'phone' => $phone,
            'email' => $phone.'@example.test',
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ]), fn (Customer $customer) => $customer->forceFill([
            'email_verified_at' => now(),
            'phone_verified_at' => now(),
        ])->save());
    }

    private function organisation(Customer $owner, string $name = 'Acme Ltd'): Organisation
    {
        $organisation = Organisation::create([
            'reference' => 'ORG-'.strtoupper(Str::random(8)),
            'owner_customer_id' => $owner->id,
            'name' => $name,
            'type' => Organisation::TYPE_CORPORATE,
            'status' => Organisation::STATUS_ACTIVE,
            'requires_order_approval' => false,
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
