<?php

namespace Tests\Feature;

use App\Models\CommercialDocument;
use App\Models\CorporateMealOrder;
use App\Models\Customer;
use App\Models\CustomerCreditLedgerEntry;
use App\Models\OrganisationMembership;
use App\Models\PaymentTransaction;
use App\Models\Permission;
use App\Services\CustomerCreditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesCorporateFixtures;
use Tests\TestCase;

/**
 * Phase 13 — corporate invoice payment from the organisation's existing credit
 * balance, through the existing ledger and payment-allocation architecture.
 */
class CorporateCreditApplicationTest extends TestCase
{
    use RefreshDatabase, CreatesCorporateFixtures;

    /** @return array<string, mixed> */
    private function bootstrap(): array
    {
        foreach (['financials.customer_credit.view', 'financials.customer_credit.manage'] as $slug) {
            Permission::firstOrCreate(['slug' => $slug], ['name' => 'Credit '.$slug, 'description' => 'Phase 13 credit application']);
        }

        $staff = $this->corporateStaff([
            'weekly_menus.view', 'weekly_menus.manage',
            'corporate_orders.view', 'corporate_orders.manage',
            'financials.customer_credit.view', 'financials.customer_credit.manage',
        ]);
        $owner = $this->corporateCustomer('0252'.str_pad((string) random_int(0, 9999999), 7, '0'));
        $organisation = $this->corporateOrganisation($owner, 'Credit Client Ltd', OrganisationMembership::ROLE_OWNER);

        $jollof = $this->corporateMenuItem('Jollof Rice', '25.00');
        $menu = $this->publishedMenu($staff, [
            ['menu_item_id' => $jollof->id, 'unit_price' => '25.00', 'available_days' => [1, 2, 3, 4, 5]],
        ]);

        return [
            'staff' => $staff,
            'owner' => $owner,
            'organisation' => $organisation,
            'menu' => $menu->fresh('items'),
            'jollof' => $menu->fresh('items')->items->firstWhere('name', 'Jollof Rice'),
            'monday' => $this->nextMonday(),
        ];
    }

    /** @param array<string, mixed> $fixture */
    private function issuedInvoice(array $fixture): CommercialDocument
    {
        Sanctum::actingAs($fixture['owner']);
        $this->postJson("/api/v1/customer/organisations/{$fixture['organisation']->id}/corporate-orders", [
            'weekly_menu_id' => $fixture['menu']->id,
            'fulfilment_method' => 'collection',
            'contact_name' => 'Ama Mensah',
            'contact_phone' => '0244000111',
            'days' => [[
                'service_date' => $fixture['monday']->toDateString(),
                'items' => [['weekly_menu_item_id' => $fixture['jollof']->id, 'quantity' => 10]],
            ]],
        ])->assertCreated();

        $order = CorporateMealOrder::query()->latest('id')->firstOrFail();

        Sanctum::actingAs($fixture['staff']);
        $invoiceId = $this->postJson("/api/v1/admin/corporate-orders/{$order->id}/invoice")->assertCreated()->json('invoice.id');

        return CommercialDocument::query()->findOrFail($invoiceId);
    }

    private function organisationCredit(array $fixture, string $amount): void
    {
        $payment = PaymentTransaction::create([
            'order_id' => null,
            'customer_id' => null,
            'organisation_id' => $fixture['organisation']->id,
            'payment_purpose' => 'invoice',
            'transaction_reference' => 'CORP-PAY-'.strtoupper(bin2hex(random_bytes(5))),
            'payment_method' => 'cash',
            'amount' => $amount,
            'currency' => 'GHS',
            'status' => 'succeeded',
            'verified_at' => now(),
            'received_at' => now(),
            'reporting_date' => now()->toDateString(),
        ]);

        $credit = app(CustomerCreditService::class);
        $credit->classifyReceipt($payment->id, 'advance', 'corp-intent-'.strtoupper(bin2hex(random_bytes(4))), 'Corporate advance received', $fixture['staff']);
        $credit->designateCredit($payment->id, $amount, 'corp-credit-'.strtoupper(bin2hex(random_bytes(4))), 'Organisation credit designation', $fixture['staff']);
    }

    public function test_authorised_staff_apply_organisation_credit_and_the_balance_is_recalculated(): void
    {
        $f = $this->bootstrap();
        $invoice = $this->issuedInvoice($f);
        $this->assertSame('250.00', (string) $invoice->total);
        $this->organisationCredit($f, '300.00');

        Sanctum::actingAs($f['staff']);
        $applied = $this->postJson('/api/v1/admin/customer-credit/applications', [
            'commercial_document_id' => $invoice->id,
            'amount' => '100.00',
            'operation_reference' => 'corp-apply-0001',
            'reason' => 'Apply organisation credit to the corporate invoice',
        ])->assertCreated();

        $entry = CustomerCreditLedgerEntry::query()->where('operation_reference', 'corp-apply-0001')->firstOrFail();
        $this->assertSame('application', $entry->entry_type);
        $this->assertSame($f['organisation']->id, (int) $entry->organisation_id);
        $this->assertNull($entry->customer_id);
        $this->assertSame($invoice->id, (int) $entry->commercial_document_id);
        $this->assertSame('100.00', (string) $entry->amount);

        $balance = app(CustomerCreditService::class)->balanceMinor($f['organisation'], 'GHS');
        $this->assertSame(20000, $balance);

        // The invoice outstanding balance reflects the applied credit.
        $this->postJson("/api/v1/admin/corporate-orders/".CorporateMealOrder::query()->latest('id')->firstOrFail()->id."/sync-payment")->assertOk();
        $this->getJson('/api/v1/admin/corporate-orders/'.CorporateMealOrder::query()->latest('id')->firstOrFail()->id)
            ->assertOk()
            ->assertJsonPath('data.financials.credit_applied_amount', '100.00')
            ->assertJsonPath('data.financials.outstanding_balance', '150.00');

        // Replaying the same operation reference never double-applies.
        $this->postJson('/api/v1/admin/customer-credit/applications', [
            'commercial_document_id' => $invoice->id,
            'amount' => '100.00',
            'operation_reference' => 'corp-apply-0001',
            'reason' => 'Apply organisation credit to the corporate invoice',
        ])->assertCreated();
        $this->assertSame(1, CustomerCreditLedgerEntry::query()->where('operation_reference', 'corp-apply-0001')->count());
        $this->assertSame(20000, app(CustomerCreditService::class)->balanceMinor($f['organisation'], 'GHS'));
    }

    public function test_credit_application_cannot_exceed_available_credit_or_the_invoice_balance(): void
    {
        $f = $this->bootstrap();
        $invoice = $this->issuedInvoice($f);
        $this->organisationCredit($f, '120.00');

        Sanctum::actingAs($f['staff']);
        $this->postJson('/api/v1/admin/customer-credit/applications', [
            'commercial_document_id' => $invoice->id,
            'amount' => '121.00',
            'operation_reference' => 'corp-apply-over-credit',
            'reason' => 'More than the available organisation credit',
        ])->assertStatus(409);

        $this->postJson('/api/v1/admin/customer-credit/applications', [
            'commercial_document_id' => $invoice->id,
            'amount' => '120.00',
            'operation_reference' => 'corp-apply-part-1',
            'reason' => 'Apply the whole available credit',
        ])->assertCreated();

        // Outstanding is now 130.00 but no credit is left: both guards hold.
        $this->postJson('/api/v1/admin/customer-credit/applications', [
            'commercial_document_id' => $invoice->id,
            'amount' => '10.00',
            'operation_reference' => 'corp-apply-part-2',
            'reason' => 'No credit remains',
        ])->assertStatus(409);

        $this->assertSame(1, CustomerCreditLedgerEntry::query()->where('entry_type', 'application')->count());
    }

    public function test_credit_ownership_is_validated_and_unauthorised_users_are_blocked(): void
    {
        $f = $this->bootstrap();
        $invoice = $this->issuedInvoice($f);

        // No credit exists for this organisation yet.
        Sanctum::actingAs($f['staff']);
        $this->postJson('/api/v1/admin/customer-credit/applications', [
            'commercial_document_id' => $invoice->id,
            'amount' => '10.00',
            'operation_reference' => 'corp-apply-no-credit',
            'reason' => 'No credit available',
        ])->assertStatus(409);

        // A personal invoice cannot consume organisation credit.
        $personal = CommercialDocument::create([
            'document_number' => 'CORP-PERSONAL-1', 'document_type' => 'invoice', 'status' => 'issued',
            'customer_id' => $f['owner']->id, 'currency' => 'GHS', 'subtotal' => '50.00',
            'discount_amount' => '0.00', 'tax_amount' => '0.00', 'total' => '50.00',
            'issue_date' => today(), 'issued_at' => now(),
        ]);
        $this->organisationCredit($f, '50.00');
        $this->postJson('/api/v1/admin/customer-credit/applications', [
            'commercial_document_id' => $personal->id,
            'amount' => '10.00',
            'operation_reference' => 'corp-apply-personal',
            'reason' => 'Organisation credit against a personal invoice',
        ])->assertStatus(409);

        // Staff without the financial permission cannot apply credit.
        $outsider = $this->corporateStaff(['corporate_orders.view']);
        Sanctum::actingAs($outsider);
        $this->postJson('/api/v1/admin/customer-credit/applications', [
            'commercial_document_id' => $invoice->id,
            'amount' => '10.00',
            'operation_reference' => 'corp-apply-outsider',
            'reason' => 'Attempt without permission',
        ])->assertForbidden();

        // A customer representative cannot apply credit either.
        Sanctum::actingAs($f['owner']);
        $this->postJson('/api/v1/admin/customer-credit/applications', [
            'commercial_document_id' => $invoice->id,
            'amount' => '10.00',
            'operation_reference' => 'corp-apply-customer',
            'reason' => 'Attempt from the customer API',
        ])->assertForbidden();
    }
}
