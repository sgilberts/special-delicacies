<?php

namespace Tests\Feature;

use App\Mail\CustomerNotificationMail;
use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\CustomerCreditLedgerEntry;
use App\Models\NotificationDelivery;
use App\Models\PaymentAllocation;
use App\Models\PaymentTransaction;
use App\Models\Permission;
use App\Services\CustomerCreditService;
use App\Services\CustomerInvoicePaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesCateringFixtures;
use Tests\TestCase;

/**
 * Customer wallet credit and permission-controlled staff-assisted payments.
 *
 * The wallet is the existing append-only credit ledger: a wallet payment is an
 * `application` entry, never a second ledger. Cash recorded by staff is written
 * as an already received receipt and allocated through the same payment
 * allocation service. Every confirmed receipt or credit application announces
 * the customer exactly once.
 */
class CustomerWalletAndAssistedPaymentTest extends TestCase
{
    use RefreshDatabase, CreatesCateringFixtures;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = $this->cateringCustomer('0207000301');
    }

    // ------------------------------------------------------------------
    // Customer wallet payments
    // ------------------------------------------------------------------

    public function test_a_customer_can_pay_an_invoice_from_available_credit(): void
    {
        Mail::fake();
        $invoice = $this->invoice('500.00');
        $this->seedCredit('200.00');

        Sanctum::actingAs($this->customer);

        $this->getJson("/api/v1/customer/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('data.invoice_payment.wallet_credit_available', '200.00')
            ->assertJsonPath('data.invoice_payment.wallet_available', true);

        $this->postJson("/api/v1/customer/invoices/{$invoice->id}/credit-payment", ['amount' => '150.00'])
            ->assertOk()
            ->assertJsonPath('data.paid_amount', '150.00')
            ->assertJsonPath('data.outstanding_amount', '350.00')
            ->assertJsonPath('data.credit_applications.0.amount', '150.00');

        $entry = CustomerCreditLedgerEntry::query()->where('entry_type', 'application')->sole();
        $this->assertSame($this->customer->id, (int) $entry->actor_customer_id);
        $this->assertNull($entry->actor_user_id);
        $this->assertSame('customer:'.$this->customer->id, $entry->actor_reference_snapshot);
        $this->assertSame('50.00', $this->money(app(CustomerCreditService::class)->balanceMinor($this->customer, 'GHS')));

        // The wallet application is a confirmation, not a cash receipt.
        $this->assertSame(0, PaymentTransaction::query()->where('commercial_document_id', $invoice->id)->count());

        // Exactly one e-mail for the one application.
        Mail::assertSent(CustomerNotificationMail::class, 1);
        $this->assertSame(1, NotificationDelivery::query()->where('channel', 'email')->where('status', 'sent')->count());
    }

    public function test_a_wallet_payment_cannot_exceed_credit_or_the_outstanding_balance(): void
    {
        Mail::fake();
        $invoice = $this->invoice('100.00');
        $this->seedCredit('60.00');
        Sanctum::actingAs($this->customer);

        $this->postJson("/api/v1/customer/invoices/{$invoice->id}/credit-payment", ['amount' => '70.00'])
            ->assertStatus(409);
        $this->postJson("/api/v1/customer/invoices/{$invoice->id}/credit-payment", ['amount' => '0.00'])
            ->assertStatus(422);

        $this->assertSame(0, CustomerCreditLedgerEntry::query()->where('entry_type', 'application')->count());
        $this->assertSame('60.00', $this->money(app(CustomerCreditService::class)->balanceMinor($this->customer, 'GHS')));
    }

    public function test_a_customer_without_credit_cannot_use_the_wallet(): void
    {
        Mail::fake();
        $invoice = $this->invoice('100.00');
        Sanctum::actingAs($this->customer);

        $this->getJson("/api/v1/customer/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('data.invoice_payment.wallet_credit_available', '0.00')
            ->assertJsonPath('data.invoice_payment.wallet_available', false);

        $this->postJson("/api/v1/customer/invoices/{$invoice->id}/credit-payment")
            ->assertStatus(409);
        Mail::assertNothingSent();
    }

    public function test_a_fully_paid_invoice_refuses_further_wallet_credit(): void
    {
        $invoice = $this->invoice('100.00');
        $this->seedCredit('100.00');
        Sanctum::actingAs($this->customer);

        $this->postJson("/api/v1/customer/invoices/{$invoice->id}/credit-payment", ['amount' => '100.00'])->assertOk();

        // Nothing is outstanding, so a second application is refused.
        $this->postJson("/api/v1/customer/invoices/{$invoice->id}/credit-payment")->assertStatus(409);
        $this->assertSame(1, CustomerCreditLedgerEntry::query()->where('entry_type', 'application')->count());
    }

    // ------------------------------------------------------------------
    // Staff-assisted cash
    // ------------------------------------------------------------------

    public function test_staff_with_permission_record_cash_received_for_a_customer(): void
    {
        Mail::fake();
        $invoice = $this->invoice('1000.00');
        $staff = $this->staffWith(['financials.payments.confirm_cash']);
        Sanctum::actingAs($staff);

        $this->postJson("/api/v1/admin/invoice-payments/invoices/{$invoice->id}/cash-payment", ['amount' => '400.00'])
            ->assertOk()
            ->assertJsonPath('data.invoice_payment.paid_amount', '400.00')
            ->assertJsonPath('data.invoice_payment.outstanding_amount', '600.00');

        $receipt = PaymentTransaction::query()->where('commercial_document_id', $invoice->id)->sole();
        $this->assertSame('succeeded', $receipt->status);
        $this->assertSame('cash', $receipt->payment_method);
        $this->assertSame($staff->id, (int) $receipt->confirmed_by);
        $this->assertNotNull($receipt->received_at);
        $this->assertSame(1, PaymentAllocation::count());
        Mail::assertSent(CustomerNotificationMail::class, 1);
    }

    public function test_staff_without_the_cash_permission_cannot_record_cash(): void
    {
        $invoice = $this->invoice('1000.00');
        $staff = $this->staffWith(['commercial_documents.view']);
        Sanctum::actingAs($staff);

        $this->postJson("/api/v1/admin/invoice-payments/invoices/{$invoice->id}/cash-payment", ['amount' => '100.00'])
            ->assertForbidden();

        $this->assertSame(0, PaymentTransaction::query()->count());
        $this->assertSame(0, PaymentAllocation::count());
    }

    public function test_staff_assisted_cash_cannot_exceed_the_outstanding_balance(): void
    {
        $invoice = $this->invoice('100.00');
        $staff = $this->staffWith(['financials.payments.confirm_cash']);
        Sanctum::actingAs($staff);

        $this->postJson("/api/v1/admin/invoice-payments/invoices/{$invoice->id}/cash-payment", ['amount' => '200.00'])
            ->assertStatus(409);
        $this->assertSame(0, PaymentTransaction::query()->count());
    }

    // ------------------------------------------------------------------
    // Staff-assisted credit
    // ------------------------------------------------------------------

    public function test_staff_with_credit_permission_apply_credit_on_behalf_of_the_customer(): void
    {
        Mail::fake();
        $invoice = $this->invoice('400.00');
        $this->seedCredit('250.00');
        $this->creditPermission();
        $staff = $this->staffWith(['financials.customer_credit.manage']);
        Sanctum::actingAs($staff);

        $this->postJson("/api/v1/admin/invoice-payments/invoices/{$invoice->id}/credit-payment", ['amount' => '100.00'])
            ->assertOk()
            ->assertJsonPath('data.invoice_payment.paid_amount', '100.00');

        $entry = CustomerCreditLedgerEntry::query()->where('entry_type', 'application')->sole();
        $this->assertSame($staff->id, (int) $entry->actor_user_id);
        $this->assertNull($entry->actor_customer_id);
        $this->assertSame('150.00', $this->money(app(CustomerCreditService::class)->balanceMinor($this->customer, 'GHS')));
        Mail::assertSent(CustomerNotificationMail::class, 1);
    }

    public function test_staff_without_the_credit_permission_cannot_apply_credit(): void
    {
        $invoice = $this->invoice('400.00');
        $this->seedCredit('250.00');
        $staff = $this->staffWith(['financials.payments.confirm_cash']);
        Sanctum::actingAs($staff);

        $this->postJson("/api/v1/admin/invoice-payments/invoices/{$invoice->id}/credit-payment", ['amount' => '100.00'])
            ->assertForbidden();
        $this->assertSame(0, CustomerCreditLedgerEntry::query()->where('entry_type', 'application')->count());
    }

    // ------------------------------------------------------------------
    // Payment → allocation → receipt → e-mail lifecycle
    // ------------------------------------------------------------------

    public function test_a_verified_gateway_payment_allocates_once_and_emails_once(): void
    {
        Mail::fake();
        $invoice = $this->invoice('1000.00');
        $transaction = PaymentTransaction::create([
            'order_id' => null,
            'reservation_id' => null,
            'commercial_document_id' => $invoice->id,
            'customer_id' => $this->customer->id,
            'organisation_id' => null,
            'payment_purpose' => 'invoice',
            'transaction_reference' => 'INVGW-'.Str::upper(Str::random(10)),
            'provider' => 'paystack',
            'payment_method' => 'gateway',
            'amount' => '300.00',
            'currency' => 'GHS',
            'status' => 'pending',
            'reporting_date' => now()->toDateString(),
        ]);

        $service = app(CustomerInvoicePaymentService::class);
        $service->applyVerified($transaction, 'provider-lifecycle');
        $service->applyVerified($transaction->fresh(), 'provider-lifecycle');

        $this->assertSame('succeeded', $transaction->fresh()->status);
        $this->assertSame(1, PaymentAllocation::count());
        $this->assertSame('300.00', $service->summary($invoice->fresh())['paid_amount']);

        // The receipt is visible in the customer's own payment history.
        Sanctum::actingAs($this->customer);
        $this->getJson('/api/v1/customer/payments')
            ->assertOk()
            ->assertJsonPath('data.0.transaction_reference', $transaction->transaction_reference)
            ->assertJsonPath('data.0.allocated_amount', '300.00');

        // One receipt e-mail, even though verification ran twice.
        Mail::assertSent(CustomerNotificationMail::class, 1);
        $this->assertSame(1, NotificationDelivery::query()->where('channel', 'email')->where('status', 'sent')->count());
    }

    public function test_a_confirmed_cash_request_emails_the_customer_once(): void
    {
        Mail::fake();
        $invoice = $this->invoice('1000.00');
        Sanctum::actingAs($this->customer);
        $this->postJson("/api/v1/customer/invoices/{$invoice->id}/cash-payment", ['amount' => '300.00'])->assertOk();
        $cash = PaymentTransaction::query()->where('payment_method', 'cash')->sole();

        $staff = $this->staffWith(['financials.payments.confirm_cash']);
        Sanctum::actingAs($staff);
        $this->postJson("/api/v1/admin/invoice-payments/{$cash->id}/confirm-cash")->assertOk();
        $this->postJson("/api/v1/admin/invoice-payments/{$cash->id}/confirm-cash")->assertStatus(409);

        Mail::assertSent(CustomerNotificationMail::class, 1);
        $this->assertSame(1, NotificationDelivery::query()->where('channel', 'email')->where('status', 'sent')->count());
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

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

    /** Give the customer available credit through the existing ledger. */
    private function seedCredit(string $amount): void
    {
        $receipt = $this->invoicePayment($this->customer, $amount, 'WALLET-SEED-'.Str::upper(Str::random(8)));
        $actor = $this->staffWith([]);
        $credit = app(CustomerCreditService::class);
        $credit->classifyReceipt($receipt->id, 'advance', 'wallet-intent-'.Str::lower(Str::random(8)), 'Advance received', $actor);
        $credit->designateCredit($receipt->id, $amount, 'wallet-credit-'.Str::lower(Str::random(8)), 'Customer account credit', $actor);
    }

    private function money(int $minor): string
    {
        return number_format($minor / 100, 2, '.', '');
    }

    /**
     * The credit-management permission is provided by the production seeder;
     * the test database creates the row so the permission gate can be exercised.
     */
    private function creditPermission(): void
    {
        Permission::firstOrCreate(
            ['slug' => 'financials.customer_credit.manage'],
            ['name' => 'Manage Customer Credit', 'description' => 'Apply customer and organisation credit to invoices'],
        );
    }
}
