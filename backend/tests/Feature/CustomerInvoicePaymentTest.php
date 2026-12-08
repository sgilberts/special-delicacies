<?php

namespace Tests\Feature;

use App\Events\FinancialPaymentUpdated;
use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\PaymentAllocation;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Services\CustomerInvoicePaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesReservationFixtures;
use Tests\TestCase;

/**
 * Customer-facing payment of an issued invoice through the existing commercial
 * document and payment-allocation architecture. No provider is called: the
 * gateway HTTP surface is faked so verification, mismatch and duplicate paths
 * are exercised deterministically.
 */
class CustomerInvoicePaymentTest extends TestCase
{
    use RefreshDatabase, CreatesReservationFixtures;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = $this->verifiedCustomer('0206000101');
    }

    // ------------------------------------------------------------------
    // Customer invoice interface
    // ------------------------------------------------------------------

    public function test_an_issued_invoice_exposes_a_pay_action_and_correct_balances(): void
    {
        $invoice = $this->invoice('1000.00');
        Sanctum::actingAs($this->customer);

        $this->getJson("/api/v1/customer/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('data.document_number', $invoice->document_number)
            ->assertJsonPath('data.invoice_payment.can_pay', true)
            ->assertJsonPath('data.invoice_payment.invoice_total', '1000.00')
            ->assertJsonPath('data.invoice_payment.outstanding_amount', '1000.00')
            ->assertJsonPath('data.invoice_payment.fully_paid', false);
    }

    public function test_a_draft_invoice_is_not_payable(): void
    {
        $draft = $this->invoice('1000.00', ['status' => CommercialDocument::STATUS_DRAFT, 'issued_at' => null]);
        Sanctum::actingAs($this->customer);

        $this->getJson("/api/v1/customer/invoices/{$draft->id}")->assertNotFound();
        $this->postJson("/api/v1/customer/invoices/{$draft->id}/payment", ['amount' => '100.00'])->assertNotFound();
    }

    public function test_a_customer_cannot_pay_another_customers_invoice(): void
    {
        $invoice = $this->invoice('1000.00');
        $other = $this->verifiedCustomer('0206000102');
        Sanctum::actingAs($other);

        $this->postJson("/api/v1/customer/invoices/{$invoice->id}/payment", ['amount' => '100.00'])->assertNotFound();
        $this->getJson("/api/v1/customer/invoices/{$invoice->id}")->assertNotFound();
    }

    public function test_a_payment_cannot_exceed_the_outstanding_balance(): void
    {
        $invoice = $this->invoice('1000.00');
        $this->fakePaystack();
        Sanctum::actingAs($this->customer);

        $this->postJson("/api/v1/customer/invoices/{$invoice->id}/payment", ['amount' => '2000.00'])
            ->assertStatus(409);

        $this->assertSame(0, PaymentTransaction::count());
    }

    // ------------------------------------------------------------------
    // Online payments
    // ------------------------------------------------------------------

    public function test_a_partial_online_payment_updates_the_balance_once(): void
    {
        $invoice = $this->invoice('1000.00');
        $this->fakePaystack();
        Sanctum::actingAs($this->customer);

        $init = $this->postJson("/api/v1/customer/invoices/{$invoice->id}/payment", ['amount' => '400.00'])
            ->assertOk()
            ->assertJsonPath('data.amount', '400.00');
        $reference = $init->json('data.transaction_reference');
        $this->assertNotNull($init->json('data.checkout_url'));

        $this->getJson("/api/v1/customer/invoices/{$invoice->id}/payment/verify?reference={$reference}")
            ->assertOk()
            ->assertJsonPath('data.provider_status', 'success')
            ->assertJsonPath('data.invoice_payment.paid_amount', '400.00')
            ->assertJsonPath('data.invoice_payment.outstanding_amount', '600.00')
            ->assertJsonPath('data.invoice_payment.payment_state', 'partially_paid');

        // A repeated return request must not double-credit the invoice.
        $this->getJson("/api/v1/customer/invoices/{$invoice->id}/payment/verify?reference={$reference}")
            ->assertOk()
            ->assertJsonPath('data.invoice_payment.paid_amount', '400.00');

        $this->assertSame(1, PaymentAllocation::count());
        $this->assertSame('succeeded', PaymentTransaction::where('transaction_reference', $reference)->value('status'));
    }

    public function test_a_full_payment_marks_the_invoice_fully_paid(): void
    {
        $invoice = $this->invoice('1000.00');
        $this->fakePaystack();
        Sanctum::actingAs($this->customer);

        $init = $this->postJson("/api/v1/customer/invoices/{$invoice->id}/payment")->assertOk();
        $reference = $init->json('data.transaction_reference');

        $this->getJson("/api/v1/customer/invoices/{$invoice->id}/payment/verify?reference={$reference}")
            ->assertOk()
            ->assertJsonPath('data.invoice_payment.paid_amount', '1000.00')
            ->assertJsonPath('data.invoice_payment.outstanding_amount', '0.00')
            ->assertJsonPath('data.invoice_payment.fully_paid', true)
            ->assertJsonPath('data.invoice_payment.payment_state', 'fully_paid');
    }

    public function test_a_forged_or_mismatched_charge_is_never_credited(): void
    {
        $invoice = $this->invoice('1000.00');
        // Provider reports a smaller amount than the intent this app created.
        $this->fakePaystack(overrideAmountMinor: 100);
        Sanctum::actingAs($this->customer);

        $init = $this->postJson("/api/v1/customer/invoices/{$invoice->id}/payment", ['amount' => '400.00'])->assertOk();
        $reference = $init->json('data.transaction_reference');

        $this->getJson("/api/v1/customer/invoices/{$invoice->id}/payment/verify?reference={$reference}")->assertOk();

        $this->assertSame(0, PaymentAllocation::count());
        $this->assertSame('pending', PaymentTransaction::where('transaction_reference', $reference)->value('status'));
        $this->assertSame('1000.00', app(CustomerInvoicePaymentService::class)->summary($invoice->fresh())['outstanding_amount']);
    }

    public function test_a_charge_in_the_wrong_currency_is_never_credited(): void
    {
        $invoice = $this->invoice('1000.00');
        $this->fakePaystack(currency: 'USD');
        Sanctum::actingAs($this->customer);

        $init = $this->postJson("/api/v1/customer/invoices/{$invoice->id}/payment", ['amount' => '400.00'])->assertOk();
        $reference = $init->json('data.transaction_reference');

        $this->getJson("/api/v1/customer/invoices/{$invoice->id}/payment/verify?reference={$reference}")->assertOk();

        $this->assertSame(0, PaymentAllocation::count());
        $this->assertSame('pending', PaymentTransaction::where('transaction_reference', $reference)->value('status'));
    }

    public function test_pending_and_failed_payments_do_not_count_as_received(): void
    {
        $invoice = $this->invoice('1000.00');
        $service = app(CustomerInvoicePaymentService::class);
        $this->fakePaystack();
        Sanctum::actingAs($this->customer);

        $init = $this->postJson("/api/v1/customer/invoices/{$invoice->id}/payment", ['amount' => '400.00'])->assertOk();
        $transaction = PaymentTransaction::where('transaction_reference', $init->json('data.transaction_reference'))->firstOrFail();

        $this->assertSame('0.00', $service->summary($invoice->fresh())['paid_amount']);

        $service->markFailed($transaction, 'failed');

        $this->assertSame('failed', $transaction->fresh()->status);
        $this->assertSame('0.00', $service->summary($invoice->fresh())['paid_amount']);
        $this->assertSame(0, PaymentAllocation::count());
    }

    public function test_a_verified_payment_emits_the_financial_event_after_commit(): void
    {
        Event::fake([FinancialPaymentUpdated::class]);
        $invoice = $this->invoice('1000.00');
        $service = app(CustomerInvoicePaymentService::class);
        $transaction = $this->pendingGatewayPayment($invoice, '400.00');

        $service->applyVerified($transaction, 'provider-ref');
        $service->applyVerified($transaction->fresh(), 'provider-ref');

        Event::assertDispatchedTimes(FinancialPaymentUpdated::class, 1);
        $this->assertSame(1, PaymentAllocation::count());
    }

    // ------------------------------------------------------------------
    // Cash payments
    // ------------------------------------------------------------------

    public function test_a_cash_request_stays_pending_and_cannot_be_duplicated(): void
    {
        $invoice = $this->invoice('1000.00');
        Sanctum::actingAs($this->customer);

        $this->postJson("/api/v1/customer/invoices/{$invoice->id}/cash-payment")
            ->assertOk()
            ->assertJsonPath('data.pending_cash.0.status', 'pending')
            ->assertJsonPath('data.paid_amount', '0.00')
            ->assertJsonPath('data.outstanding_amount', '1000.00');

        $this->postJson("/api/v1/customer/invoices/{$invoice->id}/cash-payment")->assertStatus(409);

        $this->assertSame('pending', PaymentTransaction::where('payment_method', 'cash')->value('status'));
        $this->assertSame(0, PaymentAllocation::count());
    }

    public function test_a_customer_cannot_confirm_their_own_cash_payment(): void
    {
        $invoice = $this->invoice('1000.00');
        Sanctum::actingAs($this->customer);
        $this->postJson("/api/v1/customer/invoices/{$invoice->id}/cash-payment")->assertOk();
        $cash = PaymentTransaction::where('payment_method', 'cash')->firstOrFail();

        $this->postJson("/api/v1/admin/invoice-payments/{$cash->id}/confirm-cash")->assertForbidden();
        $this->assertSame('pending', $cash->fresh()->status);
    }

    public function test_unauthorised_staff_cannot_confirm_cash(): void
    {
        $invoice = $this->invoice('1000.00');
        Sanctum::actingAs($this->customer);
        $this->postJson("/api/v1/customer/invoices/{$invoice->id}/cash-payment")->assertOk();
        $cash = PaymentTransaction::where('payment_method', 'cash')->firstOrFail();

        $staff = $this->staffWith(['commercial_documents.view']);
        Sanctum::actingAs($staff);

        $this->postJson("/api/v1/admin/invoice-payments/{$cash->id}/confirm-cash")->assertForbidden();
        $this->assertSame('pending', $cash->fresh()->status);
    }

    public function test_authorised_staff_confirm_cash_and_duplicate_confirmation_is_rejected(): void
    {
        Event::fake([FinancialPaymentUpdated::class]);
        $invoice = $this->invoice('1000.00');
        Sanctum::actingAs($this->customer);
        $this->postJson("/api/v1/customer/invoices/{$invoice->id}/cash-payment", ['amount' => '300.00'])->assertOk();
        $cash = PaymentTransaction::where('payment_method', 'cash')->firstOrFail();

        $staff = $this->staffWith(['financials.payments.confirm_cash', 'commercial_documents.view']);
        Sanctum::actingAs($staff);

        $this->postJson("/api/v1/admin/invoice-payments/{$cash->id}/confirm-cash")
            ->assertOk()
            ->assertJsonPath('data.invoice_payment.paid_amount', '300.00')
            ->assertJsonPath('data.invoice_payment.outstanding_amount', '700.00')
            ->assertJsonPath('data.confirmed_by', $staff->name);

        $cash->refresh();
        $this->assertSame('succeeded', $cash->status);
        $this->assertSame($staff->id, $cash->confirmed_by);
        $this->assertNotNull($cash->received_at);
        $this->assertNotNull($cash->verified_at);
        $this->assertSame(1, PaymentAllocation::count());
        Event::assertDispatchedTimes(FinancialPaymentUpdated::class, 1);

        // The same cash request cannot be confirmed twice.
        $this->postJson("/api/v1/admin/invoice-payments/{$cash->id}/confirm-cash")->assertStatus(409);
        $this->assertSame(1, PaymentAllocation::count());
    }

    public function test_confirmed_cash_can_settle_the_invoice_in_full(): void
    {
        $invoice = $this->invoice('1000.00');
        Sanctum::actingAs($this->customer);
        $this->postJson("/api/v1/customer/invoices/{$invoice->id}/cash-payment")->assertOk();
        $cash = PaymentTransaction::where('payment_method', 'cash')->firstOrFail();

        $staff = $this->staffWith(['financials.payments.confirm_cash']);
        Sanctum::actingAs($staff);

        $this->postJson("/api/v1/admin/invoice-payments/{$cash->id}/confirm-cash")
            ->assertOk()
            ->assertJsonPath('data.invoice_payment.outstanding_amount', '0.00')
            ->assertJsonPath('data.invoice_payment.fully_paid', true)
            ->assertJsonPath('data.invoice_payment.payment_state', 'fully_paid');
    }

    // ------------------------------------------------------------------
    // Administrative visibility
    // ------------------------------------------------------------------

    public function test_admin_invoice_detail_reports_received_and_outstanding_amounts(): void
    {
        $invoice = $this->invoice('1000.00');
        $service = app(CustomerInvoicePaymentService::class);
        $service->applyVerified($this->pendingGatewayPayment($invoice, '250.00'), 'provider-1');

        $staff = $this->staffWith(['commercial_documents.view']);
        Sanctum::actingAs($staff);

        $this->getJson("/api/v1/admin/invoice-payments/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('data.invoice_total', '1000.00')
            ->assertJsonPath('data.paid_amount', '250.00')
            ->assertJsonPath('data.outstanding_amount', '750.00')
            ->assertJsonPath('data.payment_state', 'partially_paid');
    }

    public function test_pending_cash_queue_lists_requests_for_authorised_staff(): void
    {
        $invoice = $this->invoice('1000.00');
        Sanctum::actingAs($this->customer);
        $this->postJson("/api/v1/customer/invoices/{$invoice->id}/cash-payment", ['amount' => '500.00'])->assertOk();

        $staff = $this->staffWith(['financials.payments.confirm_cash']);
        Sanctum::actingAs($staff);

        $this->getJson('/api/v1/admin/invoice-payments/pending-cash')
            ->assertOk()
            ->assertJsonPath('data.0.document_number', $invoice->document_number)
            ->assertJsonPath('data.0.amount', '500.00')
            ->assertJsonPath('data.0.status', 'pending');
    }

    // ------------------------------------------------------------------
    // Invoice deposit (minimum confirmation amount)
    // ------------------------------------------------------------------

    public function test_the_invoice_minimum_is_enforced_as_the_deposit_amount(): void
    {
        $invoice = $this->invoice('1000.00', ['minimum_payment_amount' => '300.00']);
        $this->fakePaystack();
        Sanctum::actingAs($this->customer);

        // Below the invoice's own minimum confirmation amount the intent is
        // refused before a receipt exists.
        $this->postJson("/api/v1/customer/invoices/{$invoice->id}/payment", ['amount' => '200.00'])
            ->assertStatus(409);
        $this->assertSame(0, PaymentTransaction::count());

        // The deposit (the minimum) is accepted and leaves the invoice partially paid.
        $init = $this->postJson("/api/v1/customer/invoices/{$invoice->id}/payment", ['amount' => '300.00'])
            ->assertOk()
            ->assertJsonPath('data.amount', '300.00');
        $reference = $init->json('data.transaction_reference');

        $this->getJson("/api/v1/customer/invoices/{$invoice->id}/payment/verify?reference={$reference}")
            ->assertOk()
            ->assertJsonPath('data.invoice_payment.paid_amount', '300.00')
            ->assertJsonPath('data.invoice_payment.outstanding_amount', '700.00')
            ->assertJsonPath('data.invoice_payment.minimum_payment_outstanding', '0.00')
            ->assertJsonPath('data.invoice_payment.payment_state', 'partially_paid');

        // The remaining balance can then be paid in full.
        $final = $this->postJson("/api/v1/customer/invoices/{$invoice->id}/payment")
            ->assertOk()
            ->assertJsonPath('data.amount', '700.00');
        $finalReference = $final->json('data.transaction_reference');

        $this->getJson("/api/v1/customer/invoices/{$invoice->id}/payment/verify?reference={$finalReference}")
            ->assertOk()
            ->assertJsonPath('data.invoice_payment.paid_amount', '1000.00')
            ->assertJsonPath('data.invoice_payment.outstanding_amount', '0.00')
            ->assertJsonPath('data.invoice_payment.fully_paid', true)
            ->assertJsonPath('data.invoice_payment.payment_state', 'fully_paid');

        $this->assertSame(2, PaymentAllocation::count());
    }

    // ------------------------------------------------------------------
    // Gateway callbacks
    // ------------------------------------------------------------------

    public function test_duplicate_signed_gateway_callbacks_credit_the_invoice_exactly_once(): void
    {
        Event::fake([FinancialPaymentUpdated::class]);
        $invoice = $this->invoice('1000.00');
        $transaction = $this->pendingGatewayPayment($invoice, '400.00');

        $payload = json_encode([
            'event' => 'charge.success',
            'data' => [
                'status' => 'success',
                'reference' => $transaction->transaction_reference,
                'currency' => 'GHS',
                'amount' => 40000,
                'id' => 9001,
            ],
        ], JSON_THROW_ON_ERROR);

        // A forged callback is refused and credits nothing.
        $this->call('POST', '/api/v1/payments/paystack/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => str_repeat('a', 128),
        ], $payload)->assertStatus(401);
        $this->assertSame(0, PaymentAllocation::count());

        $signature = hash_hmac('sha512', $payload, 'sk_test_invoice');
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => $signature];

        // The same valid callback replayed twice settles the receipt once.
        $this->call('POST', '/api/v1/payments/paystack/webhook', [], [], [], $server, $payload)->assertOk();
        $this->call('POST', '/api/v1/payments/paystack/webhook', [], [], [], $server, $payload)->assertOk();

        $this->assertSame(1, PaymentAllocation::count());
        $this->assertSame('succeeded', $transaction->fresh()->status);
        $this->assertSame('400.00', app(CustomerInvoicePaymentService::class)->summary($invoice->fresh())['paid_amount']);
        Event::assertDispatchedTimes(FinancialPaymentUpdated::class, 1);
    }

    // ------------------------------------------------------------------
    // Payment reference isolation
    // ------------------------------------------------------------------

    public function test_a_payment_reference_cannot_be_replayed_against_another_invoice(): void
    {
        $invoice = $this->invoice('1000.00');
        $otherInvoice = $this->invoice('500.00');
        $this->fakePaystack();
        Sanctum::actingAs($this->customer);

        $init = $this->postJson("/api/v1/customer/invoices/{$invoice->id}/payment", ['amount' => '400.00'])->assertOk();
        $reference = $init->json('data.transaction_reference');

        $this->getJson("/api/v1/customer/invoices/{$otherInvoice->id}/payment/verify?reference={$reference}")
            ->assertStatus(409);

        $this->assertSame(0, PaymentAllocation::count());
        $this->assertSame('pending', PaymentTransaction::where('transaction_reference', $reference)->value('status'));
    }

    public function test_a_customer_cannot_verify_another_customers_invoice_payment(): void
    {
        $invoice = $this->invoice('1000.00');
        $this->fakePaystack();
        Sanctum::actingAs($this->customer);
        $init = $this->postJson("/api/v1/customer/invoices/{$invoice->id}/payment", ['amount' => '400.00'])->assertOk();
        $reference = $init->json('data.transaction_reference');

        $other = $this->verifiedCustomer('0206000103');
        Sanctum::actingAs($other);

        $this->getJson("/api/v1/customer/invoices/{$invoice->id}/payment/verify?reference={$reference}")
            ->assertNotFound();
        $this->assertSame(0, PaymentAllocation::count());
    }

    public function test_a_verified_invoice_payment_appears_once_in_the_customer_payment_history(): void
    {
        $invoice = $this->invoice('1000.00');
        $service = app(CustomerInvoicePaymentService::class);
        $transaction = $this->pendingGatewayPayment($invoice, '250.00');

        // A replayed verification must not produce a second history entry.
        $service->applyVerified($transaction, 'provider-history');
        app(CustomerInvoicePaymentService::class)->applyVerified($transaction->fresh(), 'provider-history');

        Sanctum::actingAs($this->customer);

        $response = $this->getJson('/api/v1/customer/payments')->assertOk();
        $rows = $response->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame($transaction->transaction_reference, $rows[0]['transaction_reference']);
        $this->assertSame('250.00', $rows[0]['amount']);
        $this->assertSame('verified', $rows[0]['status']);
        $this->assertSame('250.00', $rows[0]['allocated_amount']);
        $this->assertSame($invoice->document_number, $rows[0]['documents'][0]['document_number']);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function verifiedCustomer(string $phone): Customer
    {
        $customer = Customer::create([
            'name' => 'Invoice Customer '.$phone,
            'phone' => $phone,
            'email' => $phone.'@example.test',
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ]);
        // Verification timestamps are not mass-assignable; the verification
        // flow writes them directly, so the fixture does the same.
        $customer->forceFill(['email_verified_at' => now(), 'phone_verified_at' => now()])->save();

        return $customer;
    }

    private function invoice(string $total, array $overrides = []): CommercialDocument
    {
        return CommercialDocument::create(array_merge([
            'document_number' => 'INV-'.Str::upper(Str::random(10)),
            'document_type' => CommercialDocument::TYPE_INVOICE,
            'status' => CommercialDocument::STATUS_ISSUED,
            'customer_id' => $this->customer->id,
            'issue_date' => now()->toDateString(),
            'issued_at' => now(),
            'currency' => 'GHS',
            'subtotal' => $total,
            'total' => $total,
        ], $overrides));
    }

    private function pendingGatewayPayment(CommercialDocument $invoice, string $amount): PaymentTransaction
    {
        PaymentGateway::query()->where('is_default', true)->update(['is_default' => false]);
        PaymentGateway::create([
            'provider' => 'paystack',
            'display_name' => 'Paystack',
            'public_key' => 'pk_test_invoice',
            'secret_key' => 'sk_test_invoice',
            'is_enabled' => true,
            'is_default' => true,
        ]);

        return PaymentTransaction::create([
            'order_id' => null,
            'reservation_id' => null,
            'commercial_document_id' => $invoice->id,
            'customer_id' => $this->customer->id,
            'organisation_id' => null,
            'payment_purpose' => CustomerInvoicePaymentService::PURPOSE,
            'transaction_reference' => 'INVPAY-TEST-'.Str::upper(Str::random(8)),
            'provider' => 'paystack',
            'payment_method' => 'gateway',
            'amount' => $amount,
            'currency' => 'GHS',
            'status' => 'pending',
            'reporting_date' => now()->toDateString(),
        ]);
    }

    /**
     * Fake the Paystack initialize + verify surface. The verify response echoes
     * the reference this app created and, unless overridden, the exact amount.
     */
    private function fakePaystack(?int $overrideAmountMinor = null, string $currency = 'GHS', string $status = 'success'): void
    {
        PaymentGateway::query()->where('is_default', true)->update(['is_default' => false]);
        PaymentGateway::create([
            'provider' => 'paystack',
            'display_name' => 'Paystack',
            'public_key' => 'pk_test_invoice',
            'secret_key' => 'sk_test_invoice',
            'is_enabled' => true,
            'is_default' => true,
        ]);

        Http::fake(function ($request) use ($overrideAmountMinor, $currency, $status) {
            if (str_contains($request->url(), '/transaction/initialize')) {
                return Http::response([
                    'status' => true,
                    'data' => ['authorization_url' => 'https://checkout.paystack.test/invoice'],
                ]);
            }

            if (str_contains($request->url(), '/transaction/verify/')) {
                $reference = rawurldecode(Str::after($request->url(), '/transaction/verify/'));
                $transaction = PaymentTransaction::query()->where('transaction_reference', $reference)->first();
                $amount = $overrideAmountMinor
                    ?? ($transaction ? (int) round((float) $transaction->amount * 100) : 0);

                return Http::response([
                    'status' => true,
                    'data' => [
                        'status' => $status,
                        'reference' => $reference,
                        'currency' => $currency,
                        'amount' => $amount,
                        'id' => 424242,
                    ],
                ]);
            }

            return Http::response([], 404);
        });
    }
}
