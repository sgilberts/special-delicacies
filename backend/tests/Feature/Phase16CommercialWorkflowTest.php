<?php

namespace Tests\Feature;

use App\Models\CommercialDocument;
use App\Models\CommercialDocumentHistory;
use App\Models\CommercialDocumentPaymentSchedule;
use App\Models\Customer;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\PaymentTransaction;
use App\Models\Permission;
use App\Models\Reservation;
use App\Models\ReservationCategory;
use App\Models\Role;
use App\Models\User;
use App\Services\PaymentAllocationService;
use App\Services\ReservationPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 16 — shared quotation/invoice payments, staged milestones and the
 * customer receipt surface.
 *
 * Everything here is built on the existing Stage 3 / 4A / 4B tables; the tests
 * assert that no parallel ledger, receipt row or schedule payment is created.
 */
class Phase16CommercialWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staff = $this->staffWith([
            'commercial_documents.view', 'commercial_documents.manage',
            'commercial_documents.issue', 'commercial_documents.void',
        ]);
        $this->customer = $this->customer('0205000001');
    }

    // ---------------------------------------------------------------- schedules

    public function test_percentage_milestones_absorb_the_rounding_remainder(): void
    {
        $invoice = $this->invoice('1000.00', 'INV-P16-1');

        Sanctum::actingAs($this->staff);
        $this->putJson("/api/v1/admin/commercial-documents/{$invoice->id}/payment-schedule", [
            'schedules' => [
                ['kind' => 'deposit', 'percentage' => '33.3333', 'due_date' => '2026-12-05'],
                ['kind' => 'instalment', 'percentage' => '33.3333', 'due_date' => '2026-12-12'],
                ['kind' => 'balance', 'percentage' => '33.3334', 'due_date' => '2026-12-20'],
            ],
        ])->assertOk()
            ->assertJsonPath('data.schedules.0.amount', '333.33')
            ->assertJsonPath('data.schedules.1.amount', '333.33')
            // 33.3334% of 1000.00 rounds to 333.33, so the final milestone takes
            // the one-cent remainder instead of leaving a stray balance.
            ->assertJsonPath('data.schedules.2.amount', '333.34')
            ->assertJsonPath('data.scheduled_total', '1000.00')
            ->assertJsonPath('data.outstanding_balance', '1000.00');
    }

    public function test_percentages_that_overshoot_the_total_are_rejected(): void
    {
        $invoice = $this->invoice('1000.00', 'INV-P16-2');

        Sanctum::actingAs($this->staff);
        $this->putJson("/api/v1/admin/commercial-documents/{$invoice->id}/payment-schedule", [
            'schedules' => [
                ['kind' => 'deposit', 'percentage' => '30'],
                ['kind' => 'instalment', 'percentage' => '30'],
                ['kind' => 'balance', 'percentage' => '50'],
            ],
        ])->assertStatus(409);

        $this->assertSame(0, CommercialDocumentPaymentSchedule::count());
    }

    public function test_reconfiguring_an_issued_schedule_is_an_audited_amendment(): void
    {
        $invoice = $this->invoice('1000.00', 'INV-P16-3');

        Sanctum::actingAs($this->staff);
        $this->putJson("/api/v1/admin/commercial-documents/{$invoice->id}/payment-schedule", [
            'schedules' => [['kind' => 'balance', 'amount' => '1000.00', 'due_date' => '2026-12-31']],
        ])->assertOk();

        $this->assertDatabaseHas('commercial_document_histories', [
            'commercial_document_id' => $invoice->id,
            'action' => 'payment_schedule_updated',
        ]);

        $this->putJson("/api/v1/admin/commercial-documents/{$invoice->id}/payment-schedule", [
            'schedules' => [
                ['kind' => 'deposit', 'percentage' => '30', 'due_date' => '2026-12-05'],
                ['kind' => 'balance', 'amount' => '700.00', 'due_date' => '2026-12-28'],
            ],
            'reason' => 'Deposit agreed with the customer',
        ])->assertOk()->assertJsonPath('data.scheduled_total', '1000.00');

        $amendment = CommercialDocumentHistory::query()
            ->where('commercial_document_id', $invoice->id)
            ->where('action', 'payment_schedule_amended')
            ->firstOrFail();

        $this->assertSame('Deposit agreed with the customer', $amendment->metadata['reason']);
        $this->assertSame('1000.00', $amendment->metadata['previous'][0]['amount']);
        $this->assertSame('balance', $amendment->metadata['previous'][0]['kind']);
        $this->assertSame(2, CommercialDocumentPaymentSchedule::where('commercial_document_id', $invoice->id)->count());
        $this->assertSame(0, PaymentTransaction::count(), 'Scheduling must never create a payment record.');
    }

    // ----------------------------------------------------------------- receipts

    public function test_customer_receipts_only_include_verified_invoice_payments(): void
    {
        $invoice = $this->invoice('500.00', 'INV-P16-4');
        $verified = $this->payment('300.00', 'PAY-P16-1');
        $pending = $this->payment('100.00', 'PAY-P16-2', ['status' => 'pending', 'verified_at' => null, 'received_at' => null]);
        $this->payment('80.00', 'PAY-P16-3', ['payment_purpose' => 'order']);

        app(PaymentAllocationService::class)->allocate($verified->id, [
            ['commercial_document_id' => $invoice->id, 'amount' => '300.00'],
        ], 'phase16-allocation-0001', $this->staff);

        Sanctum::actingAs($this->customer);
        $this->getJson('/api/v1/customer/payments')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.transaction_reference', 'PAY-P16-1')
            ->assertJsonPath('data.0.receipt_reference', 'RCPT-PAY-P16-1')
            ->assertJsonPath('data.0.amount', '300.00')
            ->assertJsonPath('data.0.status', 'verified')
            ->assertJsonPath('data.0.allocated_amount', '300.00')
            ->assertJsonPath('data.0.documents.0.document_number', 'INV-P16-4')
            ->assertJsonPath('data.0.documents.0.allocated_amount', '300.00');

        $this->getJson("/api/v1/customer/payments/{$verified->id}/receipt")
            ->assertOk()
            ->assertJsonPath('data.receipt_reference', 'RCPT-PAY-P16-1')
            ->assertJsonPath('data.documents.0.document_outstanding', '200.00')
            ->assertJsonPath('data.payer.type', 'customer');

        // A pending or unverified receipt is never presented as a receipt.
        $this->getJson("/api/v1/customer/payments/{$pending->id}/receipt")->assertNotFound();
    }

    public function test_another_customers_receipt_is_never_visible(): void
    {
        $payment = $this->payment('50.00', 'PAY-P16-4');
        $outsider = $this->customer('0205000099');

        Sanctum::actingAs($outsider);
        $this->getJson("/api/v1/customer/payments/{$payment->id}/receipt")->assertNotFound();
        $this->getJson('/api/v1/customer/payments')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_organisation_receipts_require_the_financial_permission(): void
    {
        $owner = $this->customer('0205000010');
        $manager = $this->customer('0205000011');
        $organisation = $this->organisation($owner, 'Receipt Org');
        $organisation->memberships()->create([
            'customer_id' => $manager->id,
            'role' => OrganisationMembership::ROLE_MANAGER,
            'status' => OrganisationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $payment = $this->payment('400.00', 'PAY-P16-5', ['customer_id' => null, 'organisation_id' => $organisation->id]);

        Sanctum::actingAs($manager);
        $this->getJson('/api/v1/customer/payments')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/customer/payments/{$payment->id}/receipt")->assertNotFound();

        $organisation->memberships()->where('customer_id', $manager->id)->firstOrFail()->permissions()->create([
            'permission' => 'financials.view',
            'granted_by_customer_id' => $owner->id,
            'granted_at' => now(),
        ]);

        $this->getJson('/api/v1/customer/payments')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.payer.type', 'organisation');
        $this->getJson("/api/v1/customer/payments/{$payment->id}/receipt")->assertOk();
    }

    // -------------------------------------------------------------- reservations

    public function test_reservation_schedule_shows_the_configured_deposit_and_balance(): void
    {
        $reservation = $this->reservation([
            'price_total' => '1000.00',
            'deposit_percentage' => '20.00',
            'deposit_required' => '200.00',
            'amount_paid' => '200.00',
            'payment_status' => Reservation::PAYMENT_DEPOSIT_PAID,
        ]);

        $schedule = app(ReservationPresenter::class)->present($reservation, 'customer')['financials']['payment_schedule'];

        $this->assertCount(2, $schedule);
        $this->assertSame('deposit', $schedule[0]['kind']);
        $this->assertSame('200.00', $schedule[0]['amount']);
        $this->assertSame('200.00', $schedule[0]['paid_amount']);
        $this->assertSame('paid', $schedule[0]['status']);
        $this->assertSame('20.00', $schedule[0]['percentage']);
        $this->assertSame('balance', $schedule[1]['kind']);
        $this->assertSame('800.00', $schedule[1]['amount']);
        $this->assertSame('pending', $schedule[1]['status']);
    }

    public function test_zero_percent_reservation_reports_a_single_balance_milestone(): void
    {
        $reservation = $this->reservation([
            'price_total' => '500.00',
            'deposit_percentage' => '0.00',
            'deposit_required' => '0.00',
            'amount_paid' => '0.00',
            'payment_status' => Reservation::PAYMENT_NOT_REQUIRED,
        ]);

        $schedule = app(ReservationPresenter::class)->present($reservation, 'customer')['financials']['payment_schedule'];

        $this->assertCount(1, $schedule);
        $this->assertSame('balance', $schedule[0]['kind']);
        $this->assertSame('500.00', $schedule[0]['amount']);
        $this->assertSame('pending', $schedule[0]['status']);
        $this->assertNull($schedule[0]['percentage']);
        $this->assertSame(0, CommercialDocumentPaymentSchedule::count());
    }

    // ------------------------------------------------------------ notifications

    public function test_issuing_a_document_notifies_the_customer_once(): void
    {
        // The test harness forces MAIL_MAILER=array, so the real mailer path runs
        // and the array transport records exactly what was handed to it.
        $transport = Mail::getSymfonyTransport();

        Sanctum::actingAs($this->staff);
        $draft = $this->postJson('/api/v1/admin/commercial-documents', [
            'document_type' => 'quotation',
            'customer_id' => $this->customer->id,
            'expiry_date' => now()->addDays(14)->toDateString(),
            'lines' => [['description' => 'Wedding catering', 'quantity' => '1', 'unit_price' => '1000.00']],
        ])->assertCreated()->json('data');

        $this->assertCount(0, $transport->messages(), 'A draft must not be delivered to the customer.');

        $this->postJson("/api/v1/admin/commercial-documents/{$draft['id']}/issue")->assertOk();
        $this->assertCount(1, $transport->messages());

        $recipients = array_map(
            fn ($address) => $address->getAddress(),
            $transport->messages()->first()->getEnvelope()->getRecipients()
        );
        $this->assertSame([$this->customer->email], $recipients);

        // A second issue attempt is refused by the lifecycle and sends nothing.
        $this->postJson("/api/v1/admin/commercial-documents/{$draft['id']}/issue")->assertStatus(409);
        $this->assertCount(1, $transport->messages());
    }

    // ------------------------------------------------------------------ helpers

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

    private function payment(string $amount, string $reference, array $overrides = []): PaymentTransaction
    {
        return PaymentTransaction::create(array_merge([
            'order_id' => null,
            'customer_id' => $this->customer->id,
            'organisation_id' => null,
            'payment_purpose' => 'invoice',
            'transaction_reference' => $reference,
            'provider' => 'paystack',
            'payment_method' => 'card',
            'amount' => $amount,
            'currency' => 'GHS',
            'status' => 'succeeded',
            'verified_at' => now(),
            'received_at' => now(),
            'reporting_date' => now()->toDateString(),
        ], $overrides));
    }

    private function reservation(array $overrides = []): Reservation
    {
        $category = ReservationCategory::create([
            'code' => 'venue-'.str()->random(6),
            'name' => 'Whole venue',
            'pricing_mode' => 'per_event',
            'deposit_percentage' => '0.00',
            'requires_approval' => false,
            'hold_minutes' => 60,
            'buffer_minutes' => 0,
            'is_active' => true,
            'display_order' => 1,
        ]);

        return Reservation::create(array_merge([
            'reference' => 'RES-'.strtoupper(bin2hex(random_bytes(4))),
            'reservation_category_id' => $category->id,
            'customer_id' => $this->customer->id,
            'resource_mode' => Reservation::MODE_VENUE,
            'status' => Reservation::STATUS_CONFIRMED,
            'payment_status' => Reservation::PAYMENT_NOT_REQUIRED,
            'party_size' => 60,
            'starts_at' => now()->addDays(10),
            'ends_at' => now()->addDays(10)->addHours(5),
            'contact_name' => 'Ama Mensah',
            'contact_phone' => '0205000001',
            'contact_email' => 'ama@example.test',
            'price_total' => '0.00',
            'currency' => 'GHS',
            'deposit_percentage' => '0.00',
            'deposit_required' => '0.00',
            'amount_paid' => '0.00',
            'confirmed_at' => now(),
        ], $overrides));
    }

    private function staffWith(array $permissionSlugs): User
    {
        $role = Role::create(['name' => 'Phase16 Role '.str()->random(6), 'slug' => 'phase16-role-'.str()->random(8)]);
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
