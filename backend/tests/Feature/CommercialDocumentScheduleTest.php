<?php

namespace Tests\Feature;

use App\Models\CommercialDocument;
use App\Models\CommercialDocumentPaymentSchedule;
use App\Models\Customer;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\PaymentAllocation;
use App\Models\PaymentTransaction;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\PaymentAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 11B.6.5 — payment schedules, deposit terms and outstanding balances.
 */
class CommercialDocumentScheduleTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staff = $this->staffWith(['commercial_documents.view', 'commercial_documents.manage', 'commercial_documents.void']);
        $this->customer = $this->customer('0204000001');
    }

    public function test_deposit_percentage_and_balance_instalment_are_stored_in_minor_units(): void
    {
        $invoice = $this->invoice('1000.00', 'INV-SCHED-1');

        Sanctum::actingAs($this->staff);
        $response = $this->putJson("/api/v1/admin/commercial-documents/{$invoice->id}/payment-schedule", [
            'schedules' => [
                ['kind' => 'deposit', 'percentage' => '30', 'due_date' => now()->addDay()->toDateString(), 'notes' => 'Booking deposit'],
                ['kind' => 'balance', 'amount' => '700.00', 'due_date' => now()->addWeeks(2)->toDateString()],
            ],
        ])->assertOk();

        $response->assertJsonPath('data.scheduled_total', '1000.00')
            ->assertJsonPath('data.settled_amount', '0.00')
            ->assertJsonPath('data.outstanding_balance', '1000.00')
            ->assertJsonPath('data.schedules.0.kind', 'deposit')
            ->assertJsonPath('data.schedules.0.amount', '300.00')
            ->assertJsonPath('data.schedules.0.percentage', '30.0000')
            ->assertJsonPath('data.schedules.0.status', 'pending')
            ->assertJsonPath('data.schedules.1.amount', '700.00');

        $this->assertSame(2, CommercialDocumentPaymentSchedule::where('commercial_document_id', $invoice->id)->count());
        $this->assertDatabaseHas('commercial_document_histories', [
            'commercial_document_id' => $invoice->id,
            'action' => 'payment_schedule_updated',
            'user_id' => $this->staff->id,
        ]);
    }

    public function test_schedule_must_add_up_to_the_document_total(): void
    {
        $invoice = $this->invoice('1000.00', 'INV-SCHED-2');

        Sanctum::actingAs($this->staff);
        $this->putJson("/api/v1/admin/commercial-documents/{$invoice->id}/payment-schedule", [
            'schedules' => [['kind' => 'deposit', 'amount' => '500.00']],
        ])->assertStatus(409)->assertJsonPath('success', false);

        $this->assertSame(0, CommercialDocumentPaymentSchedule::count());
    }

    public function test_a_row_cannot_carry_both_an_amount_and_a_percentage(): void
    {
        $invoice = $this->invoice('1000.00', 'INV-SCHED-3');

        Sanctum::actingAs($this->staff);
        $this->putJson("/api/v1/admin/commercial-documents/{$invoice->id}/payment-schedule", [
            'schedules' => [['kind' => 'deposit', 'amount' => '300.00', 'percentage' => '30']],
        ])->assertStatus(409);

        $this->putJson("/api/v1/admin/commercial-documents/{$invoice->id}/payment-schedule", [
            'schedules' => [['kind' => 'deposit', 'amount' => '0.00']],
        ])->assertStatus(409);
    }

    public function test_paid_and_outstanding_schedule_amounts_are_derived_from_real_allocations(): void
    {
        $invoice = $this->invoice('1000.00', 'INV-SCHED-4');

        Sanctum::actingAs($this->staff);
        $this->putJson("/api/v1/admin/commercial-documents/{$invoice->id}/payment-schedule", [
            'schedules' => [
                ['kind' => 'deposit', 'percentage' => '40', 'due_date' => now()->addDay()->toDateString()],
                ['kind' => 'balance', 'percentage' => '60', 'due_date' => now()->addWeeks(2)->toDateString()],
            ],
        ])->assertOk()->assertJsonPath('data.schedules.0.status', 'pending');

        $service = app(PaymentAllocationService::class);
        $service->allocate($this->payment('400.00', 'PAY-SCHED-1')->id, [
            ['commercial_document_id' => $invoice->id, 'amount' => '400.00'],
        ], 'schedule-allocation-0001', $this->staff);

        Sanctum::actingAs($this->staff);
        $this->getJson("/api/v1/admin/commercial-documents/{$invoice->id}/payment-schedule")
            ->assertOk()
            ->assertJsonPath('data.schedules.0.status', 'paid')
            ->assertJsonPath('data.schedules.0.paid_amount', '400.00')
            ->assertJsonPath('data.schedules.0.outstanding_amount', '0.00')
            ->assertJsonPath('data.schedules.1.status', 'pending')
            ->assertJsonPath('data.settled_amount', '400.00')
            ->assertJsonPath('data.outstanding_balance', '600.00');

        $service->allocate($this->payment('200.00', 'PAY-SCHED-2')->id, [
            ['commercial_document_id' => $invoice->id, 'amount' => '200.00'],
        ], 'schedule-allocation-0002', $this->staff);

        $this->getJson("/api/v1/admin/commercial-documents/{$invoice->id}/payment-schedule")
            ->assertOk()
            ->assertJsonPath('data.schedules.1.status', 'partially_paid')
            ->assertJsonPath('data.schedules.1.paid_amount', '200.00')
            ->assertJsonPath('data.schedules.1.outstanding_amount', '400.00')
            ->assertJsonPath('data.outstanding_balance', '400.00');

        // Scheduling never creates a payment record of its own.
        $this->assertSame(2, PaymentTransaction::count());
        $this->assertSame(2, PaymentAllocation::count());
    }

    public function test_an_unpaid_instalment_past_its_due_date_is_reported_as_overdue(): void
    {
        $invoice = $this->invoice('500.00', 'INV-SCHED-OVERDUE');

        Sanctum::actingAs($this->staff);
        $this->putJson("/api/v1/admin/commercial-documents/{$invoice->id}/payment-schedule", [
            'schedules' => [['kind' => 'balance', 'amount' => '500.00', 'due_date' => today()->subDay()->toDateString()]],
        ])->assertOk()->assertJsonPath('data.schedules.0.status', 'overdue');

        // Settlement outranks the date: a fully paid instalment is never overdue.
        app(PaymentAllocationService::class)->allocate($this->payment('500.00', 'PAY-SCHED-OVERDUE')->id, [
            ['commercial_document_id' => $invoice->id, 'amount' => '500.00'],
        ], 'schedule-allocation-overdue', $this->staff);

        Sanctum::actingAs($this->staff);
        $this->getJson("/api/v1/admin/commercial-documents/{$invoice->id}/payment-schedule")
            ->assertOk()
            ->assertJsonPath('data.schedules.0.status', 'paid');
    }

    public function test_customer_can_read_their_invoice_schedule_but_others_cannot(): void
    {
        $invoice = $this->invoice('500.00', 'INV-SCHED-5');
        Sanctum::actingAs($this->staff);
        $this->putJson("/api/v1/admin/commercial-documents/{$invoice->id}/payment-schedule", [
            'schedules' => [['kind' => 'balance', 'amount' => '500.00', 'due_date' => '2026-12-31']],
        ])->assertOk();

        Sanctum::actingAs($this->customer);
        $this->getJson("/api/v1/customer/invoices/{$invoice->id}/payment-schedule")
            ->assertOk()
            ->assertJsonPath('data.total', '500.00')
            ->assertJsonCount(1, 'data.schedules');

        $outsider = $this->customer('0204000009');
        Sanctum::actingAs($outsider);
        $this->getJson("/api/v1/customer/invoices/{$invoice->id}/payment-schedule")->assertNotFound();
    }

    public function test_organisation_invoice_schedule_requires_financial_visibility(): void
    {
        $owner = $this->customer('0204000010');
        $manager = $this->customer('0204000011');
        $organisation = $this->organisation($owner, 'Schedule Org');
        $organisation->memberships()->create([
            'customer_id' => $manager->id,
            'role' => OrganisationMembership::ROLE_MANAGER,
            'status' => OrganisationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $invoice = $this->invoice('300.00', 'INV-SCHED-6', ['customer_id' => $owner->id, 'organisation_id' => $organisation->id]);
        Sanctum::actingAs($this->staff);
        $this->putJson("/api/v1/admin/commercial-documents/{$invoice->id}/payment-schedule", [
            'schedules' => [['kind' => 'balance', 'amount' => '300.00']],
        ])->assertOk();

        // A manager holds documents.view but not financials.view.
        Sanctum::actingAs($manager);
        $this->getJson("/api/v1/customer/invoices/{$invoice->id}/payment-schedule")->assertNotFound();

        $organisation->memberships()->where('customer_id', $manager->id)->firstOrFail()->permissions()->create([
            'permission' => 'financials.view',
            'granted_by_customer_id' => $owner->id,
            'granted_at' => now(),
        ]);
        $this->getJson("/api/v1/customer/invoices/{$invoice->id}/payment-schedule")->assertOk();
    }

    public function test_schedule_management_requires_manage_permission_and_a_live_document(): void
    {
        $invoice = $this->invoice('200.00', 'INV-SCHED-7');
        $viewer = $this->staffWith(['commercial_documents.view']);
        Sanctum::actingAs($viewer);
        $this->putJson("/api/v1/admin/commercial-documents/{$invoice->id}/payment-schedule", [
            'schedules' => [['kind' => 'balance', 'amount' => '200.00']],
        ])->assertForbidden();

        Sanctum::actingAs($this->staff);
        $this->postJson("/api/v1/admin/commercial-documents/{$invoice->id}/void", ['reason' => 'Duplicate invoice'])
            ->assertOk();
        $this->putJson("/api/v1/admin/commercial-documents/{$invoice->id}/payment-schedule", [
            'schedules' => [['kind' => 'balance', 'amount' => '200.00']],
        ])->assertStatus(409);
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

    private function payment(string $amount, string $reference): PaymentTransaction
    {
        return PaymentTransaction::create([
            'order_id' => null,
            'customer_id' => $this->customer->id,
            'organisation_id' => null,
            'payment_purpose' => 'invoice',
            'transaction_reference' => $reference,
            'provider' => 'cash',
            'payment_method' => 'cash',
            'amount' => $amount,
            'currency' => 'GHS',
            'status' => 'succeeded',
            'verified_at' => now(),
            'received_at' => now(),
            'reporting_date' => now()->toDateString(),
        ]);
    }

    private function staffWith(array $permissionSlugs): User
    {
        $role = Role::create(['name' => 'Schedule Role '.str()->random(6), 'slug' => 'schedule-role-'.str()->random(8)]);
        $role->permissions()->sync(Permission::whereIn('slug', $permissionSlugs)->pluck('id'));
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    private function customer(string $phone): Customer
    {
        $customer = Customer::create([
            'name' => 'Customer '.$phone,
            'phone' => $phone,
            'email' => $phone.'@example.test',
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ]);

        return tap($customer, fn (Customer $model) => $model->forceFill([
            'email_verified_at' => now(),
            'phone_verified_at' => now(),
        ])->save());
    }

    private function organisation(Customer $owner, string $name): Organisation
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
