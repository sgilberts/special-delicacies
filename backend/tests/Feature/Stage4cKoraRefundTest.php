<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\Refund;
use App\Models\RefundEvent;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\GatewayPaymentService;
use App\Services\PaymentAllocationService;
use App\Services\RefundService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class Stage4cKoraRefundTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_URL = '/api/v1/payments/korapay/webhook';
    private const SECRET_KEY  = 'sk_test_kora_refund_secret';

    private Customer $customer;
    private User $requester;
    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('stage4c.refunds.provider_submission_enabled', true);

        $this->customer = Customer::create([
            'name'      => 'Kora Refund Customer',
            'phone'     => '0200000977',
            'email'     => 'kora-refund@example.test',
            'password'  => 'old-password',
            'is_active' => true,
        ]);
        $this->requester = User::factory()->create(['is_active' => true, 'name' => 'Kora Requester']);
        $this->approver  = User::factory()->create(['is_active' => true, 'name' => 'Kora Approver']);
    }

    private function koraGateway(): PaymentGateway
    {
        return PaymentGateway::create([
            'provider'     => 'korapay',
            'display_name' => 'Kora Test',
            'public_key'   => 'pk_test_kora_refund',
            'secret_key'   => self::SECRET_KEY,
            'is_enabled'   => true,
            'is_default'   => true,
        ]);
    }

    private function koraPayment(string $amount = '100.00', string $ref = 'KORA-PAY-1', string $currency = 'GHS'): PaymentTransaction
    {
        return PaymentTransaction::create([
            'order_id'              => null,
            'customer_id'           => $this->customer->id,
            'organisation_id'       => null,
            'payment_purpose'       => 'invoice',
            'transaction_reference' => $ref,
            'payment_method'        => 'mobile_money',
            'provider'              => 'korapay',
            'provider_reference'    => 'kora_txn_'.$ref,
            'amount'                => $amount,
            'currency'              => $currency,
            'status'                => 'succeeded',
            'verified_at'           => now(),
            'received_at'           => now(),
            'reporting_date'        => now()->toDateString(),
        ]);
    }

    private function koraWebhookPost(array $body, ?string $secretKey = self::SECRET_KEY): TestResponse
    {
        $payload = json_encode($body);
        $sig = $secretKey !== null && isset($body['data']) && is_array($body['data'])
            ? hash_hmac('sha256', (string) json_encode($body['data']), $secretKey)
            : '';

        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'  => 'application/json',
        ];
        if ($sig !== '') {
            $headers['HTTP_X_KORAPAY_SIGNATURE'] = $sig;
        }

        return $this->call('POST', self::WEBHOOK_URL, [], [], [], $headers, (string) $payload);
    }

    public function test_kora_full_refund_initiation_uses_major_units_and_stays_submitted(): void
    {
        $this->koraGateway();
        $payment = $this->koraPayment('125.50', 'KORA-FULL-1');
        $service = app(RefundService::class);

        $refund = $service->create($payment->id, '125.50', 'Full Kora refund', 'kora-ref-full-001', $this->requester);
        $service->approve($refund->id, $this->approver);
        $expectedKey = RefundService::deterministicProviderIdempotencyKey('kora-ref-full-001');

        Http::fake([
            'https://api.korapay.com/merchant/api/v1/refunds/initiate' => function ($request) use ($expectedKey) {
                $data = $request->data();
                $this->assertSame('KORA-FULL-1', $data['payment_reference']);
                $this->assertSame($expectedKey, $data['reference']);
                $this->assertLessThanOrEqual(50, strlen($data['reference']));
                $this->assertEquals(125.5, $data['amount']);

                return Http::response([
                    'status'  => true,
                    'message' => 'Refund successfully initiated',
                    'data'    => [
                        'refund_reference'  => $expectedKey,
                        'status'            => 'processing',
                        'payment_reference' => 'KORA-FULL-1',
                        'amount_returned'   => 125.5,
                        'currency'          => 'GHS',
                    ],
                ], 200);
            },
        ]);

        $submitted = $service->submit($refund->id, $this->approver);

        $this->assertSame(RefundRequest::STATUS_SUBMITTED, $submitted->status);
        $this->assertSame('korapay', $submitted->provider);
        $this->assertSame($expectedKey, $submitted->provider_refund_reference);
        $this->assertSame(0, $service->refundableMinor($payment->fresh()));
    }

    public function test_kora_partial_refunds_respect_cumulative_limit(): void
    {
        $this->koraGateway();
        $payment = $this->koraPayment('100.00', 'KORA-PARTIAL-1');
        $service = app(RefundService::class);

        Http::fake([
            'https://api.korapay.com/merchant/api/v1/refunds/initiate' => fn ($req) => Http::response([
                'status' => true,
                'data'   => [
                    'refund_reference'  => $req->data()['reference'],
                    'status'            => 'processing',
                    'payment_reference' => 'KORA-PARTIAL-1',
                    'amount_returned'   => $req->data()['amount'],
                    'currency'          => 'GHS',
                ],
            ], 200),
        ]);

        $r1 = $service->create($payment->id, '40.25', 'Partial 1', 'kora-ref-part-001', $this->requester);
        $service->approve($r1->id, $this->approver);
        $service->submit($r1->id, $this->approver);

        $this->assertSame('59.75', PaymentAllocationService::formatMinorUnits($service->refundableMinor($payment->fresh())));

        $this->expectException(DomainException::class);
        $service->create($payment->id, '60.00', 'Exceeds remaining', 'kora-ref-part-002', $this->requester);
    }

    public function test_kora_provider_rejection_returns_refund_to_approved(): void
    {
        $this->koraGateway();
        $payment = $this->koraPayment('50.00', 'KORA-REJ-1');
        $service = app(RefundService::class);

        $refund = $service->create($payment->id, '50.00', 'Reject test', 'kora-ref-rej-001', $this->requester);
        $service->approve($refund->id, $this->approver);

        Http::fake([
            'https://api.korapay.com/merchant/api/v1/refunds/initiate' => Http::response([
                'status'  => false,
                'message' => 'Insufficient balance',
            ], 400),
        ]);

        try {
            $service->submit($refund->id, $this->approver);
            $this->fail('Expected DomainException on Kora rejection');
        } catch (DomainException) {
            $this->assertSame(RefundRequest::STATUS_APPROVED, $refund->fresh()->status);
        }
    }

    public function test_kora_network_timeout_holds_submitting_and_reconciles_via_status_lookup(): void
    {
        $this->koraGateway();
        $payment = $this->koraPayment('80.00', 'KORA-TIMEOUT-1');
        $service = app(RefundService::class);

        $refund = $service->create($payment->id, '80.00', 'Timeout test', 'kora-ref-timeout-001', $this->requester);
        $service->approve($refund->id, $this->approver);
        $expectedKey = RefundService::deterministicProviderIdempotencyKey('kora-ref-timeout-001');

        Http::fake([
            'https://api.korapay.com/merchant/api/v1/refunds/initiate' => fn () => throw new ConnectionException('Timed out'),
            'https://api.korapay.com/merchant/api/v1/refunds/'.$expectedKey => Http::response([
                'status' => true,
                'data'   => [
                    'refund_reference' => $expectedKey,
                    'status'           => 'success',
                    'amount_returned'  => 80,
                    'currency'         => 'GHS',
                ],
            ], 200),
        ]);

        try {
            $service->submit($refund->id, $this->approver);
            $this->fail('Expected DomainException on timeout');
        } catch (DomainException) {
            $this->assertSame(RefundRequest::STATUS_SUBMITTING, $refund->fresh()->status);
        }

        $reconciled = $service->reconcile($refund->id, $this->approver);
        $this->assertSame(RefundRequest::STATUS_SUBMITTED, $reconciled->status);

        $confirmed = $service->confirm($refund->id, $this->approver, null, null);
        $this->assertSame(RefundRequest::STATUS_CONFIRMED, $confirmed->status);
    }

    public function test_kora_webhook_confirms_and_fails_refunds_idempotently_with_signature_checks(): void
    {
        $this->koraGateway();
        $payment = $this->koraPayment('100.00', 'KORA-WH-1');
        $service = app(RefundService::class);

        $refund = $service->create($payment->id, '100.00', 'Webhook confirm', 'kora-ref-wh-001', $this->requester);
        $service->approve($refund->id, $this->approver);
        $idKey = RefundService::deterministicProviderIdempotencyKey('kora-ref-wh-001');

        Http::fake([
            'https://api.korapay.com/merchant/api/v1/refunds/initiate' => Http::response([
                'status' => true,
                'data'   => [
                    'refund_reference'  => $idKey,
                    'status'            => 'processing',
                    'payment_reference' => 'KORA-WH-1',
                    'amount_returned'   => 100,
                    'currency'          => 'GHS',
                ],
            ], 200),
        ]);
        $service->submit($refund->id, $this->approver);

        $successBody = [
            'event' => 'refund.success',
            'data'  => [
                'amount'            => 100,
                'fee'               => 0,
                'currency'          => 'GHS',
                'status'            => 'success',
                'reference'         => $idKey,
                'payment_reference' => 'KORA-WH-1',
                'refund_date'       => now()->toIso8601String(),
            ],
        ];

        // Missing / invalid signatures -> 401
        $this->koraWebhookPost($successBody, null)->assertStatus(401);
        $this->koraWebhookPost($successBody, 'wrong_secret')->assertStatus(401);

        // Unsupported refund.* event -> 422
        $this->koraWebhookPost(array_merge($successBody, ['event' => 'refund.reversed']))->assertStatus(422);

        // Malformed amount -> 400
        $badAmount = $successBody;
        $badAmount['data']['amount'] = 0;
        $this->koraWebhookPost($badAmount)->assertStatus(400);

        // Wrong payment reference -> 422
        $wrongPayment = $successBody;
        $wrongPayment['data']['payment_reference'] = 'WRONG-PAYMENT-REF';
        $this->koraWebhookPost($wrongPayment)->assertStatus(422);

        // Valid refund.success -> 200 processed
        $this->koraWebhookPost($successBody)->assertOk()->assertJson(['success' => true, 'outcome' => 'processed']);
        $this->assertSame(RefundRequest::STATUS_CONFIRMED, $refund->fresh()->status);
        $this->assertSame(0, $service->refundableMinor($payment->fresh()));
        $this->assertSame(0, Refund::count());

        $event = RefundEvent::where('refund_request_id', $refund->id)->where('action', 'confirmed')->firstOrFail();
        $this->assertSame('Kora Webhook', $event->actor_name_snapshot);
        $this->assertSame('webhook:korapay', $event->actor_reference_snapshot);

        // Duplicate delivery -> 200 duplicate
        $this->koraWebhookPost($successBody)->assertOk()->assertJson(['success' => true, 'outcome' => 'duplicate']);

        // Out-of-order failed after confirmed -> 422
        $failedAfterConfirm = $successBody;
        $failedAfterConfirm['event'] = 'refund.failed';
        $failedAfterConfirm['data']['status'] = 'failed';
        $this->koraWebhookPost($failedAfterConfirm)->assertOk()->assertJson(['outcome' => 'ignored_stale']);
    }

    public function test_kora_webhook_failed_event_marks_submitted_refund_failed_and_releases_balance(): void
    {
        $this->koraGateway();
        $payment = $this->koraPayment('60.00', 'KORA-WH-FAIL-1');
        $service = app(RefundService::class);

        $refund = $service->create($payment->id, '60.00', 'Webhook fail', 'kora-ref-wh-fail-001', $this->requester);
        $service->approve($refund->id, $this->approver);
        $idKey = RefundService::deterministicProviderIdempotencyKey('kora-ref-wh-fail-001');

        Http::fake([
            'https://api.korapay.com/merchant/api/v1/refunds/initiate' => Http::response([
                'status' => true,
                'data'   => [
                    'refund_reference' => $idKey,
                    'status'           => 'processing',
                    'amount_returned'  => 60,
                    'currency'         => 'GHS',
                ],
            ], 200),
        ]);
        $service->submit($refund->id, $this->approver);

        $failBody = [
            'event' => 'refund.failed',
            'data'  => [
                'amount'            => 60,
                'fee'               => 0,
                'currency'          => 'GHS',
                'status'            => 'failed',
                'reference'         => $idKey,
                'payment_reference' => 'KORA-WH-FAIL-1',
            ],
        ];

        $this->koraWebhookPost($failBody)->assertOk()->assertJson(['success' => true, 'outcome' => 'processed']);
        $this->assertSame(RefundRequest::STATUS_FAILED, $refund->fresh()->status);
        $this->assertSame(6000, $service->refundableMinor($payment->fresh()));
    }

    public function test_hubtel_remains_manual_only(): void
    {
        $gateway = app(GatewayPaymentService::class);
        $this->assertFalse($gateway->supportsRefunds('hubtel'));
        $this->assertTrue($gateway->supportsRefunds('korapay'));
        $this->assertTrue($gateway->supportsRefunds('paystack'));
    }
}
