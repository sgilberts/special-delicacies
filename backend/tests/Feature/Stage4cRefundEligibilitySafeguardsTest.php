<?php

namespace Tests\Feature;

use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\CustomerCreditLedgerEntry;
use App\Models\PaymentAllocation;
use App\Models\PaymentGateway;
use App\Models\PaymentReceiptIntent;
use App\Models\PaymentTransaction;
use App\Models\Permission;
use App\Models\RefundRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\CustomerCreditReversalService;
use App\Services\CustomerCreditService;
use App\Services\PaymentAllocationService;
use App\Services\RefundService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * DEC-02 Implementation Task 1 — Refund eligibility safeguards.
 *
 * Verifies that funds reserved or confirmed through RefundRequest + RefundEvent
 * cannot be allocated to invoices or classified/designated as customer credit.
 */
class Stage4cRefundEligibilitySafeguardsTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;
    private User $requester;
    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = Customer::create([
            'name' => 'Safeguard Customer',
            'phone' => '0200000950',
            'email' => 'safeguard@example.test',
            'password' => 'customer-password',
            'is_active' => true,
        ]);
        $this->requester = User::factory()->create(['is_active' => true, 'name' => 'Safeguard Requester']);
        $this->approver = User::factory()->create(['is_active' => true, 'name' => 'Safeguard Approver']);
    }

    public function test_reserved_refund_blocks_allocation_and_credit_across_all_active_states(): void
    {
        config(['stage4c.refunds.provider_submission_enabled' => true]);
        PaymentGateway::create([
            'provider' => 'paystack', 'display_name' => 'Paystack Test',
            'public_key' => 'pk_test_safeguard', 'secret_key' => 'sk_test_safeguard',
            'is_enabled' => true, 'is_default' => true,
        ]);
        $lookupAvailable = false;
        $refunds = app(RefundService::class);
        $expectedKey = $refunds->providerIdempotencyKey('safe-ref-0001');
        Http::fake(function () use (&$lookupAvailable, $expectedKey) {
            if (! $lookupAvailable) {
                throw new ConnectionException('Simulated timeout to enter submitting state');
            }

            return Http::response(['status' => true, 'data' => [
                ['id' => 881, 'status' => 'pending', 'amount' => 10000, 'currency' => 'GHS', 'reference' => $expectedKey],
            ]], 200);
        });

        $allocations = app(PaymentAllocationService::class);
        $credit = app(CustomerCreditService::class);

        $invoice = $this->invoice('100.00', 'INV-SAFE-1');
        $payment = $this->payment('100.00', 'PAY-SAFE-1', ['provider' => 'paystack', 'provider_reference' => 'PSK-SAFE-1']);

        // 1. requested state reserves full 100.00
        $refund = $refunds->create($payment->id, '100.00', 'Requested full refund', 'safe-ref-0001', $this->requester);
        $this->assertReservedAndBlocked($payment, $invoice, $allocations, $credit);

        // 2. approved state continues reserving full 100.00
        $refunds->approve($refund->id, $this->approver, 'Approved');
        $this->assertSame(RefundRequest::STATUS_APPROVED, $refund->fresh()->status);
        $this->assertReservedAndBlocked($payment, $invoice, $allocations, $credit);

        // 3. submitting state (unresolved provider call) continues reserving full 100.00
        try {
            $refunds->submit($refund->id, $this->approver);
            $this->fail('Timeout should leave refund in submitting.');
        } catch (DomainException) {
            // Expected unresolved state
        }
        $this->assertSame(RefundRequest::STATUS_SUBMITTING, $refund->fresh()->status);
        $this->assertReservedAndBlocked($payment, $invoice, $allocations, $credit);

        // 4. Reconcile into submitted state -> still reserved
        $lookupAvailable = true;
        $refunds->reconcile($refund->id, $this->approver);
        $this->assertSame(RefundRequest::STATUS_SUBMITTED, $refund->fresh()->status);
        $this->assertReservedAndBlocked($payment, $invoice, $allocations, $credit);
    }

    public function test_confirmed_full_refund_leaves_zero_allocation_or_credit_eligibility_and_does_not_double_count_events(): void
    {
        $allocations = app(PaymentAllocationService::class);
        $credit = app(CustomerCreditService::class);
        $refunds = app(RefundService::class);

        $invoice = $this->invoice('100.00', 'INV-SAFE-2');
        $payment = $this->payment('100.00', 'PAY-SAFE-2');

        $refund = $refunds->create($payment->id, '100.00', 'Full manual refund', 'safe-ref-0002', $this->requester);
        $refunds->approve($refund->id, $this->approver, 'Approved');
        $refunds->submit($refund->id, $this->approver);
        $confirmed = $refunds->confirm($refund->id, $this->approver, 'BANK-SAFE-2', 'Signed bank payout receipt');

        // Confirm multiple RefundEvent rows exist (requested, approved, submitted, confirmed)
        $this->assertGreaterThanOrEqual(4, $confirmed->events()->count());
        // Must still deduct only 100.00 once (10000 minor), never multiplied by event count.
        $this->assertSame(10000, $allocations->refundCommittedMinorForPayment($payment->id));
        $this->assertSame(0, $allocations->availableMinorForPayment($payment->id));
        $this->assertSame(0, $refunds->refundableMinor($payment->fresh()));
        $this->assertSame(0, $allocations->eligiblePayments()->total());
        $this->assertSame(0, $credit->eligibleReceipts()->total());

        // Attempting HTTP preview/allocation or classification/designation fails
        $staff = $this->staffWith([
            'financials.allocations.view',
            'financials.allocations.manage',
            'financials.deposits.manage',
            'financials.customer_credit.manage',
        ]);
        Sanctum::actingAs($staff);

        $this->getJson('/api/v1/admin/financials/payment-allocations/payments/'.$payment->id)
            ->assertOk()
            ->assertJsonPath('data.refunded_amount', '100.00')
            ->assertJsonPath('data.unallocated_amount', '0.00');

        $this->postJson('/api/v1/admin/financials/payment-allocations/preview', [
            'payment_transaction_id' => $payment->id,
            'allocations' => [['commercial_document_id' => $invoice->id, 'amount' => '1.00']],
        ])->assertConflict();

        $this->postJson('/api/v1/admin/financials/payment-allocations', [
            'payment_transaction_id' => $payment->id,
            'operation_reference' => 'safe-alloc-blocked-1',
            'allocations' => [['commercial_document_id' => $invoice->id, 'amount' => '1.00']],
        ])->assertConflict();

        $this->postJson("/api/v1/admin/customer-credit/receipts/{$payment->id}/intent", [
            'intent' => 'deposit',
            'operation_reference' => 'safe-intent-blocked-1',
            'reason' => 'Should be rejected',
        ])->assertConflict();

        $this->assertSame(0, PaymentAllocation::query()->count());
        $this->assertSame(0, PaymentReceiptIntent::query()->count());
        $this->assertSame(0, CustomerCreditLedgerEntry::query()->count());
    }

    public function test_rejected_and_failed_refunds_release_reservations_for_allocation_and_credit(): void
    {
        $allocations = app(PaymentAllocationService::class);
        $credit = app(CustomerCreditService::class);
        $refunds = app(RefundService::class);

        $invoice = $this->invoice('100.00', 'INV-SAFE-3');
        $payment1 = $this->payment('100.00', 'PAY-SAFE-3');
        $payment2 = $this->payment('100.00', 'PAY-SAFE-4');

        // Reject from requested
        $rejected = $refunds->create($payment1->id, '100.00', 'Mistaken request', 'safe-ref-0003', $this->requester);
        $this->assertSame(0, $allocations->availableMinorForPayment($payment1->id));
        $refunds->reject($rejected->id, $this->approver, 'Not eligible for refund');
        $this->assertSame(10000, $allocations->availableMinorForPayment($payment1->id));
        $this->assertSame(10000, $refunds->refundableMinor($payment1->fresh()));
        $allocations->allocate($payment1->id, [['commercial_document_id' => $invoice->id, 'amount' => '100.00']], 'safe-alloc-after-reject', $this->approver);
        $this->assertSame('0.00', $allocations->balance($invoice)['outstanding_balance']);

        // Fail from submitted
        $failed = $refunds->create($payment2->id, '100.00', 'Bank transfer bounced', 'safe-ref-0004', $this->requester);
        $refunds->approve($failed->id, $this->approver);
        $refunds->submit($failed->id, $this->approver);
        $this->assertSame(0, $allocations->availableMinorForPayment($payment2->id));

        $refunds->fail($failed->id, $this->approver, 'Transfer returned by beneficiary bank');
        $this->assertSame(10000, $allocations->availableMinorForPayment($payment2->id));
        $credit->classifyReceipt($payment2->id, 'deposit', 'safe-intent-after-fail', 'Released after failed refund', $this->approver);
        $entry = $credit->designateCredit($payment2->id, '100.00', 'safe-credit-after-fail', 'Credit after failed refund', $this->approver);
        $this->assertSame('100.00', $entry->amount);
    }

    public function test_partial_refunds_retain_exact_unrefunded_balance_and_multiple_partials_cannot_exceed_total(): void
    {
        $allocations = app(PaymentAllocationService::class);
        $credit = app(CustomerCreditService::class);
        $refunds = app(RefundService::class);

        $invoice = $this->invoice('100.00', 'INV-SAFE-5');
        $payment = $this->payment('100.00', 'PAY-SAFE-5');

        // Confirm partial refund of 35.00 + reserve partial refund of 25.00 = 60.00 committed
        $r1 = $refunds->create($payment->id, '35.00', 'Partial 1', 'safe-partial-1', $this->requester);
        $refunds->approve($r1->id, $this->approver);
        $refunds->submit($r1->id, $this->approver);
        $refunds->confirm($r1->id, $this->approver, 'PART-REF-1', 'Receipt 1');

        $r2 = $refunds->create($payment->id, '25.00', 'Partial 2', 'safe-partial-2', $this->requester);

        $this->assertSame(6000, $allocations->refundCommittedMinorForPayment($payment->id));
        $this->assertSame(4000, $allocations->availableMinorForPayment($payment->id));
        $this->assertSame(4000, $refunds->refundableMinor($payment->fresh()));

        // Third partial refund > 40.00 must fail
        try {
            $refunds->create($payment->id, '40.01', 'Over partial refund', 'safe-partial-3', $this->requester);
            $this->fail('Multiple partial refunds must not exceed refundable balance.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('refundable', strtolower($exception->getMessage()));
        }

        // Eligible listings show exact 40.00 unallocated and 60.00 refunded/reserved
        $this->assertSame('40.00', $allocations->eligiblePayments()->items()[0]['unallocated_amount']);
        $this->assertSame('60.00', $allocations->eligiblePayments()->items()[0]['refunded_amount']);
        $this->assertSame('40.00', $credit->eligibleReceipts()->items()[0]['unallocated_amount']);

        // Allocate 20.00 of the remaining 40.00 -> 20.00 left
        $allocations->allocate($payment->id, [['commercial_document_id' => $invoice->id, 'amount' => '20.00']], 'safe-partial-alloc', $this->approver);
        $this->assertSame(2000, $allocations->availableMinorForPayment($payment->id));

        // Credit designation > 20.00 must fail; 20.00 succeeds
        $credit->classifyReceipt($payment->id, 'deposit', 'safe-partial-intent', 'Remaining credit', $this->approver);
        try {
            $credit->designateCredit($payment->id, '20.01', 'safe-partial-credit-over', 'Too much', $this->approver);
            $this->fail('Credit designation must not consume refund-reserved funds.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('unallocated balance', $exception->getMessage());
        }

        $credit->designateCredit($payment->id, '20.00', 'safe-partial-credit-ok', 'Exact remainder', $this->approver);
        $this->assertSame(0, $allocations->availableMinorForPayment($payment->id));
        $this->assertSame(0, $refunds->refundableMinor($payment->fresh()));
        $this->assertSame(0, $allocations->eligiblePayments()->total());
        $this->assertSame(0, $credit->eligibleReceipts()->total());
    }

    public function test_combined_allocations_credit_reversals_and_refunds_never_exceed_received_amount(): void
    {
        $allocations = app(PaymentAllocationService::class);
        $credit = app(CustomerCreditService::class);
        $reversals = app(CustomerCreditReversalService::class);
        $refunds = app(RefundService::class);

        $invoice = $this->invoice('200.00', 'INV-SAFE-6');
        $payment = $this->payment('100.00', 'PAY-SAFE-6');

        // Allocate 40.00, designate 30.00 -> 30.00 remaining
        $allocResult = $allocations->allocate($payment->id, [['commercial_document_id' => $invoice->id, 'amount' => '40.00']], 'safe-comb-alloc-1', $this->approver);
        $credit->classifyReceipt($payment->id, 'deposit', 'safe-comb-intent-1', 'Combo', $this->approver);
        $entry = $credit->designateCredit($payment->id, '30.00', 'safe-comb-credit-1', 'Combo credit', $this->approver);

        // Refund 30.00 (confirmed) -> 0.00 remaining
        $refund = $refunds->create($payment->id, '30.00', 'Partial refund 30', 'safe-comb-refund-1', $this->requester);
        $refunds->approve($refund->id, $this->approver);
        $refunds->submit($refund->id, $this->approver);
        $refunds->confirm($refund->id, $this->approver, 'COMB-REF-1', 'Evidence');
        $this->assertSame(0, $allocations->availableMinorForPayment($payment->id));

        // Reverse 15.00 of credit and 10.00/40.00 allocation -> 15.00 + 40.00 = 55.00 released
        $revReq = $reversals->initiate($entry->id, '15.00', 'safe-comb-rev-1', 'Release 15', $this->requester);
        $reversals->approve($revReq->id, $this->approver);
        $this->assertSame(1500, $allocations->availableMinorForPayment($payment->id));

        $allocation = PaymentAllocation::findOrFail($allocResult['allocations'][0]['id']);
        $revAlloc = $allocations->reverse($allocation, 'safe-comb-alloc-rev-1', 'Release 40', $this->approver);
        // payment_unallocated_before snapshot before reversing 40.00 must be 15.00 (accounting for confirmed 30.00 refund!)
        $this->assertSame('15.00', $revAlloc['payment_unallocated_before']);
        $this->assertSame('55.00', $revAlloc['payment_unallocated_after']);
        $this->assertSame(5500, $allocations->availableMinorForPayment($payment->id));
        $this->assertSame(5500, $refunds->refundableMinor($payment->fresh()));

        // Reserve another 25.00 refund -> 30.00 left
        $refunds->create($payment->id, '25.00', 'Second partial refund', 'safe-comb-refund-2', $this->requester);
        $this->assertSame(3000, $allocations->availableMinorForPayment($payment->id));

        // 15.00 net credit + 0.00 active allocation + 55.00 refunds + 30.00 available = 100.00 received
        $totalUsedAndAvailable = $allocations->paymentAllocatedMinorForPayment($payment->id)
            + $allocations->creditDesignatedMinorForPayment($payment->id)
            + $allocations->refundCommittedMinorForPayment($payment->id)
            + $allocations->availableMinorForPayment($payment->id);
        $this->assertSame(10000, $totalUsedAndAvailable);

        try {
            $allocations->allocate($payment->id, [['commercial_document_id' => $invoice->id, 'amount' => '30.01']], 'safe-comb-over-1', $this->approver);
            $this->fail('Combined usage must never exceed received amount.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('exceeds', strtolower($exception->getMessage()));
        }
    }

    private function assertReservedAndBlocked(
        PaymentTransaction $payment,
        CommercialDocument $invoice,
        PaymentAllocationService $allocations,
        CustomerCreditService $credit
    ): void {
        $this->assertSame(0, $allocations->availableMinorForPayment($payment->id));
        $this->assertSame(0, $allocations->eligiblePayments()->total());
        $this->assertSame(0, $credit->eligibleReceipts()->total());

        try {
            $allocations->allocate($payment->id, [['commercial_document_id' => $invoice->id, 'amount' => '10.00']], 'blocked-alloc-'.$payment->id, $this->approver);
            $this->fail('Allocation must be rejected while refund reserves funds.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('exceeds', strtolower($exception->getMessage()));
        }

        try {
            $credit->classifyReceipt($payment->id, 'deposit', 'blocked-intent-'.$payment->id, 'Should fail', $this->approver);
            $this->fail('Credit classification must be rejected while refund reserves funds.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('unallocated balance', strtolower($exception->getMessage()));
        }
    }

    private function payment(string $amount, string $reference, array $overrides = []): PaymentTransaction
    {
        return PaymentTransaction::create(array_merge([
            'order_id' => null,
            'customer_id' => $this->customer->id,
            'organisation_id' => null,
            'payment_purpose' => 'invoice',
            'transaction_reference' => $reference,
            'payment_method' => 'cash',
            'provider' => 'cash',
            'amount' => $amount,
            'currency' => 'GHS',
            'status' => 'succeeded',
            'verified_at' => now(),
            'received_at' => now(),
            'reporting_date' => now()->toDateString(),
        ], $overrides));
    }

    private function invoice(string $total, string $number): CommercialDocument
    {
        return CommercialDocument::create([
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
        ]);
    }

    private function staffWith(array $slugs): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => 'Role '.uniqid(), 'slug' => 'role-'.uniqid()]);
        foreach ($slugs as $slug) {
            $permission = Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'description' => $slug]);
            $role->permissions()->syncWithoutDetaching([$permission->id]);
        }
        $user->roles()->attach($role);
        return $user;
    }
}
