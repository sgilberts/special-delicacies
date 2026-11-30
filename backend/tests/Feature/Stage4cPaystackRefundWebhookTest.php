<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\Refund;
use App\Models\RefundEvent;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\PaymentAllocationService;
use App\Services\RefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * DEC-02 Task 2 — Paystack Refund Webhook Integration
 *
 * Tests the full webhook flow through:
 *   POST /api/v1/payments/paystack/webhook
 *   → PaymentController::webhook()
 *   → RefundGatewayService::parsePaystackRefundWebhook()
 *   → RefundService::applyGatewayOutcome()
 *
 * Coverage:
 *  - Signature validation (legacy + structured header; staleness; invalid; missing)
 *  - Non-refund events pass through unchanged (null returned → charge handler)
 *  - Unsupported refund events → 422
 *  - Malformed payload / invalid amount → 400 / 422
 *  - Refund resolution by provider ID, merchant idempotency key, ambiguous, not found
 *  - Full lifecycle: refund.processed, refund.failed, refund.pending
 *  - Submitting → reconciled → then processed in one call
 *  - Idempotency: duplicate processed, duplicate failed, stale pending after confirmed
 *  - Financial invariant after confirmed full refund (available_minor === 0)
 *  - No legacy Refund model touched
 *  - actor_name_snapshot / actor_reference_snapshot = webhook identity
 */
class Stage4cPaystackRefundWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'whsec_task2_test';
    private const WEBHOOK_URL   = '/api/v1/payments/paystack/webhook';

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = Customer::create([
            'name'     => 'Webhook Test Customer',
            'phone'    => '0200000988',
            'email'    => 'webhook-test@example.test',
            'password' => 'old-pass',
            'is_active' => true,
        ]);
    }

    // -------------------------------------------------------------------------
    // Helper factories
    // -------------------------------------------------------------------------

    private function paystackGateway(string $webhookSecret = self::WEBHOOK_SECRET): PaymentGateway
    {
        return PaymentGateway::create([
            'provider'       => 'paystack',
            'display_name'   => 'Paystack Webhook Test',
            'public_key'     => 'pk_test_whk',
            'secret_key'     => 'sk_test_whk',
            'webhook_secret' => $webhookSecret,
            'is_enabled'     => true,
            'is_default'     => true,
        ]);
    }

    private function payment(string $amount, string $ref, array $overrides = []): PaymentTransaction
    {
        return PaymentTransaction::create(array_merge([
            'order_id'                => null,
            'customer_id'             => $this->customer->id,
            'organisation_id'         => null,
            'payment_purpose'         => 'invoice',
            'transaction_reference'   => $ref,
            'payment_method'          => 'card',
            'provider'                => 'paystack',
            'provider_reference'      => 'ps_'.$ref,
            'amount'                  => $amount,
            'currency'                => 'GHS',
            'status'                  => 'succeeded',
            'verified_at'             => now(),
            'received_at'             => now(),
            'reporting_date'          => now()->toDateString(),
        ], $overrides));
    }

    /**
     * Create a submitted (provider-mode) RefundRequest for the given payment.
     * Sets status=submitted and metadata=[mode=>provider] directly so we do
     * not need a live HTTP call to Paystack during the test.
     */
    private function submittedRefund(
        PaymentTransaction $payment,
        string $refundRef,
        string $amount = '100.00',
        ?string $providerRefundReference = null,
    ): RefundRequest {
        $idempotencyKey = RefundService::deterministicProviderIdempotencyKey($refundRef);
        return RefundRequest::create([
            'payment_transaction_id'  => $payment->id,
            'customer_id'             => $this->customer->id,
            'organisation_id'         => null,
            'refund_reference'        => $refundRef,
            'provider'                => 'paystack',
            'amount'                  => $amount,
            'currency'                => 'GHS',
            'reason'                  => 'Webhook test refund',
            'status'                  => RefundRequest::STATUS_SUBMITTED,
            'requested_at'            => now(),
            'provider_refund_reference' => $providerRefundReference,
            'submitted_at'            => now(),
            'metadata'                => [
                'mode'                    => 'provider',
                'provider_idempotency_key' => $idempotencyKey,
            ],
        ]);
    }

    /**
     * Build and POST a Paystack-signed webhook payload.
     * Uses the new structured `paystack-signature` header.
     */
    private function webhookPost(string $payload, ?string $webhookSecret = self::WEBHOOK_SECRET): TestResponse
    {
        $timestamp = time();
        $sig = hash_hmac('sha512', $timestamp.'.'.$payload, $webhookSecret ?? '');
        $header = "t={$timestamp},v1=whk_test:{$sig}";

        return $this->call('POST', self::WEBHOOK_URL, [], [], [], [
            'CONTENT_TYPE'            => 'application/json',
            'HTTP_ACCEPT'             => 'application/json',
            'HTTP_PAYSTACK_SIGNATURE' => $header,
        ], $payload);
    }

    /**
     * POST with no signature headers at all — simulates missing / legacy path.
     */
    private function webhookPostNoSig(string $payload): TestResponse
    {
        return $this->call('POST', self::WEBHOOK_URL, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'  => 'application/json',
        ], $payload);
    }

    /**
     * POST with valid HMAC-SHA512 on the secret_key (legacy `x-paystack-signature` path).
     */
    private function webhookPostLegacy(string $payload, string $secretKey): TestResponse
    {
        $sig = hash_hmac('sha512', $payload, $secretKey);
        return $this->call('POST', self::WEBHOOK_URL, [], [], [], [
            'CONTENT_TYPE'           => 'application/json',
            'HTTP_ACCEPT'            => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => $sig,
        ], $payload);
    }

    private function refundPayload(
        string $event,
        string $providerRefundId,
        string $merchantReference,
        string $transactionRef,
        int $amountMinor,
        string $currency = 'GHS',
        string $status = 'processed',
        array $extra = [],
    ): string {
        return json_encode(array_merge([
            'event' => $event,
            'data'  => array_merge([
                'id'           => $providerRefundId,
                'reference'    => $merchantReference,
                'amount'       => $amountMinor,
                'currency'     => $currency,
                'status'       => $status,
                'transaction'  => ['reference' => $transactionRef],
            ], $extra),
        ], []));
    }

    // =========================================================================
    // 1. Signature validation
    // =========================================================================

    public function test_valid_signature_on_refund_event_is_accepted(): void
    {
        $gateway = $this->paystackGateway();
        $payment = $this->payment('100.00', 'SIG-TEST-1');
        $refund  = $this->submittedRefund($payment, 'refund-sig-001', '100.00', 'ps_refund_sig_001');
        $idKey   = RefundService::deterministicProviderIdempotencyKey('refund-sig-001');

        $payload = $this->refundPayload(
            'refund.processed', 'ps_refund_sig_001', $idKey, 'ps_SIG-TEST-1', 10000,
        );

        $this->webhookPost($payload)->assertOk()->assertJson(['success' => true, 'outcome' => 'processed']);
        $this->assertSame(RefundRequest::STATUS_CONFIRMED, $refund->fresh()->status);
    }

    public function test_invalid_signature_on_refund_event_returns_401(): void
    {
        $this->paystackGateway();
        $payload = $this->refundPayload('refund.processed', 'ps_x', 'ref_x', 'trx_x', 10000);

        // Wrong secret
        $this->webhookPost($payload, 'wrong_secret')->assertStatus(401)
            ->assertJson(['success' => false]);
    }

    public function test_missing_signature_header_on_refund_event_returns_401(): void
    {
        $this->paystackGateway();
        $payload = $this->refundPayload('refund.processed', 'ps_x', 'ref_x', 'trx_x', 10000);

        $this->webhookPostNoSig($payload)->assertStatus(401);
    }

    public function test_stale_signature_timestamp_returns_401(): void
    {
        $gateway = $this->paystackGateway();
        $this->payment('100.00', 'STALE-1');

        $payload   = $this->refundPayload('refund.processed', 'ps_stale', 'ref_stale', 'ps_STALE-1', 10000);
        $timestamp = time() - 400; // > 300 s threshold
        $sig       = hash_hmac('sha512', $timestamp.'.'.$payload, self::WEBHOOK_SECRET);
        $header    = "t={$timestamp},v1=whk_test:{$sig}";

        $response = $this->call('POST', self::WEBHOOK_URL, [], [], [], [
            'CONTENT_TYPE'           => 'application/json',
            'HTTP_ACCEPT'            => 'application/json',
            'HTTP_PAYSTACK_SIGNATURE' => $header,
        ], $payload);

        $response->assertStatus(401);
    }

    public function test_legacy_x_paystack_signature_header_is_accepted(): void
    {
        $gateway = $this->paystackGateway();
        $payment = $this->payment('50.00', 'LEGACY-SIG-1');
        $refund  = $this->submittedRefund($payment, 'refund-legacy-001', '50.00', 'ps_legacy_001');
        $idKey   = RefundService::deterministicProviderIdempotencyKey('refund-legacy-001');

        $payload = $this->refundPayload(
            'refund.processed', 'ps_legacy_001', $idKey, 'ps_LEGACY-SIG-1', 5000,
        );

        // Legacy signature uses secret_key (not webhook_secret)
        $this->webhookPostLegacy($payload, 'sk_test_whk')->assertOk()
            ->assertJson(['success' => true]);
    }

    // =========================================================================
    // 2. Non-refund events pass through (null returned → existing charge handler)
    // =========================================================================

    public function test_charge_success_event_does_not_enter_refund_path(): void
    {
        // charge.success events have no 'refund.' prefix and parsePaystackRefundWebhook
        // returns null immediately — they fall through to the existing charge handler.
        // We verify at service level: the method returns null for non-refund events,
        // regardless of signature.
        $gateway = $this->paystackGateway();

        /** @var \App\Services\RefundGatewayService $service */
        $service = app(\App\Services\RefundGatewayService::class);

        $payload = json_encode([
            'event' => 'charge.success',
            'data'  => ['id' => 1, 'reference' => 'charge_ref', 'amount' => 10000, 'currency' => 'GHS'],
        ]);

        // With a valid signature
        $sig    = hash_hmac('sha512', $payload, 'sk_test_whk');
        $result = $service->parsePaystackRefundWebhook($payload, $sig, '');

        $this->assertNull($result, 'parsePaystackRefundWebhook must return null for non-refund events');

        // Without any signature — still null, since the event check happens before signature
        $result2 = $service->parsePaystackRefundWebhook($payload, '', '');
        $this->assertNull($result2, 'parsePaystackRefundWebhook must return null for non-refund events even without a signature');
    }

    // =========================================================================
    // 3. Unsupported refund event
    // =========================================================================

    public function test_unsupported_refund_event_returns_422(): void
    {
        $this->paystackGateway();
        $payload = json_encode([
            'event' => 'refund.reversed',
            'data'  => ['id' => 'ps_x', 'reference' => 'ref_x', 'amount' => 10000, 'currency' => 'GHS', 'status' => 'reversed', 'transaction' => ['reference' => 'trx_x']],
        ]);

        $this->webhookPost($payload)->assertStatus(422)
            ->assertJson(['success' => false]);
    }

    // =========================================================================
    // 4. Malformed payload
    // =========================================================================

    public function test_malformed_json_with_valid_signature_returns_400(): void
    {
        $this->paystackGateway();
        // Start with 'refund' to trigger refund path, but invalid JSON
        $payload = 'refund.not-valid-json{{{';

        $timestamp = time();
        $sig       = hash_hmac('sha512', $timestamp.'.'.$payload, self::WEBHOOK_SECRET);
        $header    = "t={$timestamp},v1=whk_test:{$sig}";

        $response = $this->call('POST', self::WEBHOOK_URL, [], [], [], [
            'CONTENT_TYPE'           => 'application/json',
            'HTTP_ACCEPT'            => 'application/json',
            'HTTP_PAYSTACK_SIGNATURE' => $header,
        ], $payload);

        // malformed json that IS authenticated → 400
        $response->assertStatus(400);
    }

    public function test_refund_event_with_zero_amount_returns_400(): void
    {
        $this->paystackGateway();
        $payload = json_encode([
            'event' => 'refund.processed',
            'data'  => ['id' => 'ps_x', 'reference' => 'ref_x', 'amount' => 0, 'currency' => 'GHS', 'status' => 'processed', 'transaction' => ['reference' => 'trx_x']],
        ]);

        $this->webhookPost($payload)->assertStatus(400)
            ->assertJson(['success' => false]);
    }

    public function test_refund_event_missing_currency_returns_400(): void
    {
        $this->paystackGateway();
        $payload = json_encode([
            'event' => 'refund.processed',
            'data'  => ['id' => 'ps_x', 'reference' => 'ref_x', 'amount' => 10000, 'status' => 'processed', 'transaction' => ['reference' => 'trx_x']],
        ]);

        $this->webhookPost($payload)->assertStatus(400);
    }

    // =========================================================================
    // 5. Refund resolution
    // =========================================================================

    public function test_resolves_by_provider_refund_reference(): void
    {
        $gateway = $this->paystackGateway();
        $payment = $this->payment('200.00', 'RESOLVE-BY-ID-1');
        $refund  = $this->submittedRefund($payment, 'refund-resolve-001', '200.00', 'ps_resolve_001');
        $idKey   = RefundService::deterministicProviderIdempotencyKey('refund-resolve-001');

        $payload = $this->refundPayload(
            'refund.processed', 'ps_resolve_001', $idKey, 'ps_RESOLVE-BY-ID-1', 20000,
        );

        $this->webhookPost($payload)->assertOk()->assertJson(['success' => true]);
        $this->assertSame(RefundRequest::STATUS_CONFIRMED, $refund->fresh()->status);
    }

    public function test_resolves_by_merchant_idempotency_key_when_no_provider_id(): void
    {
        $gateway = $this->paystackGateway();
        $payment = $this->payment('75.00', 'RESOLVE-BY-REF-1');
        // No provider_refund_reference set yet (simulating submitting state that lacked it)
        $refund  = $this->submittedRefund($payment, 'refund-resolve-002', '75.00', null);
        $idKey   = RefundService::deterministicProviderIdempotencyKey('refund-resolve-002');

        $payload = $this->refundPayload(
            'refund.processed', 'ps_resolve_002', $idKey, 'ps_RESOLVE-BY-REF-1', 7500,
        );

        $this->webhookPost($payload)->assertOk()->assertJson(['success' => true]);
        $this->assertSame(RefundRequest::STATUS_CONFIRMED, $refund->fresh()->status);
    }

    public function test_unknown_provider_id_and_unknown_reference_returns_422(): void
    {
        $this->paystackGateway();

        $payload = $this->refundPayload(
            'refund.processed', 'ps_unknown_999', 'ref_unknown_999', 'trx_unknown_999', 10000,
        );

        $this->webhookPost($payload)->assertStatus(422)
            ->assertJson(['success' => false]);
    }

    public function test_ambiguous_provider_refund_reference_returns_422(): void
    {
        $gateway = $this->paystackGateway();
        $payment = $this->payment('100.00', 'AMBIG-1');

        // Two refund requests with the same provider_refund_reference
        $this->submittedRefund($payment, 'refund-ambig-001', '50.00', 'ps_ambig_shared');
        $this->submittedRefund($payment, 'refund-ambig-002', '50.00', 'ps_ambig_shared');

        $payload = $this->refundPayload(
            'refund.processed', 'ps_ambig_shared', 'ref_ambig_x', 'ps_AMBIG-1', 5000,
        );

        $this->webhookPost($payload)->assertStatus(422);
    }

    public function test_wrong_transaction_reference_in_payload_returns_422(): void
    {
        $gateway = $this->paystackGateway();
        $payment = $this->payment('100.00', 'WRONG-TXN-1');
        $refund  = $this->submittedRefund($payment, 'refund-wrong-txn-001', '100.00', 'ps_wrong_txn_001');
        $idKey   = RefundService::deterministicProviderIdempotencyKey('refund-wrong-txn-001');

        $payload = $this->refundPayload(
            'refund.processed', 'ps_wrong_txn_001', $idKey,
            'ps_DIFFERENT_TRANSACTION',   // wrong transaction reference
            10000,
        );

        $this->webhookPost($payload)->assertStatus(422);
    }

    public function test_wrong_amount_returns_422(): void
    {
        $gateway = $this->paystackGateway();
        $payment = $this->payment('100.00', 'WRONG-AMT-1');
        $refund  = $this->submittedRefund($payment, 'refund-wrong-amt-001', '100.00', 'ps_wrong_amt_001');
        $idKey   = RefundService::deterministicProviderIdempotencyKey('refund-wrong-amt-001');

        $payload = $this->refundPayload(
            'refund.processed', 'ps_wrong_amt_001', $idKey, 'ps_WRONG-AMT-1',
            9999,   // should be 10000
        );

        $this->webhookPost($payload)->assertStatus(422);
    }

    public function test_legacy_refund_model_is_never_touched(): void
    {
        // Seed a legacy Refund record — it should never be queried or modified
        // by the new webhook path.
        $gateway = $this->paystackGateway();
        $payment = $this->payment('100.00', 'LEGACY-MODEL-1');
        $refund  = $this->submittedRefund($payment, 'refund-legacy-model-001', '100.00', 'ps_legacy_model_001');
        $idKey   = RefundService::deterministicProviderIdempotencyKey('refund-legacy-model-001');

        // Legacy Refund record — should stay untouched
        $legacyCountBefore = Refund::count();

        $payload = $this->refundPayload(
            'refund.processed', 'ps_legacy_model_001', $idKey, 'ps_LEGACY-MODEL-1', 10000,
        );

        $this->webhookPost($payload)->assertOk();
        $this->assertSame($legacyCountBefore, Refund::count(), 'DEC-02: legacy Refund model must not be touched by webhook path');
    }

    // =========================================================================
    // 6. Lifecycle updates
    // =========================================================================

    public function test_refund_processed_on_submitted_refund_transitions_to_confirmed(): void
    {
        $gateway = $this->paystackGateway();
        $payment = $this->payment('100.00', 'LIFECYCLE-PROC-1');
        $refund  = $this->submittedRefund($payment, 'refund-proc-001', '100.00', 'ps_proc_001');
        $idKey   = RefundService::deterministicProviderIdempotencyKey('refund-proc-001');

        $payload = $this->refundPayload(
            'refund.processed', 'ps_proc_001', $idKey, 'ps_LIFECYCLE-PROC-1', 10000,
        );

        $response = $this->webhookPost($payload)->assertOk();
        $response->assertJson(['success' => true, 'outcome' => 'processed']);

        $fresh = $refund->fresh();
        $this->assertSame(RefundRequest::STATUS_CONFIRMED, $fresh->status);
        $this->assertNotNull($fresh->confirmed_at);
        $this->assertSame('ps_proc_001', $fresh->provider_refund_reference);

        $event = RefundEvent::where('refund_request_id', $refund->id)
            ->where('action', 'confirmed')->first();
        $this->assertNotNull($event, 'A confirmed RefundEvent must be written');
        $this->assertSame('Paystack Webhook', $event->actor_name_snapshot);
        $this->assertSame('webhook:paystack', $event->actor_reference_snapshot);
        $this->assertSame(RefundRequest::STATUS_CONFIRMED, $event->to_status);
    }

    public function test_refund_processed_on_submitting_refund_reconciles_then_confirms(): void
    {
        $gateway = $this->paystackGateway();
        $payment = $this->payment('100.00', 'LIFECYCLE-SUBMITTING-1');

        // Status = submitting (not yet submitted)
        $refund = RefundRequest::create([
            'payment_transaction_id'   => $payment->id,
            'customer_id'              => $this->customer->id,
            'organisation_id'          => null,
            'refund_reference'         => 'refund-submitting-001',
            'provider'                 => 'paystack',
            'amount'                   => '100.00',
            'currency'                 => 'GHS',
            'reason'                   => 'Submitting state test',
            'status'                   => RefundRequest::STATUS_SUBMITTING,
            'requested_at'             => now(),
            'provider_refund_reference' => null,
            'submitted_at'             => now(),
            'metadata'                 => ['mode' => 'provider'],
        ]);

        $idKey   = RefundService::deterministicProviderIdempotencyKey('refund-submitting-001');
        $payload = $this->refundPayload(
            'refund.processed', 'ps_submitting_001', $idKey, 'ps_LIFECYCLE-SUBMITTING-1', 10000,
        );

        $this->webhookPost($payload)->assertOk()->assertJson(['success' => true, 'outcome' => 'processed']);

        $fresh = $refund->fresh();
        $this->assertSame(RefundRequest::STATUS_CONFIRMED, $fresh->status);

        // Should have both a 'reconciled' and a 'confirmed' RefundEvent
        $events = RefundEvent::where('refund_request_id', $refund->id)->get();
        $this->assertTrue($events->contains('action', 'reconciled'), 'A reconciled event must be written for submitting→submitted transition');
        $this->assertTrue($events->contains('action', 'confirmed'), 'A confirmed event must be written');
    }

    public function test_refund_failed_on_submitted_transitions_to_failed(): void
    {
        $gateway = $this->paystackGateway();
        $payment = $this->payment('100.00', 'LIFECYCLE-FAIL-1');
        $refund  = $this->submittedRefund($payment, 'refund-fail-001', '100.00', 'ps_fail_001');
        $idKey   = RefundService::deterministicProviderIdempotencyKey('refund-fail-001');

        $payload = $this->refundPayload(
            'refund.failed', 'ps_fail_001', $idKey, 'ps_LIFECYCLE-FAIL-1', 10000, 'GHS', 'failed',
        );

        $this->webhookPost($payload)->assertOk()->assertJson(['success' => true, 'outcome' => 'processed']);

        $fresh = $refund->fresh();
        $this->assertSame(RefundRequest::STATUS_FAILED, $fresh->status);
        $this->assertNotNull($fresh->failed_at);

        $event = RefundEvent::where('refund_request_id', $refund->id)
            ->where('action', 'failed')->first();
        $this->assertNotNull($event);
        $this->assertSame('Paystack Webhook', $event->actor_name_snapshot);
    }

    public function test_refund_pending_on_submitted_writes_provider_pending_event_and_stays_submitted(): void
    {
        $gateway = $this->paystackGateway();
        $payment = $this->payment('100.00', 'LIFECYCLE-PEND-1');
        // No provider_refund_reference yet
        $refund  = $this->submittedRefund($payment, 'refund-pend-001', '100.00', null);
        $idKey   = RefundService::deterministicProviderIdempotencyKey('refund-pend-001');

        $payload = $this->refundPayload(
            'refund.pending', 'ps_pend_001', $idKey, 'ps_LIFECYCLE-PEND-1', 10000, 'GHS', 'pending',
        );

        $this->webhookPost($payload)->assertOk()->assertJson(['success' => true]);

        $fresh = $refund->fresh();
        $this->assertSame(RefundRequest::STATUS_SUBMITTED, $fresh->status, 'Status must stay submitted on pending event');
        $this->assertSame('ps_pend_001', $fresh->provider_refund_reference, 'Provider reference must be recorded');

        $event = RefundEvent::where('refund_request_id', $refund->id)
            ->where('action', 'provider_pending')->first();
        $this->assertNotNull($event, 'A provider_pending RefundEvent must be written');
    }

    public function test_webhook_on_non_submitting_non_submitted_status_returns_422(): void
    {
        $gateway = $this->paystackGateway();
        $payment = $this->payment('100.00', 'INVALID-STATE-1');

        // requested status — not submitting/submitted
        $refund = RefundRequest::create([
            'payment_transaction_id'   => $payment->id,
            'customer_id'              => $this->customer->id,
            'organisation_id'          => null,
            'refund_reference'         => 'refund-invalid-state-001',
            'provider'                 => 'paystack',
            'amount'                   => '100.00',
            'currency'                 => 'GHS',
            'reason'                   => 'State test',
            'status'                   => RefundRequest::STATUS_REQUESTED,
            'requested_at'             => now(),
            'provider_refund_reference' => 'ps_invalid_state_001',
            'metadata'                 => ['mode' => 'provider'],
        ]);

        $idKey   = RefundService::deterministicProviderIdempotencyKey('refund-invalid-state-001');
        $payload = $this->refundPayload(
            'refund.processed', 'ps_invalid_state_001', $idKey, 'ps_INVALID-STATE-1', 10000,
        );

        $this->webhookPost($payload)->assertStatus(422);
    }

    public function test_full_refund_confirmed_leaves_zero_refundable_balance(): void
    {
        $gateway = $this->paystackGateway();
        $payment = $this->payment('100.00', 'BALANCE-ZERO-1');
        $refund  = $this->submittedRefund($payment, 'refund-balance-001', '100.00', 'ps_balance_001');
        $idKey   = RefundService::deterministicProviderIdempotencyKey('refund-balance-001');

        $payload = $this->refundPayload(
            'refund.processed', 'ps_balance_001', $idKey, 'ps_BALANCE-ZERO-1', 10000,
        );

        $this->webhookPost($payload)->assertOk();

        $service = app(RefundService::class);
        $refundableMinor = $service->refundableMinor($payment->fresh());
        $this->assertSame(0, $refundableMinor, 'DEC-02 financial invariant: available balance must be 0 after full confirmed refund');
        $this->assertSame('0.00', PaymentAllocationService::formatMinorUnits($refundableMinor));
    }

    public function test_partial_refund_confirmed_leaves_correct_remaining_balance(): void
    {
        $gateway = $this->paystackGateway();
        $payment = $this->payment('100.00', 'BALANCE-PARTIAL-1');
        $refund  = $this->submittedRefund($payment, 'refund-partial-001', '40.00', 'ps_partial_001');
        $idKey   = RefundService::deterministicProviderIdempotencyKey('refund-partial-001');

        $payload = $this->refundPayload(
            'refund.processed', 'ps_partial_001', $idKey, 'ps_BALANCE-PARTIAL-1', 4000,
        );

        $this->webhookPost($payload)->assertOk();

        $service = app(RefundService::class);
        $refundableMinor = $service->refundableMinor($payment->fresh());
        $this->assertSame('60.00', PaymentAllocationService::formatMinorUnits($refundableMinor), '60.00 must remain after 40.00 partial refund confirmed');
    }

    // =========================================================================
    // 7. Idempotency
    // =========================================================================

    public function test_duplicate_processed_on_already_confirmed_returns_duplicate_outcome(): void
    {
        $gateway = $this->paystackGateway();
        $payment = $this->payment('100.00', 'IDEM-PROC-1');
        $refund  = $this->submittedRefund($payment, 'refund-idem-001', '100.00', 'ps_idem_001');
        $idKey   = RefundService::deterministicProviderIdempotencyKey('refund-idem-001');

        $payload = $this->refundPayload(
            'refund.processed', 'ps_idem_001', $idKey, 'ps_IDEM-PROC-1', 10000,
        );

        // First call — confirms the refund
        $this->webhookPost($payload)->assertOk()->assertJson(['outcome' => 'processed']);

        $eventsAfterFirst = RefundEvent::where('refund_request_id', $refund->id)->count();

        // Second call — idempotent duplicate
        $this->webhookPost($payload)->assertOk()->assertJson(['success' => true, 'outcome' => 'duplicate']);

        // No additional RefundEvent should be written
        $this->assertSame($eventsAfterFirst, RefundEvent::where('refund_request_id', $refund->id)->count(), 'Duplicate webhook must not write additional RefundEvent');
        $this->assertSame(RefundRequest::STATUS_CONFIRMED, $refund->fresh()->status);
    }

    public function test_duplicate_failed_on_already_failed_returns_duplicate_outcome(): void
    {
        $gateway = $this->paystackGateway();
        $payment = $this->payment('100.00', 'IDEM-FAIL-1');
        $refund  = $this->submittedRefund($payment, 'refund-idem-fail-001', '100.00', 'ps_idem_fail_001');
        $idKey   = RefundService::deterministicProviderIdempotencyKey('refund-idem-fail-001');

        $payload = $this->refundPayload(
            'refund.failed', 'ps_idem_fail_001', $idKey, 'ps_IDEM-FAIL-1', 10000, 'GHS', 'failed',
        );

        // First — fails the refund
        $this->webhookPost($payload)->assertOk()->assertJson(['outcome' => 'processed']);
        $this->assertSame(RefundRequest::STATUS_FAILED, $refund->fresh()->status);

        // Second — idempotent
        $this->webhookPost($payload)->assertOk()->assertJson(['outcome' => 'duplicate']);
        $this->assertSame(RefundRequest::STATUS_FAILED, $refund->fresh()->status);
    }

    public function test_pending_event_after_confirmed_returns_ignored_stale(): void
    {
        $gateway = $this->paystackGateway();
        $payment = $this->payment('100.00', 'IDEM-STALE-1');
        $refund  = $this->submittedRefund($payment, 'refund-idem-stale-001', '100.00', 'ps_idem_stale_001');
        $idKey   = RefundService::deterministicProviderIdempotencyKey('refund-idem-stale-001');

        // Confirm first
        $processedPayload = $this->refundPayload(
            'refund.processed', 'ps_idem_stale_001', $idKey, 'ps_IDEM-STALE-1', 10000,
        );
        $this->webhookPost($processedPayload)->assertOk()->assertJson(['outcome' => 'processed']);

        // Now send a stale pending event
        $pendingPayload = $this->refundPayload(
            'refund.pending', 'ps_idem_stale_001', $idKey, 'ps_IDEM-STALE-1', 10000, 'GHS', 'pending',
        );
        $this->webhookPost($pendingPayload)->assertOk()->assertJson(['outcome' => 'ignored_stale']);
        $this->assertSame(RefundRequest::STATUS_CONFIRMED, $refund->fresh()->status, 'Status must stay confirmed after stale pending event');
    }

    public function test_processed_event_after_failed_returns_422(): void
    {
        $gateway = $this->paystackGateway();
        $payment = $this->payment('100.00', 'IDEM-FAIL-PROC-1');
        $refund  = $this->submittedRefund($payment, 'refund-idem-fail-proc', '100.00', 'ps_idem_fail_proc');
        $idKey   = RefundService::deterministicProviderIdempotencyKey('refund-idem-fail-proc');

        // First fail it
        $failedPayload = $this->refundPayload(
            'refund.failed', 'ps_idem_fail_proc', $idKey, 'ps_IDEM-FAIL-PROC-1', 10000, 'GHS', 'failed',
        );
        $this->webhookPost($failedPayload)->assertOk()->assertJson(['outcome' => 'processed']);

        // Then try to confirm it — forbidden
        $processedPayload = $this->refundPayload(
            'refund.processed', 'ps_idem_fail_proc', $idKey, 'ps_IDEM-FAIL-PROC-1', 10000,
        );
        $this->webhookPost($processedPayload)->assertStatus(422);
        $this->assertSame(RefundRequest::STATUS_FAILED, $refund->fresh()->status);
    }

    // =========================================================================
    // 8. Webhook actor snapshots
    // =========================================================================

    public function test_refund_event_actor_snapshots_identify_as_paystack_webhook(): void
    {
        $gateway = $this->paystackGateway();
        $payment = $this->payment('100.00', 'ACTOR-SNAP-1');
        $refund  = $this->submittedRefund($payment, 'refund-actor-snap-001', '100.00', 'ps_actor_snap_001');
        $idKey   = RefundService::deterministicProviderIdempotencyKey('refund-actor-snap-001');

        $payload = $this->refundPayload(
            'refund.processed', 'ps_actor_snap_001', $idKey, 'ps_ACTOR-SNAP-1', 10000,
        );

        $this->webhookPost($payload)->assertOk();

        $event = RefundEvent::where('refund_request_id', $refund->id)
            ->where('action', 'confirmed')->firstOrFail();

        $this->assertSame('Paystack Webhook', $event->actor_name_snapshot);
        $this->assertSame('webhook:paystack', $event->actor_reference_snapshot);
        $this->assertNull($event->actor_id, 'No user actor for webhook-triggered events');
    }

    // =========================================================================
    // 9. Non-provider-mode refunds are rejected
    // =========================================================================

    public function test_manual_mode_refund_cannot_be_updated_by_webhook(): void
    {
        $gateway = $this->paystackGateway();
        $payment = $this->payment('100.00', 'MANUAL-MODE-1');

        // metadata mode = 'manual' — not provider
        $refund = RefundRequest::create([
            'payment_transaction_id'   => $payment->id,
            'customer_id'              => $this->customer->id,
            'organisation_id'          => null,
            'refund_reference'         => 'refund-manual-mode-001',
            'provider'                 => 'paystack',
            'amount'                   => '100.00',
            'currency'                 => 'GHS',
            'reason'                   => 'Manual mode',
            'status'                   => RefundRequest::STATUS_SUBMITTED,
            'requested_at'             => now(),
            'provider_refund_reference' => 'ps_manual_mode_001',
            'metadata'                 => ['mode' => 'manual'],
        ]);

        $idKey   = RefundService::deterministicProviderIdempotencyKey('refund-manual-mode-001');
        $payload = $this->refundPayload(
            'refund.processed', 'ps_manual_mode_001', $idKey, 'ps_MANUAL-MODE-1', 10000,
        );

        $this->webhookPost($payload)->assertStatus(422);
        $this->assertSame(RefundRequest::STATUS_SUBMITTED, $refund->fresh()->status);
    }
}
