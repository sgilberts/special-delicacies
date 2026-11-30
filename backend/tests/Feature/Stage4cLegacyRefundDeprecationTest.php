<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\Refund;
use App\Models\RefundEvent;
use App\Models\RefundRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\RefundGatewayService;
use App\Services\RefundService;
use App\Services\Stage4cPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use ReflectionClass;
use Tests\TestCase;

/**
 * Phase 11B — DEC-02 Task 7: Final Legacy Refund Architecture Cleanup & Deprecation.
 *
 * Verifies that:
 * - Legacy App\Models\Refund is read-only (blocks writes, allows historical reads)
 * - Active refund operations use RefundRequest, RefundEvent, and RefundService
 * - RefundGatewayService has no active dependency on legacy App\Models\Refund
 * - Historical records in `refunds` table remain intact and untouched
 * - Hubtel remains manual-only and Kora submission remains disabled by default
 */
class Stage4cLegacyRefundDeprecationTest extends TestCase
{
    use RefreshDatabase;

    private User $requester;
    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed', ['--class' => 'RoleAndPermissionSeeder']);

        $superAdminRole = Role::where('slug', 'super-admin')->firstOrFail();

        $this->requester = User::create([
            'name' => 'Refund Requester',
            'email' => 'dec02-t7-req@test.local',
            'password' => bcrypt('secret1234'),
            'is_active' => true,
        ]);
        $this->requester->roles()->attach($superAdminRole);

        $this->approver = User::create([
            'name' => 'Refund Approver',
            'email' => 'dec02-t7-app@test.local',
            'password' => bcrypt('secret1234'),
            'is_active' => true,
        ]);
        $this->approver->roles()->attach($superAdminRole);
    }

    private function makeSucceededPayment(string $amount = '100.00', string $provider = 'paystack'): PaymentTransaction
    {
        static $seq = 0;
        $seq++;

        $customer = Customer::create([
            'name' => 'Canonical Customer',
            'email' => "canon-t7-{$seq}@test.local",
            'phone' => "02000001{$seq}",
            'password' => bcrypt('secret1234'),
        ]);

        $order = Order::create([
            'order_number' => "DEC02-T7-{$seq}",
            'order_type' => Order::TYPE_DINE_IN,
            'customer_id' => $customer->id,
            'customer_name' => 'Canonical Customer',
            'customer_phone' => '0200000099',
            'status' => Order::STATUS_COMPLETED,
            'subtotal' => $amount,
            'delivery_fee' => '0.00',
            'total' => $amount,
            'payment_method' => Order::PAYMENT_METHOD_GATEWAY,
            'payment_status' => Order::PAYMENT_STATUS_PAID,
        ]);

        return PaymentTransaction::create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'transaction_reference' => "DEC02-T7-TX-{$seq}",
            'provider_reference' => "ps_dec02_t7_{$seq}",
            'payment_method' => 'gateway',
            'provider' => $provider,
            'amount' => $amount,
            'currency' => 'GHS',
            'status' => 'succeeded',
            'reporting_date' => now()->toDateString(),
            'verified_at' => now(),
            'received_at' => now(),
        ]);
    }

    private function insertHistoricalLegacyRefund(PaymentTransaction $payment, string $ref, string $amount, string $reason = 'Historical evidence'): void
    {
        DB::table('refunds')->insert([
            'refund_reference' => $ref,
            'operation_reference' => 'OP-'.$ref,
            'status' => 'completed',
            'refund_method' => 'manual',
            'payment_transaction_id' => $payment->id,
            'order_id' => $payment->order_id,
            'amount' => $amount,
            'currency' => 'GHS',
            'reason' => $reason,
            'initiated_by' => $this->requester->id,
            'initiated_by_snapshot' => $this->requester->id,
            'initiated_by_name_snapshot' => $this->requester->name,
            'initiated_by_reference_snapshot' => 'user:'.$this->requester->id,
            'requested_at' => now()->subDays(30),
            'created_at' => now()->subDays(30),
            'updated_at' => now()->subDays(30),
        ]);
    }

    public function test_legacy_refund_model_blocks_write_operations_while_allowing_historical_reads(): void
    {
        // Historical row inserted directly into legacy `refunds` table (simulating pre-DEC-02 evidence).
        $payment = $this->makeSucceededPayment('100.00');
        $this->insertHistoricalLegacyRefund($payment, 'LEG-HIST-001', '25.00');

        // Read-only access to historical evidence still works.
        $this->assertSame(1, Refund::count());
        $historical = Refund::where('refund_reference', 'LEG-HIST-001')->first();
        $this->assertNotNull($historical);
        $this->assertSame('25.00', $historical->amount);

        // Creating a new legacy Refund record is blocked.
        try {
            Refund::create([
                'refund_reference' => 'LEG-NEW-001',
                'status' => 'draft',
                'refund_method' => 'manual',
                'payment_transaction_id' => $payment->id,
                'amount' => '10.00',
                'currency' => 'GHS',
                'reason' => 'Should fail',
                'requested_at' => now(),
            ]);
            $this->fail('Expected LogicException when creating legacy Refund.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('deprecated', $e->getMessage());
        }

        // Updating a historical legacy Refund record via Eloquent is blocked.
        try {
            $historical->update(['reason' => 'Tampered']);
            $this->fail('Expected LogicException when updating legacy Refund.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('deprecated', $e->getMessage());
        }

        // Deleting a historical legacy Refund record via Eloquent is blocked.
        try {
            $historical->delete();
            $this->fail('Expected LogicException when deleting legacy Refund.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('deprecated', $e->getMessage());
        }

        // Historical record remains completely untouched.
        $this->assertSame(1, DB::table('refunds')->count());
        $this->assertSame('Historical evidence', DB::table('refunds')->where('refund_reference', 'LEG-HIST-001')->value('reason'));
    }

    public function test_canonical_refund_lifecycle_creates_refund_request_and_events_without_touching_legacy_table(): void
    {
        $payment = $this->makeSucceededPayment('120.00');
        $service = app(RefundService::class);

        $beforeLegacyCount = DB::table('refunds')->count();

        // Partial refund request -> approve -> confirm manual outcome.
        $refund = $service->create($payment->id, '40.00', 'Partial refund test', 'CANON-T7-001', $this->requester);
        $this->assertInstanceOf(RefundRequest::class, $refund);
        $this->assertSame(RefundRequest::STATUS_REQUESTED, $refund->status);
        $this->assertSame(8000, $service->refundableMinor($payment->fresh()));

        $refund = $service->approve($refund->id, $this->approver, 'Approved by second admin');
        $this->assertSame(RefundRequest::STATUS_APPROVED, $refund->status);

        $refund = $service->submit($refund->id, $this->approver);
        $this->assertSame(RefundRequest::STATUS_SUBMITTED, $refund->status);

        $refund = $service->confirm($refund->id, $this->approver, 'MAN-REF-001', 'Manual bank transfer proof');
        $this->assertSame(RefundRequest::STATUS_CONFIRMED, $refund->status);
        $this->assertSame(8000, $service->refundableMinor($payment->fresh()));

        $events = RefundEvent::where('refund_request_id', $refund->id)->pluck('action')->all();
        $this->assertSame(['requested', 'approved', 'submitted', 'confirmed'], $events);

        // Zero legacy records created.
        $this->assertSame($beforeLegacyCount, DB::table('refunds')->count());
    }

    public function test_refund_gateway_service_has_no_legacy_refund_model_methods(): void
    {
        $ref = new ReflectionClass(RefundGatewayService::class);
        $this->assertFalse($ref->hasMethod('submit'), 'Legacy Refund submit() should be removed from RefundGatewayService');
        $this->assertFalse($ref->hasMethod('verify'), 'Legacy Refund verify() should be removed from RefundGatewayService');
        $this->assertFalse($ref->hasMethod('submitPaystack'), 'Legacy submitPaystack() should be removed from RefundGatewayService');
    }

    public function test_hubtel_remains_manual_only_and_kora_submission_disabled_by_default(): void
    {
        $policy = app(Stage4cPolicy::class);
        $this->assertFalse($policy->providerSupportsRefunds('hubtel'));
        $this->assertTrue($policy->providerSupportsRefunds('paystack'));
        $this->assertTrue($policy->providerSupportsRefunds('korapay'));
        $this->assertFalse($policy->providerRefundsEnabled());
    }

    public function test_historical_legacy_refunds_do_not_corrupt_canonical_financial_reporting(): void
    {
        $payment = $this->makeSucceededPayment('100.00');

        // Insert a historical legacy row in `refunds` for the same date.
        $this->insertHistoricalLegacyRefund($payment, 'LEG-HIST-RPT-1', '100.00', 'Historical row');

        // Canonical snapshot must report 0.00 confirmed_refund_amount because no canonical RefundRequest exists.
        $response = $this->actingAs($this->approver, 'sanctum')
            ->getJson('/api/v1/admin/financials/snapshot');

        $response->assertOk();
        $this->assertSame('100.00', $response->json('data.refund_summary.gross_collected'));
        $this->assertSame('0.00', $response->json('data.refund_summary.confirmed_refund_amount'));
        $this->assertSame('100.00', $response->json('data.refund_summary.net_retained_amount'));
    }
}
