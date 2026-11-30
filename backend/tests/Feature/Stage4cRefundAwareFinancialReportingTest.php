<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\RefundRequest;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 11B — DEC-02 Task 6: Refund-Aware Financial Reporting
 *
 * Verifies that the /api/v1/admin/financials/snapshot endpoint reports
 * refund amounts using the canonical RefundRequest architecture
 * (refund_requests table, status = 'confirmed') rather than
 * payment_transactions.status = 'refunded'.
 *
 * Covers all 14 scenarios specified in the task.
 */
class Stage4cRefundAwareFinancialReportingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed', ['--class' => 'RoleAndPermissionSeeder']);
        $this->admin = User::create([
            'name'      => 'Finance Admin',
            'email'     => 'rfa-admin@test.local',
            'password'  => bcrypt('secret1234'),
            'is_active' => true,
        ]);
        $this->admin->roles()->attach(Role::where('slug', 'super-admin')->firstOrFail());
    }

    // ─── Helpers ──────────────────────────────────────────────────────────────

    private function makeOrder(array $overrides = []): Order
    {
        static $seq = 0;
        $seq++;
        return Order::create(array_merge([
            'order_number'   => "RFA-{$seq}",
            'order_type'     => Order::TYPE_DINE_IN,
            'customer_name'  => 'Test Customer',
            'customer_phone' => '0200000001',
            'status'         => Order::STATUS_COMPLETED,
            'subtotal'       => '100.00',
            'delivery_fee'   => '0.00',
            'total'          => '100.00',
            'payment_method' => Order::PAYMENT_METHOD_CASH,
            'payment_status' => Order::PAYMENT_STATUS_PENDING,
        ], $overrides));
    }

    private function makeTransaction(Order $order, array $overrides = []): PaymentTransaction
    {
        static $seq = 0;
        $seq++;
        return PaymentTransaction::create(array_merge([
            'order_id'              => $order->id,
            'transaction_reference' => "RFA-TX-{$seq}",
            'payment_method'        => 'cash',
            'amount'                => $order->total,
            'currency'              => 'GHS',
            'status'                => 'succeeded',
            'reporting_date'        => now()->toDateString(),
            'received_at'           => now(),
        ], $overrides));
    }

    private function makeRefundRequest(PaymentTransaction $tx, string $status, string $amount): RefundRequest
    {
        static $seq = 0;
        $seq++;

        $confirmedAt = $status === RefundRequest::STATUS_CONFIRMED ? now() : null;
        $approvedAt  = in_array($status, [
            RefundRequest::STATUS_APPROVED,
            RefundRequest::STATUS_SUBMITTING,
            RefundRequest::STATUS_SUBMITTED,
            RefundRequest::STATUS_CONFIRMED,
        ]) ? now() : null;
        $submittedAt = in_array($status, [
            RefundRequest::STATUS_SUBMITTED,
            RefundRequest::STATUS_CONFIRMED,
        ]) ? now() : null;

        return RefundRequest::create([
            'refund_reference'       => "RFA-RR-{$seq}",
            'payment_transaction_id' => $tx->id,
            'amount'                 => $amount,
            'currency'               => 'GHS',
            'status'                 => $status,
            'reason'                 => 'Test refund',
            'requested_by'           => null,
            'requested_at'           => now(),
            'approved_at'            => $approvedAt,
            'confirmed_at'           => $confirmedAt,
            'submitted_at'           => $submittedAt,
        ]);
    }

    private function getSnapshot(): array
    {
        $response = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/financials/snapshot');
        $response->assertOk()->assertJsonPath('data.currency', 'GHS');
        return $response->json('data');
    }

    private function todayRow(array $snapshot): ?array
    {
        $today = now()->toDateString();
        return collect($snapshot['daily'])->firstWhere('date', $today);
    }

    // ─── Scenario 1: Payment with no refund ───────────────────────────────────

    public function test_scenario_1_payment_with_no_refund_shows_zero_refund_fields(): void
    {
        $order = $this->makeOrder(['total' => '80.00']);
        $this->makeTransaction($order, ['amount' => '80.00']);

        $snapshot = $this->getSnapshot();
        $today    = $this->todayRow($snapshot);

        $this->assertNotNull($today);
        $this->assertSame('80.00', $today['collected']);
        $this->assertSame('0.00', $today['confirmed_refund_amount']);
        $this->assertSame('0.00', $today['pending_refund_amount']);
        $this->assertSame(0, $today['confirmed_refund_count']);
        $this->assertSame('80.00', $today['net_retained']);

        // Snapshot-level refund_summary
        $this->assertSame('0.00', $snapshot['refund_summary']['confirmed_refund_amount']);
        $this->assertSame('0.00', $snapshot['refund_summary']['pending_refund_amount']);
        $this->assertSame('80.00', $snapshot['refund_summary']['net_retained_amount']);
    }

    // ─── Scenario 2: Payment with confirmed partial refund ────────────────────

    public function test_scenario_2_confirmed_partial_refund_reduces_net_retained(): void
    {
        $order = $this->makeOrder(['total' => '100.00']);
        $tx    = $this->makeTransaction($order, ['amount' => '100.00']);
        $this->makeRefundRequest($tx, RefundRequest::STATUS_CONFIRMED, '30.00');

        $snapshot = $this->getSnapshot();
        $today    = $this->todayRow($snapshot);

        $this->assertNotNull($today);
        $this->assertSame('100.00', $today['collected']);
        $this->assertSame('30.00', $today['confirmed_refund_amount']);
        $this->assertSame('0.00',  $today['pending_refund_amount']);
        $this->assertSame(1,       $today['confirmed_refund_count']);
        $this->assertSame('70.00', $today['net_retained']);

        $this->assertSame('30.00', $snapshot['refund_summary']['confirmed_refund_amount']);
        $this->assertSame('70.00', $snapshot['refund_summary']['net_retained_amount']);
    }

    // ─── Scenario 3: Payment with confirmed full refund ───────────────────────

    public function test_scenario_3_confirmed_full_refund_gives_zero_net_retained(): void
    {
        $order = $this->makeOrder(['total' => '55.50']);
        $tx    = $this->makeTransaction($order, ['amount' => '55.50']);
        $this->makeRefundRequest($tx, RefundRequest::STATUS_CONFIRMED, '55.50');

        $snapshot = $this->getSnapshot();
        $today    = $this->todayRow($snapshot);

        $this->assertNotNull($today);
        $this->assertSame('55.50', $today['collected']);
        $this->assertSame('55.50', $today['confirmed_refund_amount']);
        $this->assertSame('0.00',  $today['net_retained']);

        $this->assertSame('55.50', $snapshot['refund_summary']['confirmed_refund_amount']);
        $this->assertSame('0.00',  $snapshot['refund_summary']['net_retained_amount']);
    }

    // ─── Scenario 4: Requested (non-confirmed) refund excluded from confirmed ─

    public function test_scenario_4_requested_refund_excluded_from_confirmed_refund_amount(): void
    {
        $order = $this->makeOrder(['total' => '100.00']);
        $tx    = $this->makeTransaction($order, ['amount' => '100.00']);
        $this->makeRefundRequest($tx, RefundRequest::STATUS_REQUESTED, '40.00');

        $snapshot = $this->getSnapshot();
        $today    = $this->todayRow($snapshot);

        $this->assertNotNull($today);
        $this->assertSame('0.00',  $today['confirmed_refund_amount'], 'Requested refund must not appear in confirmed');
        $this->assertSame('40.00', $today['pending_refund_amount'],   'Requested refund must appear in pending');
        $this->assertSame('100.00', $today['net_retained'],           'Net retained unchanged by unconfirmed refund');
    }

    // ─── Scenario 5: Approved-not-submitted refund excluded from confirmed ────

    public function test_scenario_5_approved_refund_excluded_from_confirmed_refund_amount(): void
    {
        $order = $this->makeOrder(['total' => '100.00']);
        $tx    = $this->makeTransaction($order, ['amount' => '100.00']);
        $this->makeRefundRequest($tx, RefundRequest::STATUS_APPROVED, '50.00');

        $snapshot = $this->getSnapshot();
        $today    = $this->todayRow($snapshot);

        $this->assertNotNull($today);
        $this->assertSame('0.00',  $today['confirmed_refund_amount']);
        $this->assertSame('50.00', $today['pending_refund_amount']);
        $this->assertSame('100.00', $today['net_retained']);
    }

    // ─── Scenario 6: Submitted-not-confirmed refund excluded from confirmed ───

    public function test_scenario_6_submitted_refund_excluded_from_confirmed_refund_amount(): void
    {
        $order = $this->makeOrder(['total' => '100.00']);
        $tx    = $this->makeTransaction($order, ['amount' => '100.00']);
        $this->makeRefundRequest($tx, RefundRequest::STATUS_SUBMITTED, '25.00');

        $snapshot = $this->getSnapshot();
        $today    = $this->todayRow($snapshot);

        $this->assertNotNull($today);
        $this->assertSame('0.00',  $today['confirmed_refund_amount']);
        $this->assertSame('25.00', $today['pending_refund_amount']);
        $this->assertSame('100.00', $today['net_retained']);
    }

    // ─── Scenario 7: Failed refund excluded from confirmed and pending ─────────

    public function test_scenario_7_failed_refund_excluded_from_both_confirmed_and_pending(): void
    {
        $order = $this->makeOrder(['total' => '100.00']);
        $tx    = $this->makeTransaction($order, ['amount' => '100.00']);
        $this->makeRefundRequest($tx, RefundRequest::STATUS_FAILED, '20.00');

        $snapshot = $this->getSnapshot();
        $today    = $this->todayRow($snapshot);

        $this->assertNotNull($today);
        $this->assertSame('0.00',  $today['confirmed_refund_amount'], 'Failed refund must not appear in confirmed');
        $this->assertSame('0.00',  $today['pending_refund_amount'],   'Failed refund must not appear in pending');
        $this->assertSame('100.00', $today['net_retained']);
    }

    // ─── Scenario 8: Multiple confirmed partials against one payment ──────────

    public function test_scenario_8_multiple_confirmed_partial_refunds_accumulate(): void
    {
        $order = $this->makeOrder(['total' => '200.00']);
        $tx    = $this->makeTransaction($order, ['amount' => '200.00']);
        $this->makeRefundRequest($tx, RefundRequest::STATUS_CONFIRMED, '30.00');
        $this->makeRefundRequest($tx, RefundRequest::STATUS_CONFIRMED, '20.00');

        $snapshot = $this->getSnapshot();
        $today    = $this->todayRow($snapshot);

        $this->assertNotNull($today);
        $this->assertSame('200.00', $today['collected']);
        $this->assertSame('50.00',  $today['confirmed_refund_amount']);
        $this->assertSame(2,        $today['confirmed_refund_count']);
        $this->assertSame('150.00', $today['net_retained']);
    }

    // ─── Scenario 9: Net retained cannot go negative ──────────────────────────

    public function test_scenario_9_net_retained_capped_at_zero(): void
    {
        // Edge case: refund requests exceed the transaction amount (data anomaly).
        // Net retained must be clamped to 0 — never negative.
        $order = $this->makeOrder(['total' => '50.00']);
        $tx    = $this->makeTransaction($order, ['amount' => '50.00']);
        $this->makeRefundRequest($tx, RefundRequest::STATUS_CONFIRMED, '60.00');

        $snapshot = $this->getSnapshot();
        $today    = $this->todayRow($snapshot);

        $this->assertNotNull($today);
        $this->assertSame('60.00', $today['confirmed_refund_amount']);
        $this->assertSame('0.00',  $today['net_retained'], 'Net retained must never go below 0');
        $this->assertSame('0.00',  $snapshot['refund_summary']['net_retained_amount']);
    }

    // ─── Scenario 10: No double-counting when status = 'refunded' ────────────

    public function test_scenario_10_no_double_counting_when_payment_status_is_refunded(): void
    {
        // The payment_transactions row has status='refunded' (set by webhook handler).
        // The canonical RefundRequest is also confirmed.
        // The canonical confirmed amount must be used — no double deduction.
        $order = $this->makeOrder(['total' => '80.00']);
        $tx    = $this->makeTransaction($order, [
            'amount' => '80.00',
            'status' => 'refunded', // legacy status on payment transaction
        ]);
        $this->makeRefundRequest($tx, RefundRequest::STATUS_CONFIRMED, '80.00');

        $snapshot = $this->getSnapshot();
        $today    = $this->todayRow($snapshot);

        $this->assertNotNull($today);
        // The 'collected' field only counts pt.status = 'succeeded'; a 'refunded' transaction does not count.
        $this->assertSame('0.00',  $today['collected'], 'pt.status=refunded is NOT in collected');
        $this->assertSame('80.00', $today['confirmed_refund_amount'], 'Canonical confirmed refund is from refund_requests');
        // Because collected = 0 and refund = 80, net_retained is clamped to 0.
        $this->assertSame('0.00',  $today['net_retained']);

        // Legacy refunded_amount still reflects the transaction-status approach (backward-compat).
        $this->assertSame('80.00', $today['refunded_amount'], 'Legacy refunded_amount field preserved');
    }

    // ─── Scenario 11: Multiple transactions on different dates ────────────────

    public function test_scenario_11_refund_amounts_are_attributed_to_the_correct_date(): void
    {
        $yesterday = now()->subDay()->toDateString();
        $today     = now()->toDateString();

        $orderYesterday = $this->makeOrder(['total' => '100.00']);
        $txYesterday    = $this->makeTransaction($orderYesterday, [
            'amount'         => '100.00',
            'reporting_date' => $yesterday,
        ]);
        $this->makeRefundRequest($txYesterday, RefundRequest::STATUS_CONFIRMED, '25.00');

        $orderToday = $this->makeOrder(['total' => '100.00']);
        $txToday    = $this->makeTransaction($orderToday, [
            'amount'         => '100.00',
            'reporting_date' => $today,
        ]);
        $this->makeRefundRequest($txToday, RefundRequest::STATUS_CONFIRMED, '10.00');

        $snapshot = $this->getSnapshot();
        $daily    = collect($snapshot['daily']);

        $rowYesterday = $daily->firstWhere('date', $yesterday);
        $rowToday     = $daily->firstWhere('date', $today);

        $this->assertNotNull($rowYesterday);
        $this->assertNotNull($rowToday);

        $this->assertSame('25.00', $rowYesterday['confirmed_refund_amount']);
        $this->assertSame('75.00', $rowYesterday['net_retained']);

        $this->assertSame('10.00', $rowToday['confirmed_refund_amount']);
        $this->assertSame('90.00', $rowToday['net_retained']);

        // Snapshot-level totals across both days.
        $this->assertSame('35.00',  $snapshot['refund_summary']['confirmed_refund_amount']);
        $this->assertSame('200.00', $snapshot['refund_summary']['gross_collected']);
        $this->assertSame('165.00', $snapshot['refund_summary']['net_retained_amount']);
    }

    // ─── Scenario 12: Mixed confirmed + pending refunds on same transaction ───

    public function test_scenario_12_mix_of_confirmed_and_pending_refunds_on_same_payment(): void
    {
        $order = $this->makeOrder(['total' => '150.00']);
        $tx    = $this->makeTransaction($order, ['amount' => '150.00']);
        $this->makeRefundRequest($tx, RefundRequest::STATUS_CONFIRMED, '50.00');
        $this->makeRefundRequest($tx, RefundRequest::STATUS_REQUESTED, '30.00');

        $snapshot = $this->getSnapshot();
        $today    = $this->todayRow($snapshot);

        $this->assertNotNull($today);
        $this->assertSame('50.00',  $today['confirmed_refund_amount']);
        $this->assertSame('30.00',  $today['pending_refund_amount']);
        $this->assertSame('100.00', $today['net_retained']);
    }

    // ─── Scenario 13: GHS minor-unit arithmetic precision ────────────────────

    public function test_scenario_13_ghs_minor_unit_precision_with_paise_level_amounts(): void
    {
        // Test exact penny-level amounts that could expose float rounding issues.
        $order = $this->makeOrder(['total' => '99.99']);
        $tx    = $this->makeTransaction($order, ['amount' => '99.99']);
        $this->makeRefundRequest($tx, RefundRequest::STATUS_CONFIRMED, '33.33');

        $snapshot = $this->getSnapshot();
        $today    = $this->todayRow($snapshot);

        $this->assertNotNull($today);
        $this->assertSame('99.99', $today['collected']);
        $this->assertSame('33.33', $today['confirmed_refund_amount']);
        // 99.99 - 33.33 = 66.66 (exact integer arithmetic: 9999 - 3333 = 6666 minor units)
        $this->assertSame('66.66', $today['net_retained']);
    }

    // ─── Scenario 14: Empty snapshot (no transactions) ────────────────────────

    public function test_scenario_14_empty_snapshot_returns_zero_refund_summary(): void
    {
        // No orders or transactions at all.
        $snapshot = $this->getSnapshot();

        $this->assertSame([], $snapshot['daily']);
        $this->assertSame('0.00', $snapshot['refund_summary']['gross_collected']);
        $this->assertSame('0.00', $snapshot['refund_summary']['confirmed_refund_amount']);
        $this->assertSame('0.00', $snapshot['refund_summary']['pending_refund_amount']);
        $this->assertSame('0.00', $snapshot['refund_summary']['net_retained_amount']);
    }

    // ─── Scenario 14b: Snapshot structure integrity ───────────────────────────

    public function test_snapshot_response_contains_required_refund_fields(): void
    {
        $order = $this->makeOrder(['total' => '50.00']);
        $tx    = $this->makeTransaction($order, ['amount' => '50.00']);
        $this->makeRefundRequest($tx, RefundRequest::STATUS_CONFIRMED, '10.00');

        $response = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/financials/snapshot');

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'refund_summary' => [
                        'gross_collected',
                        'confirmed_refund_amount',
                        'pending_refund_amount',
                        'net_retained_amount',
                    ],
                    'daily' => [
                        '*' => [
                            'date',
                            'collected',
                            'confirmed_refund_amount',
                            'pending_refund_amount',
                            'confirmed_refund_count',
                            'net_retained',
                            // Legacy fields still present
                            'refunded_amount',
                            'refunded_count',
                        ],
                    ],
                ],
            ]);
    }

    // ─── Regression: Legacy FinancialManagementTest assertions still hold ─────

    public function test_legacy_snapshot_still_aggregates_successful_receipts_correctly(): void
    {
        $paidOrder    = $this->makeOrder(['total' => '50.00', 'payment_status' => 'paid']);
        $pendingOrder = $this->makeOrder(['total' => '18.25']);

        $this->makeTransaction($paidOrder, [
            'amount'         => '50.00',
            'status'         => 'succeeded',
            'reporting_date' => now()->toDateString(),
            'received_at'    => now(),
        ]);
        $this->makeTransaction($pendingOrder, [
            'amount'         => '18.25',
            'status'         => 'pending',
            'reporting_date' => now()->toDateString(),
        ]);

        $snapshot = $this->getSnapshot();
        $today    = $this->todayRow($snapshot);

        $this->assertNotNull($today);
        $this->assertSame('50.00', $today['collected']);
        $this->assertSame('18.25', $today['outstanding']);
        $this->assertSame(1, $today['paid_orders']);
        // No refund requests → all refund fields should be zero.
        $this->assertSame('0.00', $today['confirmed_refund_amount']);
        $this->assertSame('0.00', $today['pending_refund_amount']);
        $this->assertSame('50.00', $today['net_retained']);
    }
}
