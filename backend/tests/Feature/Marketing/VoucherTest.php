<?php

namespace Tests\Feature\Marketing;

use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use App\Services\Marketing\VoucherService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Phase 20 — vouchers under decision V3 (owner approved): a redemption is
 * recorded and never changes `orders.total` or the amount charged by the gateway.
 */
class VoucherTest extends TestCase
{
    use CreatesCrmFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_a_fixed_voucher_can_be_created_with_a_mandatory_total_limit(): void
    {
        $response = $this->actingAs($this->superAdmin(), 'sanctum')
            ->postJson('/api/v1/admin/vouchers', [
                'code' => 'welcome-20',
                'name' => 'Welcome',
                'discount_value' => 20,
                'usage_limit_total' => 50,
            ])
            ->assertCreated()
            ->assertJsonPath('data.code', 'WELCOME-20')
            ->assertJsonPath('data.apply_to_order_total', false);

        $this->assertSame('fixed', $response->json('data.discount_type'));
    }

    public function test_a_voucher_without_a_total_limit_is_rejected(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum')
            ->postJson('/api/v1/admin/vouchers', ['code' => 'NOLIMIT', 'discount_value' => 10])
            ->assertStatus(422);
    }

    public function test_a_percentage_voucher_is_not_approved(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum')
            ->postJson('/api/v1/admin/vouchers', [
                'code' => 'PERCENT10',
                'discount_type' => 'percent',
                'discount_value' => 10,
                'usage_limit_total' => 10,
            ])
            ->assertStatus(422);
    }

    public function test_a_duplicate_code_is_rejected(): void
    {
        $this->voucher(['code' => 'DUP-1']);

        $this->actingAs($this->superAdmin(), 'sanctum')
            ->postJson('/api/v1/admin/vouchers', ['code' => 'dup-1', 'discount_value' => 5, 'usage_limit_total' => 5])
            ->assertStatus(422);
    }

    public function test_redeeming_records_the_redemption_and_leaves_the_order_total_and_gateway_amount_unchanged(): void
    {
        $customer = $this->customer('0244007001');
        $order = $this->orderFor($customer, ['subtotal' => '40.00', 'total' => '40.00', 'grand_total' => '40.00']);
        $transaction = $this->paidReceipt($order);

        $voucher = $this->voucher(['code' => 'SAVE-15', 'discount_value' => '15.00']);
        app(VoucherService::class)->issue($voucher, $customer, $this->superAdmin(), request());

        $orderBefore = DB::table('orders')->where('id', $order->id)->first();
        $paymentBefore = DB::table('payment_transactions')->where('id', $transaction->id)->first();

        $redemption = app(VoucherService::class)->redeem($voucher, $customer, $order->fresh(), $this->superAdmin(), request());

        $this->assertSame('15.00', (string) $redemption->discount_amount);
        $this->assertSame(VoucherRedemption::STATUS_APPLIED, $redemption->status);

        $orderAfter = DB::table('orders')->where('id', $order->id)->first();
        $paymentAfter = DB::table('payment_transactions')->where('id', $transaction->id)->first();

        $this->assertSame((string) $orderBefore->total, (string) $orderAfter->total);
        $this->assertSame((string) $orderBefore->grand_total, (string) $orderAfter->grand_total);
        $this->assertSame((string) $paymentBefore->amount, (string) $paymentAfter->amount);
        $this->assertSame(1, PaymentTransaction::query()->count());
    }

    public function test_a_voucher_that_was_not_issued_to_the_customer_is_rejected(): void
    {
        $customer = $this->customer('0244007002');
        $order = $this->orderFor($customer);
        $voucher = $this->voucher(['code' => 'TARGETED']);

        $this->expectException(\DomainException::class);
        app(VoucherService::class)->redeem($voucher, $customer, $order, $this->superAdmin(), request());
    }

    public function test_a_duplicate_redemption_on_the_same_order_is_prevented(): void
    {
        $customer = $this->customer('0244007003');
        $order = $this->orderFor($customer);
        $voucher = $this->voucher(['code' => 'ONCE-1']);
        app(VoucherService::class)->issue($voucher, $customer, $this->superAdmin(), request());

        app(VoucherService::class)->redeem($voucher, $customer, $order, $this->superAdmin(), request());

        $this->expectException(\DomainException::class);
        app(VoucherService::class)->redeem($voucher, $customer, $order, $this->superAdmin(), request());
    }

    public function test_one_voucher_per_order_is_enforced(): void
    {
        $customer = $this->customer('0244007004');
        $order = $this->orderFor($customer);
        $first = $this->voucher(['code' => 'FIRST-1']);
        $second = $this->voucher(['code' => 'SECOND-1']);

        foreach ([$first, $second] as $voucher) {
            app(VoucherService::class)->issue($voucher, $customer, $this->superAdmin(), request());
        }

        app(VoucherService::class)->redeem($first, $customer, $order, $this->superAdmin(), request());

        $this->expectException(\DomainException::class);
        app(VoucherService::class)->redeem($second, $customer, $order, $this->superAdmin(), request());
    }

    public function test_a_voucher_for_another_customers_order_is_rejected(): void
    {
        $owner = $this->customer('0244007005');
        $stranger = $this->customer('0244007006');
        $order = $this->orderFor($owner);
        $voucher = $this->voucher(['code' => 'NOTYOURS']);
        app(VoucherService::class)->issue($voucher, $stranger, $this->superAdmin(), request());

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(VoucherService::class)->redeem($voucher, $stranger, $order, $this->superAdmin(), request());
    }

    public function test_an_expired_voucher_is_rejected(): void
    {
        $customer = $this->customer('0244007007');
        $order = $this->orderFor($customer);
        $voucher = $this->voucher(['code' => 'EXPIRED-1', 'ends_at' => now()->subDay()]);
        app(VoucherService::class)->issue($voucher, $customer, $this->superAdmin(), request());

        $this->expectException(\DomainException::class);
        app(VoucherService::class)->redeem($voucher, $customer, $order, $this->superAdmin(), request());
    }

    public function test_the_redemption_is_reversible_and_audited(): void
    {
        $customer = $this->customer('0244007008');
        $order = $this->orderFor($customer);
        $voucher = $this->voucher(['code' => 'REVERSIBLE-1']);
        app(VoucherService::class)->issue($voucher, $customer, $this->superAdmin(), request());
        $redemption = app(VoucherService::class)->redeem($voucher, $customer, $order, $this->superAdmin(), request());

        $this->actingAs($this->superAdmin(), 'sanctum')
            ->postJson('/api/v1/admin/vouchers/redemptions/'.$redemption->id.'/reverse', ['reason' => 'Order cancelled by the customer.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'reversed');

        $this->assertSame(VoucherRedemption::STATUS_REVERSED, $redemption->refresh()->status);
    }

    public function test_voucher_management_requires_its_permission(): void
    {
        $this->actingAs($this->staffWith(['marketing.view']), 'sanctum')
            ->postJson('/api/v1/admin/vouchers', ['code' => 'NOPE-1', 'discount_value' => 5, 'usage_limit_total' => 5])
            ->assertForbidden();
    }

    public function test_the_listing_states_that_totals_are_never_changed(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/vouchers')
            ->assertOk()
            ->assertJsonPath('policy.apply_to_order_total', false);
    }

    private function voucher(array $overrides = []): Voucher
    {
        return Voucher::create(array_merge([
            'code' => 'CODE-'.random_int(1000, 9999),
            'name' => 'Test voucher',
            'discount_type' => Voucher::DISCOUNT_FIXED,
            'discount_value' => '10.00',
            'currency' => 'GHS',
            'usage_limit_total' => 100,
            'usage_limit_per_customer' => 1,
            'eligibility' => Voucher::ELIGIBILITY_SPECIFIC_CUSTOMERS,
            'service_scope' => Voucher::SCOPE_ORDER,
            'is_active' => true,
            'created_by' => $this->superAdmin()->id,
        ], $overrides));
    }
}
