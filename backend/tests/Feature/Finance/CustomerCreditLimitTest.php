<?php

namespace Tests\Feature\Finance;

use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\CustomerCreditLimit;
use App\Models\CustomerCreditLimitEvent;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 25.4 — customer credit limits.
 *
 * A limit is a ceiling on outstanding exposure. It is not prepaid credit, and
 * enforcement stays off until the owner approves the policy (D25-06).
 */
class CustomerCreditLimitTest extends TestCase
{
    use RefreshDatabase;

    private User $setter;
    private User $approver;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setter = $this->staffWith([
            'financials.credit_limits.view',
            'financials.credit_limits.set',
        ]);

        $this->approver = $this->staffWith([
            'financials.credit_limits.view',
            'financials.credit_limits.set',
            'financials.credit_limits.approve',
        ]);

        $this->customer = Customer::create([
            'name' => 'Credit Customer', 'phone' => '0200000999', 'email' => 'credit@example.test',
            'password' => 'test-password', 'is_active' => true,
        ]);
        $this->customer->forceFill(['email_verified_at' => now(), 'phone_verified_at' => now()])->save();
    }

    public function test_a_proposed_limit_reports_exposure_and_available_credit(): void
    {
        $this->invoice('500.00', 'INV-CL-1');

        Sanctum::actingAs($this->setter);
        $id = $this->postJson('/api/v1/admin/financials/credit-limits', [
            'customer_id' => $this->customer->id,
            'limit_amount' => '1000.00',
            'reason' => 'Approved trading terms',
        ])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');

        $this->getJson("/api/v1/admin/financials/credit-limits/{$id}")
            ->assertOk()
            ->assertJsonPath('data.limit.limit_amount', '1000.00')
            ->assertJsonPath('data.limit.exposure', '500.00')
            ->assertJsonPath('data.limit.available_credit', null)
            ->assertJsonPath('data.limit.status', 'pending')
            ->assertJsonPath('data.prepaid_credit.amount', '0.00')
            ->assertJsonPath('data.enforcement.enabled', false);
    }

    public function test_the_proposer_cannot_approve_their_own_limit(): void
    {
        Sanctum::actingAs($this->approver);
        $id = $this->postJson('/api/v1/admin/financials/credit-limits', [
            'customer_id' => $this->customer->id,
            'limit_amount' => '250.00',
        ])->json('data.id');

        $this->postJson("/api/v1/admin/financials/credit-limits/{$id}/approve", [])
            ->assertStatus(422)
            ->assertJsonPath('message', 'A credit limit must be approved by someone other than the person who proposed it.');

        $this->assertSame('pending', CustomerCreditLimit::findOrFail($id)->status);
    }

    public function test_an_independent_approval_activates_the_limit_and_records_both_users(): void
    {
        $this->invoice('300.00', 'INV-CL-2');

        Sanctum::actingAs($this->setter);
        $id = $this->postJson('/api/v1/admin/financials/credit-limits', [
            'customer_id' => $this->customer->id,
            'limit_amount' => '900.00',
        ])->json('data.id');

        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/admin/financials/credit-limits/{$id}/approve", ['reason' => 'Checked accounts'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.available_credit', '600.00')
            ->assertJsonPath('data.decided_by', $this->approver->name);

        $limit = CustomerCreditLimit::findOrFail($id);
        $this->assertSame($this->setter->id, (int) $limit->proposed_by);
        $this->assertSame($this->approver->id, (int) $limit->decided_by);
        $this->assertSame(['proposed', 'approved'], CustomerCreditLimitEvent::orderBy('id')->pluck('action')->all());
    }

    public function test_only_one_proposal_can_await_a_decision_per_payer(): void
    {
        Sanctum::actingAs($this->setter);
        $this->postJson('/api/v1/admin/financials/credit-limits', [
            'customer_id' => $this->customer->id, 'limit_amount' => '100.00',
        ])->assertCreated();

        $this->postJson('/api/v1/admin/financials/credit-limits', [
            'customer_id' => $this->customer->id, 'limit_amount' => '200.00',
        ])->assertStatus(422);

        $this->assertSame(1, CustomerCreditLimit::count());
    }

    public function test_approving_a_new_limit_replaces_the_previous_live_one(): void
    {
        Sanctum::actingAs($this->setter);
        $first = $this->postJson('/api/v1/admin/financials/credit-limits', [
            'customer_id' => $this->customer->id, 'limit_amount' => '400.00',
        ])->json('data.id');
        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/admin/financials/credit-limits/{$first}/approve", [])->assertOk();

        Sanctum::actingAs($this->setter);
        $second = $this->postJson('/api/v1/admin/financials/credit-limits', [
            'customer_id' => $this->customer->id, 'limit_amount' => '600.00',
        ])->json('data.id');
        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/admin/financials/credit-limits/{$second}/approve", [])->assertOk();

        $this->assertSame('removed', CustomerCreditLimit::findOrFail($first)->status);
        $this->assertSame('approved', CustomerCreditLimit::findOrFail($second)->status);
        $this->assertSame(1, CustomerCreditLimit::live()->count());
    }

    public function test_suspension_and_removal_are_audited_transitions(): void
    {
        Sanctum::actingAs($this->setter);
        $id = $this->postJson('/api/v1/admin/financials/credit-limits', [
            'customer_id' => $this->customer->id, 'limit_amount' => '750.00',
        ])->json('data.id');
        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/admin/financials/credit-limits/{$id}/approve", [])->assertOk();

        $this->postJson("/api/v1/admin/financials/credit-limits/{$id}/suspend", ['reason' => 'Overdue invoices'])
            ->assertOk()->assertJsonPath('data.status', 'suspended');
        $this->postJson("/api/v1/admin/financials/credit-limits/{$id}/remove", ['reason' => 'Terms withdrawn'])
            ->assertOk()->assertJsonPath('data.status', 'removed');

        $this->assertSame(
            ['proposed', 'approved', 'suspended', 'removed'],
            CustomerCreditLimitEvent::orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_a_limit_cannot_be_approved_twice(): void
    {
        Sanctum::actingAs($this->setter);
        $id = $this->postJson('/api/v1/admin/financials/credit-limits', [
            'customer_id' => $this->customer->id, 'limit_amount' => '500.00',
        ])->json('data.id');
        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/admin/financials/credit-limits/{$id}/approve", [])->assertOk();
        $this->postJson("/api/v1/admin/financials/credit-limits/{$id}/approve", [])->assertStatus(422);
    }

    public function test_an_organisation_limit_is_scoped_to_the_organisation(): void
    {
        $organisation = \App\Models\Organisation::create([
            'reference' => 'ORG-CL-1', 'owner_customer_id' => $this->customer->id,
            'name' => 'Credit Organisation', 'status' => 'active',
        ]);
        CommercialDocument::create([
            'document_number' => 'INV-ORG-CL-1', 'document_type' => CommercialDocument::TYPE_INVOICE,
            'status' => CommercialDocument::STATUS_ISSUED, 'customer_id' => $this->customer->id,
            'organisation_id' => $organisation->id, 'currency' => 'GHS', 'subtotal' => '125.00',
            'discount_amount' => '0.00', 'tax_amount' => '0.00', 'total' => '125.00',
            'issue_date' => today(), 'issued_at' => now(),
        ]);

        Sanctum::actingAs($this->setter);
        $id = $this->postJson('/api/v1/admin/financials/credit-limits', [
            'organisation_id' => $organisation->id, 'limit_amount' => '1000.00',
        ])->assertCreated()->json('data.id');

        $this->getJson("/api/v1/admin/financials/credit-limits/{$id}")
            ->assertOk()
            ->assertJsonPath('data.limit.payer_type', 'organisation')
            ->assertJsonPath('data.limit.exposure', '125.00');
    }

    public function test_a_limit_requires_exactly_one_payer(): void
    {
        Sanctum::actingAs($this->setter);
        $this->postJson('/api/v1/admin/financials/credit-limits', [
            'limit_amount' => '100.00',
        ])->assertStatus(422);
    }

    public function test_credit_limits_require_permission(): void
    {
        $plain = User::factory()->create(['is_active' => true]);
        Sanctum::actingAs($plain);

        $this->getJson('/api/v1/admin/financials/credit-limits')->assertForbidden();
        $this->postJson('/api/v1/admin/financials/credit-limits', [
            'customer_id' => $this->customer->id, 'limit_amount' => '100.00',
        ])->assertForbidden();
    }

    private function invoice(string $total, string $number, array $overrides = []): CommercialDocument
    {
        return CommercialDocument::create(array_merge([
            'document_number' => $number,
            'document_type' => CommercialDocument::TYPE_INVOICE,
            'status' => CommercialDocument::STATUS_ISSUED,
            'customer_id' => $this->customer->id,
            'currency' => 'GHS',
            'subtotal' => $total,
            'discount_amount' => '0.00',
            'tax_amount' => '0.00',
            'total' => $total,
            'issue_date' => today(),
            'issued_at' => now(),
        ], $overrides));
    }

    private function staffWith(array $permissions): User
    {
        $role = Role::create(['name' => 'Credit '.uniqid(), 'slug' => 'credit-'.uniqid()]);
        $role->permissions()->sync(Permission::whereIn('slug', $permissions)->pluck('id'));

        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }
}
