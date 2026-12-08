<?php

namespace Tests\Feature;

use App\Models\CateringRequest;
use App\Models\User;
use App\Services\PaymentAllocationService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesCateringFixtures;
use Tests\TestCase;

/** Phase 12 — configurable deposits, verified settlement and order confirmation rules. */
class CateringPaymentAndConfirmationTest extends TestCase
{
    use RefreshDatabase, CreatesCateringFixtures;

    private function staff(): User
    {
        return $this->staffWith([
            'catering.requests.view', 'catering.requests.manage', 'catering.quotations.manage',
            'catering.orders.view', 'catering.orders.confirm', 'catering.reports.view',
            'commercial_documents.view', 'commercial_documents.manage', 'commercial_documents.issue',
        ]);
    }

    private function approved(): array
    {
        $customer = $this->cateringCustomer('0204000401');
        $staff = $this->staff();
        $request = $this->approvedRequest($customer, $staff);

        return [$customer, $staff, $request];
    }

    public function test_the_promoted_invoice_carries_the_catering_link_and_is_counted_in_the_settled_summary(): void
    {
        [$customer, $staff, $request] = $this->approved();
        $invoice = $request->invoice;

        $this->assertSame($request->id, $invoice->catering_request_id);

        Sanctum::actingAs($staff);
        $payment = $this->invoicePayment($customer, '1200.00', 'CAT-FULL-'.Str::upper(Str::random(6)));
        app(PaymentAllocationService::class)->allocate(
            $payment->id,
            [['commercial_document_id' => $invoice->id, 'amount' => '1200.00']],
            'cat-full-'.Str::random(8),
            $staff
        );

        $this->getJson('/api/v1/admin/catering/summary')
            ->assertOk()
            ->assertJsonPath('data.verified_settled_amount', '1200.00');
    }

    public function test_a_fixed_deposit_gates_confirmation_until_a_verified_payment_is_allocated(): void
    {
        [$customer, $staff, $request] = $this->approved();
        $invoice = $request->invoice;

        Sanctum::actingAs($staff);
        $this->putJson('/api/v1/admin/catering/'.$request->id.'/payment-schedule', [
            'schedules' => [
                ['kind' => 'deposit', 'amount' => '300.00', 'due_date' => today()->addDays(3)->toDateString()],
                ['kind' => 'balance', 'amount' => '900.00', 'due_date' => today()->addDays(14)->toDateString()],
            ],
        ])->assertOk()->assertJsonPath('data.scheduled_total', '1200.00');

        $this->getJson('/api/v1/admin/catering/'.$request->id.'/readiness')
            ->assertOk()
            ->assertJsonPath('data.ready', false)
            ->assertJsonPath('data.required_amount', '300.00');

        $payment = $this->invoicePayment($customer, '300.00', 'CAT-PAY-'.Str::upper(Str::random(8)));
        app(PaymentAllocationService::class)->allocate(
            $payment->id,
            [['commercial_document_id' => $invoice->id, 'amount' => '300.00']],
            'cat-alloc-'.Str::random(12),
            $staff
        );

        $this->getJson('/api/v1/admin/catering/'.$request->id.'/readiness')
            ->assertOk()
            ->assertJsonPath('data.ready', true)
            ->assertJsonPath('data.settled_amount', '300.00')
            ->assertJsonPath('data.outstanding_balance', '900.00');

        $this->postJson('/api/v1/admin/catering/'.$request->id.'/confirm')
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed');

        $this->assertDatabaseHas('orders', ['catering_request_id' => $request->id, 'status' => 'confirmed']);
        $this->assertDatabaseHas('catering_order_details', ['catering_request_id' => $request->id, 'stage' => 'production_planning']);
        $this->assertDatabaseHas('catering_requests', ['id' => $request->id, 'status' => 'confirmed']);

        $this->postJson('/api/v1/admin/catering/'.$request->id.'/confirm')->assertStatus(409);
    }

    public function test_a_percentage_deposit_and_multiple_milestones_are_supported(): void
    {
        [, $staff, $request] = $this->approved();

        Sanctum::actingAs($staff);
        $this->putJson('/api/v1/admin/catering/'.$request->id.'/payment-schedule', [
            'schedules' => [
                ['kind' => 'deposit', 'percentage' => '25', 'due_date' => today()->addDays(2)->toDateString()],
                ['kind' => 'instalment', 'amount' => '400.00', 'due_date' => today()->addDays(7)->toDateString()],
                ['kind' => 'balance', 'amount' => '500.00', 'due_date' => today()->addDays(14)->toDateString()],
            ],
        ])->assertOk()
            ->assertJsonPath('data.schedules.0.amount', '300.00')
            ->assertJsonPath('data.schedules.0.percentage', '25.0000')
            ->assertJsonPath('data.schedules.1.amount', '400.00')
            ->assertJsonPath('data.schedules.2.amount', '500.00');

        $this->getJson('/api/v1/admin/catering/'.$request->id.'/readiness')
            ->assertJsonPath('data.required_amount', '300.00');
    }

    public function test_full_payment_can_be_a_single_schedule_row(): void
    {
        [, $staff, $request] = $this->approved();

        Sanctum::actingAs($staff);
        $this->putJson('/api/v1/admin/catering/'.$request->id.'/payment-schedule', [
            'schedules' => [['kind' => 'balance', 'amount' => '1200.00', 'due_date' => today()->addDays(5)->toDateString()]],
        ])->assertOk()->assertJsonPath('data.scheduled_total', '1200.00');

        $this->getJson('/api/v1/admin/catering/'.$request->id.'/readiness')
            ->assertJsonPath('data.required_amount', '1200.00');
    }

    public function test_a_deposit_greater_than_the_outstanding_amount_is_rejected(): void
    {
        [, $staff, $request] = $this->approved();

        Sanctum::actingAs($staff);
        $this->putJson('/api/v1/admin/catering/'.$request->id.'/payment-schedule', [
            'schedules' => [['kind' => 'deposit', 'amount' => '1300.00']],
        ])->assertStatus(409)->assertJsonPath('success', false);

        $this->assertSame(0, $request->invoice->paymentSchedules()->count());
    }

    public function test_pending_failed_and_unallocated_payments_never_confirm_the_order(): void
    {
        [$customer, $staff, $request] = $this->approved();
        $invoice = $request->invoice;

        Sanctum::actingAs($staff);
        $this->putJson('/api/v1/admin/catering/'.$request->id.'/payment-schedule', [
            'schedules' => [
                ['kind' => 'deposit', 'amount' => '300.00'],
                ['kind' => 'balance', 'amount' => '900.00'],
            ],
        ])->assertOk();

        $pending = $this->invoicePayment($customer, '300.00', 'CAT-PENDING-1', 'pending');
        try {
            app(PaymentAllocationService::class)->allocate($pending->id, [
                ['commercial_document_id' => $invoice->id, 'amount' => '300.00'],
            ], 'cat-alloc-'.Str::random(12), $staff);
            $this->fail('A pending payment must not be allocatable.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('verified', $exception->getMessage());
        }

        // A provider "success" that was never allocated is not settlement evidence.
        $this->invoicePayment($customer, '300.00', 'CAT-FORGED-1', 'succeeded');
        $this->getJson('/api/v1/admin/catering/'.$request->id.'/readiness')
            ->assertJsonPath('data.ready', false)
            ->assertJsonPath('data.settled_amount', '0.00');

        $failed = $this->invoicePayment($customer, '300.00', 'CAT-FAILED-1', 'failed');
        try {
            app(PaymentAllocationService::class)->allocate($failed->id, [
                ['commercial_document_id' => $invoice->id, 'amount' => '300.00'],
            ], 'cat-alloc-'.Str::random(12), $staff);
            $this->fail('A failed payment must not be allocatable.');
        } catch (DomainException) {
            $this->assertTrue(true);
        }

        $this->postJson('/api/v1/admin/catering/'.$request->id.'/confirm')->assertStatus(409);
        $this->assertSame(0, \App\Models\Order::count());
    }

    public function test_an_unapproved_request_cannot_be_confirmed(): void
    {
        $customer = $this->cateringCustomer('0204000402');
        $staff = $this->staff();
        $request = $this->quotedRequest($customer, $staff);

        Sanctum::actingAs($staff);
        $this->getJson('/api/v1/admin/catering/'.$request->id.'/readiness')
            ->assertJsonPath('data.ready', false)
            ->assertJsonPath('data.quotation_status', 'issued');

        $this->postJson('/api/v1/admin/catering/'.$request->id.'/confirm')->assertStatus(409);
    }

    public function test_a_settled_invoice_stops_asking_the_customer_for_the_deposit(): void
    {
        [$customer, $staff, $request] = $this->approved();
        $invoice = $request->invoice;

        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/customer/catering/'.$request->reference)
            ->assertOk()
            ->assertJsonPath('data.next_step', 'Pay the deposit to confirm your event.');

        Sanctum::actingAs($staff);
        $payment = $this->invoicePayment($customer, '1200.00', 'CAT-SETTLED-'.Str::upper(Str::random(6)));
        app(PaymentAllocationService::class)->allocate(
            $payment->id,
            [['commercial_document_id' => $invoice->id, 'amount' => '1200.00']],
            'cat-settled-'.Str::random(8),
            $staff
        );

        // The request still waits for the staff confirmation step, but the
        // customer is no longer told to pay a settled invoice.
        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/customer/catering/'.$request->reference)
            ->assertOk()
            ->assertJsonPath('data.status', CateringRequest::STATUS_AWAITING_PAYMENT)
            ->assertJsonPath('data.next_step', 'Your invoice is paid in full. The restaurant will confirm your event shortly.');
    }

    public function test_the_deposit_must_be_settled_even_when_another_amount_is_allocated(): void
    {
        [$customer, $staff, $request] = $this->approved();
        $invoice = $request->invoice;

        Sanctum::actingAs($staff);
        $this->putJson('/api/v1/admin/catering/'.$request->id.'/payment-schedule', [
            'schedules' => [
                ['kind' => 'deposit', 'amount' => '500.00'],
                ['kind' => 'balance', 'amount' => '700.00'],
            ],
        ])->assertOk();

        $payment = $this->invoicePayment($customer, '300.00', 'CAT-PART-'.Str::upper(Str::random(8)));
        app(PaymentAllocationService::class)->allocate(
            $payment->id,
            [['commercial_document_id' => $invoice->id, 'amount' => '300.00']],
            'cat-alloc-'.Str::random(12),
            $staff
        );

        $this->getJson('/api/v1/admin/catering/'.$request->id.'/readiness')
            ->assertJsonPath('data.ready', false)
            ->assertJsonPath('data.required_amount', '500.00')
            ->assertJsonPath('data.settled_amount', '300.00');
    }
}
