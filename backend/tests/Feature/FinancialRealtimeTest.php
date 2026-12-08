<?php

namespace Tests\Feature;

use App\Events\CustomerFinancialUpdated;
use App\Events\CustomerWalletUpdated;
use App\Events\FinancialDocumentUpdated;
use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\CustomerCreditLedgerEntry;
use App\Models\PaymentTransaction;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\CustomerCreditService;
use App\Services\PaymentAllocationService;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The realtime financial contract: a committed payment broadcasts one targeted,
 * private, minimal event so a screen can patch the affected record in place.
 */
class FinancialRealtimeTest extends TestCase
{
    use RefreshDatabase;

    private User $financeUser;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::create(['name' => 'Realtime Finance', 'slug' => 'realtime-finance']);
        $role->permissions()->sync(Permission::whereIn('slug', [
            'financials.allocations.view', 'financials.allocations.manage', 'financials.invoice_balances.view',
            'financials.customer_credit.view', 'financials.customer_credit.manage', 'financials.view',
        ])->pluck('id'));
        $this->financeUser = User::factory()->create(['is_active' => true]);
        $this->financeUser->roles()->attach($role);
        $this->customer = $this->customer('0244000401');
    }

    public function test_an_allocation_broadcasts_the_affected_document_to_staff_and_to_its_own_customer(): void
    {
        $invoice = $this->invoice('1000.00', 'INV-RT-1');
        $payment = $this->receipt('600.00', 'PAY-RT-1');

        Event::fake([FinancialDocumentUpdated::class, CustomerFinancialUpdated::class]);

        app(PaymentAllocationService::class)->allocate(
            $payment->id,
            [['commercial_document_id' => $invoice->id, 'amount' => '400.00']],
            'realtime-allocation-0001',
            $this->financeUser,
        );

        Event::assertDispatched(FinancialDocumentUpdated::class, function (FinancialDocumentUpdated $event) use ($invoice): bool {
            return $event->document->id === $invoice->id
                && $event->balance['outstanding_balance'] === '600.00'
                && $event->balance['payment_state'] === 'partially_paid';
        });

        Event::assertDispatched(CustomerFinancialUpdated::class, function (CustomerFinancialUpdated $event) use ($invoice): bool {
            $payload = $event->broadcastWith();

            return $event->customerId === $this->customer->id
                && $payload['document_id'] === $invoice->id
                && $payload['payment_state'] === 'partially_paid'
                && $payload['outstanding_balance'] === '600.00'
                // Minimal payload: no ledger, actor, payer or staff detail.
                && ! array_key_exists('actor', $payload)
                && ! array_key_exists('payments', $payload)
                && ! array_key_exists('customer_name', $payload);
        });
    }

    public function test_the_events_are_private_and_targeted(): void
    {
        $invoice = $this->invoice('500.00', 'INV-RT-2');
        $payment = $this->receipt('500.00', 'PAY-RT-2');

        Event::fake([FinancialDocumentUpdated::class, CustomerFinancialUpdated::class]);

        app(PaymentAllocationService::class)->allocate(
            $payment->id,
            [['commercial_document_id' => $invoice->id, 'amount' => '500.00']],
            'realtime-allocation-0002',
            $this->financeUser,
        );

        $documentEvent = new FinancialDocumentUpdated($invoice, []);
        $this->assertInstanceOf(PrivateChannel::class, $documentEvent->broadcastOn()[0]);
        $this->assertSame('private-financials', $documentEvent->broadcastOn()[0]->name);

        Event::assertDispatched(CustomerFinancialUpdated::class, function (CustomerFinancialUpdated $event): bool {
            $channel = $event->broadcastOn()[0];

            return $channel instanceof PrivateChannel
                && $channel->name === 'private-customer.'.$this->customer->id;
        });
    }

    public function test_an_idempotent_replay_broadcasts_nothing_new(): void
    {
        $invoice = $this->invoice('300.00', 'INV-RT-3');
        $payment = $this->receipt('300.00', 'PAY-RT-3');
        $service = app(PaymentAllocationService::class);

        $service->allocate($payment->id, [['commercial_document_id' => $invoice->id, 'amount' => '300.00']], 'realtime-allocation-0003', $this->financeUser);

        Event::fake([FinancialDocumentUpdated::class, CustomerFinancialUpdated::class]);
        $service->allocate($payment->id, [['commercial_document_id' => $invoice->id, 'amount' => '300.00']], 'realtime-allocation-0003', $this->financeUser);

        Event::assertNotDispatched(FinancialDocumentUpdated::class);
        Event::assertNotDispatched(CustomerFinancialUpdated::class);
    }

    public function test_applying_credit_broadcasts_the_invoice_and_the_wallet_balance(): void
    {
        $invoice = $this->invoice('800.00', 'INV-RT-4');
        $payment = $this->receipt('500.00', 'PAY-RT-4');
        $credit = app(CustomerCreditService::class);
        $credit->classifyReceipt($payment->id, 'advance', 'realtime-intent-0004', 'Advance received for the event.', $this->financeUser);
        $credit->designateCredit($payment->id, '500.00', 'realtime-designation-0004', 'Customer credit for the wedding.', $this->financeUser);

        Event::fake([FinancialDocumentUpdated::class, CustomerFinancialUpdated::class, CustomerWalletUpdated::class]);

        $credit->applyCredit($invoice->id, '200.00', 'realtime-application-0004', 'Applied against the invoice.', $this->financeUser);

        Event::assertDispatched(FinancialDocumentUpdated::class, fn (FinancialDocumentUpdated $event): bool => $event->document->id === $invoice->id
            && $event->balance['outstanding_balance'] === '600.00');
        Event::assertDispatched(CustomerWalletUpdated::class, fn (CustomerWalletUpdated $event): bool => $event->customerId === $this->customer->id
            && $event->availableBalance === '300.00'
            && $event->currency === 'GHS');
        Event::assertDispatched(CustomerFinancialUpdated::class, fn (CustomerFinancialUpdated $event): bool => $event->documentId === $invoice->id
            && $event->customerId === $this->customer->id);
    }

    public function test_the_customer_channel_only_authorises_the_signed_in_customer(): void
    {
        $other = $this->customer('0209999777');
        $staff = User::factory()->create(['is_active' => true]);
        $callback = Broadcast::driver()->getChannels()->get('customer.{id}');
        $this->assertIsCallable($callback);

        $this->assertTrue((bool) $callback($this->customer, $this->customer->id));
        $this->assertFalse((bool) $callback($other, $this->customer->id));
        $this->assertFalse((bool) $callback($staff, $this->customer->id));
    }

    public function test_the_staff_financial_channel_follows_the_existing_permission(): void
    {
        $callback = Broadcast::driver()->getChannels()->get('financials');
        $this->assertIsCallable($callback);

        $this->assertTrue((bool) $callback($this->financeUser));

        $unprivilegedRole = Role::create(['name' => 'No Finance', 'slug' => 'no-finance']);
        $unprivileged = User::factory()->create(['is_active' => true]);
        $unprivileged->roles()->attach($unprivilegedRole);
        $this->assertFalse((bool) $callback($unprivileged));
    }

    private function customer(string $phone): Customer
    {
        $customer = Customer::create([
            'name' => 'Realtime Customer '.$phone,
            'phone' => $phone,
            'email' => $phone.'@example.test',
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ]);
        $customer->forceFill(['email_verified_at' => now(), 'phone_verified_at' => now()])->save();

        return $customer;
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
