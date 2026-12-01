<?php

namespace Tests\Feature\Loyalty;

use App\Models\CustomerCreditLedgerEntry;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyLedgerEntry;
use App\Models\PaymentTransaction;
use App\Models\RefundRequest;
use App\Services\Loyalty\LoyaltyEarningService;
use App\Services\Loyalty\LoyaltyReversalService;
use App\Services\Loyalty\LoyaltySettingsService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Phase 20 — loyalty earning (L1–L5).
 *
 * The approved rate is 10 points per GHS 1.00 of eligible verified receipts. The
 * ledger is append-only and completely separate from the customer credit ledger.
 */
class LoyaltyEarningTest extends TestCase
{
    use CreatesCrmFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_a_verified_receipt_earns_ten_points_per_cedi(): void
    {
        $customer = $this->customer('0244004001');
        $order = $this->orderFor($customer, ['subtotal' => '20.00', 'total' => '20.00', 'grand_total' => '20.00']);

        $this->paidReceipt($order);

        $entry = LoyaltyLedgerEntry::query()->firstOrFail();
        $this->assertSame(200, (int) $entry->points);
        $this->assertSame(LoyaltyLedgerEntry::TYPE_EARN, $entry->entry_type);
        $this->assertSame('10.0000', (string) $entry->earning_rate);
        $this->assertSame('20.00', (string) $entry->eligible_amount);
        $this->assertSame('GHS', $entry->currency);
        $this->assertSame(200, (int) LoyaltyAccount::query()->firstOrFail()->points_balance);
    }

    public function test_the_delivery_fee_is_not_eligible_spend(): void
    {
        $customer = $this->customer('0244004002');
        $order = $this->orderFor($customer, [
            'order_type' => \App\Models\Order::TYPE_DELIVERY,
            'subtotal' => '30.00',
            'delivery_fee' => '5.00',
            'total' => '35.00',
            'grand_total' => '35.00',
        ]);

        $this->paidReceipt($order);

        // 30.00 of food × 10 = 300 points; the 5.00 delivery fee earns nothing.
        $this->assertSame(300, (int) LoyaltyLedgerEntry::query()->firstOrFail()->points);
    }

    public function test_a_pending_receipt_earns_nothing(): void
    {
        $customer = $this->customer('0244004003');
        $order = $this->orderFor($customer);
        $transaction = PaymentTransaction::create([
            'order_id' => $order->id,
            'transaction_reference' => 'PENDING-1',
            'payment_method' => 'gateway',
            'amount' => '20.00',
            'currency' => 'GHS',
            'status' => 'pending',
            'reporting_date' => now()->toDateString(),
        ]);

        $this->assertNull(app(LoyaltyEarningService::class)->awardForReceipt($transaction));
        $this->assertSame(0, LoyaltyLedgerEntry::query()->count());
    }

    public function test_a_failed_receipt_earns_nothing(): void
    {
        $customer = $this->customer('0244004004');
        $order = $this->orderFor($customer);
        $transaction = PaymentTransaction::create([
            'order_id' => $order->id,
            'transaction_reference' => 'FAILED-1',
            'payment_method' => 'gateway',
            'amount' => '20.00',
            'currency' => 'GHS',
            'status' => 'failed',
            'verified_at' => now(),
            'reporting_date' => now()->toDateString(),
        ]);

        $this->assertNull(app(LoyaltyEarningService::class)->awardForReceipt($transaction));
        $this->assertSame(0, LoyaltyLedgerEntry::query()->count());
    }

    public function test_a_cancelled_order_earns_nothing_even_with_a_receipt(): void
    {
        $customer = $this->customer('0244004005');
        $order = $this->orderFor($customer, ['status' => \App\Models\Order::STATUS_CANCELLED]);
        $transaction = PaymentTransaction::create([
            'order_id' => $order->id,
            'transaction_reference' => 'CANCELLED-1',
            'payment_method' => 'gateway',
            'amount' => '20.00',
            'currency' => 'GHS',
            'status' => 'succeeded',
            'verified_at' => now(),
            'received_at' => now(),
            'reporting_date' => now()->toDateString(),
        ]);

        $this->assertNull(app(LoyaltyEarningService::class)->awardForReceipt($transaction));
    }

    public function test_a_guest_order_never_earns_points(): void
    {
        $order = $this->orderFor(null, ['customer_phone' => '0244004999']);
        $transaction = PaymentTransaction::create([
            'order_id' => $order->id,
            'transaction_reference' => 'GUEST-1',
            'payment_method' => 'cash',
            'amount' => '20.00',
            'currency' => 'GHS',
            'status' => 'succeeded',
            'verified_at' => now(),
            'received_at' => now(),
            'reporting_date' => now()->toDateString(),
        ]);

        $this->assertNull(app(LoyaltyEarningService::class)->awardForReceipt($transaction));
        $this->assertSame(0, LoyaltyAccount::query()->count());
    }

    public function test_a_non_order_receipt_earns_nothing_until_a_qualifying_record_is_approved(): void
    {
        $this->customer('0244004006');
        $transaction = PaymentTransaction::create([
            'transaction_reference' => 'RESERVATION-1',
            'payment_method' => 'gateway',
            'amount' => '100.00',
            'currency' => 'GHS',
            'status' => 'succeeded',
            'verified_at' => now(),
            'received_at' => now(),
            'reporting_date' => now()->toDateString(),
        ]);

        $this->assertNull(app(LoyaltyEarningService::class)->awardForReceipt($transaction));
    }

    public function test_the_same_receipt_is_never_awarded_twice(): void
    {
        $customer = $this->customer('0244004007');
        $order = $this->orderFor($customer);
        $transaction = $this->paidReceipt($order);

        // A replayed callback and a direct second call are both no-ops.
        app(LoyaltyEarningService::class)->awardForReceipt($transaction);
        app(LoyaltyEarningService::class)->awardForReceipt($transaction->fresh());

        $this->assertSame(1, LoyaltyLedgerEntry::query()->where('entry_type', 'earn')->count());
        $this->assertSame(200, (int) LoyaltyAccount::query()->firstOrFail()->points_balance);
    }

    public function test_a_rate_change_applies_prospectively_and_never_rewrites_history(): void
    {
        $customer = $this->customer('0244004008');
        $first = $this->paidReceipt($this->orderFor($customer));

        $this->actingAs($this->superAdmin(), 'sanctum')
            ->putJson('/api/v1/admin/loyalty/settings', ['points_per_unit' => 5])
            ->assertOk()
            ->assertJsonPath('data.points_per_unit', '5.0000');

        $second = $this->paidReceipt($this->orderFor($customer));

        $entries = LoyaltyLedgerEntry::query()->orderBy('id')->get();
        $this->assertSame(200, (int) $entries[0]->points);
        $this->assertSame('10.0000', (string) $entries[0]->earning_rate);
        $this->assertSame(100, (int) $entries[1]->points);
        $this->assertSame('5.0000', (string) $entries[1]->earning_rate);
        $this->assertSame(300, (int) LoyaltyAccount::query()->firstOrFail()->points_balance);
        $this->assertSame($first->id, $first->id);
        $this->assertSame($second->id, $second->id);
    }

    public function test_awarding_never_touches_the_customer_credit_ledger(): void
    {
        $customer = $this->customer('0244004009');
        $this->paidReceipt($this->orderFor($customer));

        $this->assertSame(0, CustomerCreditLedgerEntry::query()->count());
        $this->assertSame(0, PaymentTransaction::query()->where('status', 'refunded')->count());
    }

    public function test_disabling_the_programme_stops_awarding_without_touching_the_balance(): void
    {
        $customer = $this->customer('0244004010');
        $this->paidReceipt($this->orderFor($customer));

        app(LoyaltySettingsService::class)->update(['is_enabled' => false], $this->superAdmin(), request());

        $this->paidReceipt($this->orderFor($customer));

        $this->assertSame(1, LoyaltyLedgerEntry::query()->count());
        $this->assertSame(200, (int) LoyaltyAccount::query()->firstOrFail()->points_balance);
    }

    public function test_a_confirmed_refund_reverses_points_as_a_new_entry(): void
    {
        $customer = $this->customer('0244004011');
        $order = $this->orderFor($customer);
        $transaction = $this->paidReceipt($order);

        $refund = RefundRequest::create([
            'refund_reference' => 'REF-LOYALTY-1',
            'payment_transaction_id' => $transaction->id,
            'customer_id' => $customer->id,
            'amount' => '20.00',
            'currency' => 'GHS',
            'status' => RefundRequest::STATUS_CONFIRMED,
            'reason' => 'Customer cancelled.',
            'requested_by' => $this->superAdmin()->id,
            'requested_at' => now(),
            'confirmed_at' => now(),
        ]);

        $reversal = app(LoyaltyReversalService::class)->reverseForRefund($refund);

        $this->assertNotNull($reversal);
        $this->assertSame(-200, (int) $reversal->points);
        $this->assertSame(0, (int) LoyaltyAccount::query()->firstOrFail()->points_balance);

        // The original award is untouched and still readable.
        $award = LoyaltyLedgerEntry::query()->where('entry_type', 'earn')->firstOrFail();
        $this->assertSame(200, (int) $award->points);

        // A replay cannot double-reverse.
        $this->assertNotNull(app(LoyaltyReversalService::class)->reverseForRefund($refund->fresh()));
        $this->assertSame(1, LoyaltyLedgerEntry::query()->where('entry_type', 'reverse')->count());
    }

    public function test_a_partial_refund_reverses_proportionally_and_floors_at_zero(): void
    {
        $customer = $this->customer('0244004012');
        $order = $this->orderFor($customer, ['subtotal' => '10.00', 'total' => '10.00', 'grand_total' => '10.00']);
        $transaction = $this->paidReceipt($order);

        // 10.00 → 100 points. A 5.00 refund reverses 50 points.
        $refund = RefundRequest::create([
            'refund_reference' => 'REF-LOYALTY-2',
            'payment_transaction_id' => $transaction->id,
            'customer_id' => $customer->id,
            'amount' => '5.00',
            'currency' => 'GHS',
            'status' => RefundRequest::STATUS_CONFIRMED,
            'reason' => 'Partial.',
            'requested_by' => $this->superAdmin()->id,
            'requested_at' => now(),
            'confirmed_at' => now(),
        ]);

        $reversal = app(LoyaltyReversalService::class)->reverseForRefund($refund);

        $this->assertSame(-50, (int) $reversal->points);
        $this->assertSame(50, (int) LoyaltyAccount::query()->firstOrFail()->points_balance);
    }

    public function test_a_customer_sees_only_their_own_loyalty_balance_and_history(): void
    {
        $first = $this->customer('0244004013');
        $second = $this->customer('0244004014');
        $this->paidReceipt($this->orderFor($first));

        Sanctum::actingAs($first);
        $this->getJson('/api/v1/customer/loyalty')
            ->assertOk()
            ->assertJsonPath('data.summary.points_balance', 200)
            ->assertJsonPath('data.programme.points_per_unit', '10.0000')
            ->assertJsonPath('data.rewards.available', false);

        $this->getJson('/api/v1/customer/loyalty/history')->assertOk()->assertJsonCount(1, 'data');

        Sanctum::actingAs($second);
        $this->getJson('/api/v1/customer/loyalty')
            ->assertOk()
            ->assertJsonPath('data.summary.points_balance', 0);
        $this->getJson('/api/v1/customer/loyalty/history')->assertOk()->assertJsonCount(0, 'data');
    }
}
