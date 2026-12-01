<?php

namespace Tests\Feature\Finance;

use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\PaymentTransaction;
use App\Models\Permission;
use App\Models\RefundRequest;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 25.8/25.10/25.11 — operational summary, tax totals and refund tracking.
 *
 * The summary must never present a receipt as revenue, a credit note as a
 * refund, a verified payment as settled funds, or a profit figure it cannot
 * support.
 */
class OperationalSummaryTest extends TestCase
{
    use RefreshDatabase;

    private User $financeUser;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create(['name' => 'Summary Viewer', 'slug' => 'summary-viewer']);
        $role->permissions()->sync(Permission::whereIn('slug', [
            'financials.operational_summary.view',
            'financials.reports.export',
        ])->pluck('id'));

        $this->financeUser = User::factory()->create(['is_active' => true]);
        $this->financeUser->roles()->attach($role);

        $this->customer = Customer::create([
            'name' => 'Summary Payer', 'phone' => '0200001111', 'email' => 'summary@example.test',
            'password' => 'test-password', 'is_active' => true,
        ]);
        $this->customer->forceFill(['email_verified_at' => now(), 'phone_verified_at' => now()])->save();
    }

    public function test_receipts_count_only_successful_received_payments_in_the_period(): void
    {
        $this->payment('100.00', 'PAY-OK', 'succeeded', now());
        $this->payment('50.00', 'PAY-PENDING', 'pending', null);
        $this->payment('75.00', 'PAY-OLD', 'succeeded', now()->subMonths(3));

        Sanctum::actingAs($this->financeUser);
        $response = $this->getJson('/api/v1/admin/financials/operational-summary?from='.now()->startOfMonth()->toDateString().'&to='.now()->toDateString())
            ->assertOk();

        $ghs = collect($response->json('data.receipts.by_currency'))->firstWhere('currency', 'GHS');
        $this->assertSame('100.00', $ghs['amount']);
        $this->assertSame(1, $ghs['receipt_count']);
        $response->assertJsonPath('data.receipts.provider_settlement.available', false);
    }

    public function test_a_credit_note_is_reported_as_a_credit_note_and_not_as_a_refund(): void
    {
        $invoice = $this->invoice('200.00', 'INV-SUM-1', '20.00');
        CommercialDocument::create([
            'document_number' => 'CN-SUM-1',
            'document_type' => CommercialDocument::TYPE_CREDIT_NOTE,
            'status' => CommercialDocument::STATUS_ISSUED,
            'customer_id' => $this->customer->id,
            'related_document_id' => $invoice->id,
            'currency' => 'GHS',
            'subtotal' => '30.00',
            'discount_amount' => '0.00',
            'tax_amount' => '0.00',
            'total' => '30.00',
            'issue_date' => today(),
            'issued_at' => now(),
        ]);

        Sanctum::actingAs($this->financeUser);
        $response = $this->getJson('/api/v1/admin/financials/operational-summary')->assertOk();

        $this->assertSame('30.00', $response->json('data.credit_notes.issued.0.amount'));
        $this->assertSame([], $response->json('data.refunds.lifecycle'));
    }

    public function test_refund_lifecycle_states_are_counted_separately(): void
    {
        $payment = $this->payment('100.00', 'PAY-REFUND', 'succeeded', now());

        foreach ([['RF-1', 'requested', '40.00'], ['RF-2', 'confirmed', '60.00']] as [$reference, $status, $amount]) {
            RefundRequest::create([
                'refund_reference' => $reference,
                'payment_transaction_id' => $payment->id,
                'customer_id' => $this->customer->id,
                'amount' => $amount,
                'currency' => 'GHS',
                'status' => $status,
                'reason' => 'Customer request',
                'requested_by' => $this->financeUser->id,
                'requested_at' => now(),
            ]);
        }

        Sanctum::actingAs($this->financeUser);
        $response = $this->getJson('/api/v1/admin/financials/operational-summary')->assertOk();

        $this->assertSame('40.00', $response->json('data.refunds.lifecycle.requested.0.amount'));
        $this->assertSame('60.00', $response->json('data.refunds.lifecycle.confirmed.0.amount'));
    }

    public function test_tax_is_reported_from_stored_invoice_amounts_only(): void
    {
        $this->invoice('115.00', 'INV-TAX-1', '15.00');

        Sanctum::actingAs($this->financeUser);
        $response = $this->getJson('/api/v1/admin/financials/operational-summary')->assertOk();

        $this->assertSame('15.00', $response->json('data.tax.by_currency.0.tax_amount'));
        $this->assertStringContainsString('No rate is applied', $response->json('data.tax.note'));
    }

    public function test_unavailable_sections_are_declared_with_their_blocking_decision(): void
    {
        Sanctum::actingAs($this->financeUser);
        $response = $this->getJson('/api/v1/admin/financials/operational-summary')->assertOk();

        $sections = collect($response->json('data.not_available'))->pluck('decision')->all();
        $this->assertContains('D25-03', $sections);
        $this->assertContains('D25-14', $sections);
        $this->assertContains('D25-08', $sections);
        $this->assertContains('D25-11', $sections);

        // No profit or loss figure is ever produced.
        $this->assertArrayNotHasKey('profit', $response->json('data'));
        $this->assertArrayNotHasKey('surplus', $response->json('data'));
    }

    public function test_the_summary_requires_permission(): void
    {
        $plain = User::factory()->create(['is_active' => true]);
        Sanctum::actingAs($plain);

        $this->getJson('/api/v1/admin/financials/operational-summary')->assertForbidden();
    }

    private function invoice(string $total, string $number, string $tax = '0.00'): CommercialDocument
    {
        return CommercialDocument::create([
            'document_number' => $number,
            'document_type' => CommercialDocument::TYPE_INVOICE,
            'status' => CommercialDocument::STATUS_ISSUED,
            'customer_id' => $this->customer->id,
            'currency' => 'GHS',
            'subtotal' => $total,
            'discount_amount' => '0.00',
            'tax_amount' => $tax,
            'total' => $total,
            'issue_date' => today(),
            'issued_at' => now(),
        ]);
    }

    private function payment(string $amount, string $reference, string $status, $receivedAt): PaymentTransaction
    {
        return PaymentTransaction::create([
            'order_id' => null,
            'customer_id' => $this->customer->id,
            'organisation_id' => null,
            'payment_purpose' => 'invoice',
            'transaction_reference' => $reference,
            'provider' => 'paystack',
            'payment_method' => 'gateway',
            'amount' => $amount,
            'currency' => 'GHS',
            'status' => $status,
            'verified_at' => $status === 'succeeded' ? $receivedAt : null,
            'received_at' => $receivedAt,
            'reporting_date' => ($receivedAt ?? now())->toDateString(),
        ]);
    }
}
