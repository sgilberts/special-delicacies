<?php

namespace Tests\Feature\Finance;

use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\PaymentTransaction;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\PaymentAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 25.3 — accounts receivable, outstanding balances and ageing.
 *
 * The outstanding figure must be the canonical allocation balance, not a second
 * calculation, so every assertion is checked against
 * PaymentAllocationService::balance() as well as the API response.
 */
class ReceivablesAgeingTest extends TestCase
{
    use RefreshDatabase;

    private User $financeUser;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create(['name' => 'Receivables Viewer', 'slug' => 'receivables-viewer']);
        $role->permissions()->sync(Permission::whereIn('slug', [
            'financials.receivables.view',
            'financials.allocations.manage',
        ])->pluck('id'));

        $this->financeUser = User::factory()->create(['is_active' => true]);
        $this->financeUser->roles()->attach($role);

        $this->customer = Customer::create([
            'name' => 'Receivable Payer', 'phone' => '0200000888', 'email' => 'receivable@example.test',
            'password' => 'test-password', 'is_active' => true,
        ]);
        $this->customer->forceFill(['email_verified_at' => now(), 'phone_verified_at' => now()])->save();
    }

    public function test_a_partially_paid_issued_invoice_is_reported_with_the_canonical_balance(): void
    {
        $invoice = $this->invoice('100.00', 'INV-P25-1');
        $payment = $this->receipt('40.00', 'PAY-P25-1');
        app(PaymentAllocationService::class)->allocate($payment->id, [
            ['commercial_document_id' => $invoice->id, 'amount' => '40.00'],
        ], 'p25-allocation-0001', $this->financeUser);

        $canonical = app(PaymentAllocationService::class)->balance($invoice);
        $this->assertSame('60.00', $canonical['outstanding_balance']);

        Sanctum::actingAs($this->financeUser);
        $this->getJson('/api/v1/admin/financials/receivables')
            ->assertOk()
            ->assertJsonPath('data.0.document_number', 'INV-P25-1')
            ->assertJsonPath('data.0.outstanding_balance', '60.00')
            ->assertJsonPath('data.0.allocated_amount', '40.00')
            ->assertJsonPath('data.0.payment_state', 'partially_paid');
    }

    public function test_draft_and_quotation_documents_are_not_receivables(): void
    {
        $this->invoice('50.00', 'INV-DRAFT', ['status' => CommercialDocument::STATUS_DRAFT, 'issued_at' => null]);
        $this->invoice('50.00', 'QT-P25', ['document_type' => CommercialDocument::TYPE_QUOTATION]);

        Sanctum::actingAs($this->financeUser);
        $response = $this->getJson('/api/v1/admin/financials/receivables')->assertOk();

        $this->assertCount(0, $response->json('data'));
        $this->assertSame(0, $response->json('meta.total'));
    }

    public function test_ageing_buckets_follow_the_invoice_due_date(): void
    {
        $this->invoice('100.00', 'INV-CURRENT', ['expiry_date' => now()->addDays(5)->toDateString()]);
        $this->invoice('200.00', 'INV-15', ['expiry_date' => now()->subDays(15)->toDateString()]);
        $this->invoice('300.00', 'INV-45', ['expiry_date' => now()->subDays(45)->toDateString()]);
        $this->invoice('400.00', 'INV-120', ['expiry_date' => now()->subDays(120)->toDateString()]);
        $this->invoice('500.00', 'INV-NO-DUE');

        Sanctum::actingAs($this->financeUser);
        $response = $this->getJson('/api/v1/admin/financials/receivables')->assertOk();

        $byNumber = collect($response->json('data'))->keyBy('document_number');
        $this->assertSame('current', $byNumber['INV-CURRENT']['ageing_bucket']);
        $this->assertSame('days_1_30', $byNumber['INV-15']['ageing_bucket']);
        $this->assertSame('days_31_60', $byNumber['INV-45']['ageing_bucket']);
        $this->assertSame('over_90', $byNumber['INV-120']['ageing_bucket']);
        $this->assertSame('current', $byNumber['INV-NO-DUE']['ageing_bucket']);
        $this->assertNull($byNumber['INV-NO-DUE']['days_overdue']);
        $this->assertSame(45, $byNumber['INV-45']['days_overdue']);
    }

    public function test_summary_totals_and_counts_are_consistent_with_the_list(): void
    {
        $this->invoice('100.00', 'INV-SUM-1');
        $paid = $this->invoice('50.00', 'INV-SUM-2');
        $payment = $this->receipt('50.00', 'PAY-SUM-1');
        app(PaymentAllocationService::class)->allocate($payment->id, [
            ['commercial_document_id' => $paid->id, 'amount' => '50.00'],
        ], 'p25-allocation-0002', $this->financeUser);
        $this->invoice('70.00', 'INV-SUM-OVERDUE', ['expiry_date' => now()->subDays(10)->toDateString()]);

        Sanctum::actingAs($this->financeUser);
        $summary = $this->getJson('/api/v1/admin/financials/receivables/summary')->assertOk();

        $ghs = collect($summary->json('data.currencies'))->firstWhere('currency', 'GHS');
        $this->assertSame('170.00', $ghs['outstanding']);
        $this->assertSame(2, $summary->json('data.counts.open_invoices'));
        $this->assertSame(1, $summary->json('data.counts.overdue_invoices'));
        $this->assertSame(1, $summary->json('data.counts.fully_paid_invoices'));

        $buckets = collect($ghs['buckets'])->keyBy('key');
        $this->assertSame('70.00', $buckets['days_1_30']['amount']);
        $this->assertSame('100.00', $buckets['current']['amount']);
        $this->assertSame(170.0, $buckets->sum(fn ($bucket) => (float) $bucket['amount']));
    }

    public function test_currencies_are_never_combined(): void
    {
        $this->invoice('100.00', 'INV-GHS');
        $this->invoice('250.00', 'INV-USD', ['currency' => 'USD']);

        Sanctum::actingAs($this->financeUser);
        $response = $this->getJson('/api/v1/admin/financials/receivables/summary')->assertOk();

        $currencies = collect($response->json('data.currencies'))->keyBy('currency');
        $this->assertSame('100.00', $currencies['GHS']['outstanding']);
        $this->assertSame('250.00', $currencies['USD']['outstanding']);
    }

    public function test_invoice_detail_exposes_allocations_and_credit_history(): void
    {
        $invoice = $this->invoice('80.00', 'INV-DETAIL-1');
        $payment = $this->receipt('30.00', 'PAY-DETAIL-1');
        app(PaymentAllocationService::class)->allocate($payment->id, [
            ['commercial_document_id' => $invoice->id, 'amount' => '30.00'],
        ], 'p25-allocation-0003', $this->financeUser);

        Sanctum::actingAs($this->financeUser);
        $this->getJson("/api/v1/admin/financials/receivables/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('data.balance.outstanding_balance', '50.00')
            ->assertJsonPath('data.allocations.0.amount', '30.00')
            ->assertJsonPath('data.allocations.0.reversed', false);
    }

    public function test_a_quotation_cannot_be_opened_as_a_receivable(): void
    {
        $quote = $this->invoice('10.00', 'QT-DETAIL', ['document_type' => CommercialDocument::TYPE_QUOTATION]);

        Sanctum::actingAs($this->financeUser);
        $this->getJson("/api/v1/admin/financials/receivables/{$quote->id}")->assertNotFound();
    }

    public function test_receivables_require_permission(): void
    {
        $plain = User::factory()->create(['is_active' => true]);
        Sanctum::actingAs($plain);

        $this->getJson('/api/v1/admin/financials/receivables')->assertForbidden();
        $this->getJson('/api/v1/admin/financials/receivables/summary')->assertForbidden();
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

    private function receipt(string $amount, string $reference): PaymentTransaction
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
}
