<?php

namespace Tests\Feature\Finance;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 25.5 — accounts payable register.
 *
 * Supplier invoices are recorded claims, not approved or settled payables, and
 * the API must say so rather than inventing a paid or outstanding figure.
 */
class PayablesRegisterTest extends TestCase
{
    use RefreshDatabase;

    private User $financeUser;
    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create(['name' => 'Payables Viewer', 'slug' => 'payables-viewer']);
        $role->permissions()->sync(Permission::whereIn('slug', [
            'financials.payables.view',
            'financials.reports.export',
        ])->pluck('id'));

        $this->financeUser = User::factory()->create(['is_active' => true]);
        $this->financeUser->roles()->attach($role);

        $this->supplier = Supplier::create([
            'code' => 'SUP-P25', 'name' => 'Accra Wholesale', 'is_active' => true, 'created_by' => $this->financeUser->id,
        ]);
    }

    public function test_a_recorded_supplier_invoice_appears_with_no_settlement_claim(): void
    {
        $this->supplierInvoice('INV-SUP-1', '1200.00', now()->subDays(40)->toDateString());

        Sanctum::actingAs($this->financeUser);
        $response = $this->getJson('/api/v1/admin/financials/payables')->assertOk();

        $response->assertJsonPath('data.0.supplier', 'Accra Wholesale')
            ->assertJsonPath('data.0.amount', '1200.00')
            ->assertJsonPath('data.0.settlement', 'not_recorded')
            ->assertJsonPath('data.0.due_passed', true)
            ->assertJsonPath('policy.settlement', 'No supplier payment record exists in this application. Outstanding payables and paid amounts are therefore not reported. Supplier payment and settlement await owner approval (D25-08).');
    }

    public function test_the_summary_totals_recorded_obligations_per_currency(): void
    {
        $this->supplierInvoice('INV-SUP-2', '1000.00', now()->addDays(10)->toDateString());
        $this->supplierInvoice('INV-SUP-3', '250.50', now()->subDays(3)->toDateString());
        $this->supplierInvoice('INV-SUP-USD', '400.00', null, 'USD');

        Sanctum::actingAs($this->financeUser);
        $response = $this->getJson('/api/v1/admin/financials/payables/summary')->assertOk();

        $currencies = collect($response->json('data.currencies'))->keyBy('currency');
        $this->assertSame('1250.50', $currencies['GHS']['recorded_total']);
        $this->assertSame(2, $currencies['GHS']['invoice_count']);
        $this->assertSame('250.50', $currencies['GHS']['due_passed_total']);
        $this->assertSame(1, $currencies['GHS']['due_passed_count']);
        $this->assertSame('400.00', $currencies['USD']['recorded_total']);
        $this->assertSame(1, $response->json('data.suppliers'));
    }

    public function test_supplier_totals_come_from_invoices_not_purchase_orders(): void
    {
        $this->supplierInvoice('INV-SUP-4', '300.00', null);

        Sanctum::actingAs($this->financeUser);
        $this->getJson('/api/v1/admin/financials/payables/suppliers')
            ->assertOk()
            ->assertJsonPath('data.0.supplier', 'Accra Wholesale')
            ->assertJsonPath('data.0.recorded_total', '300.00')
            ->assertJsonPath('data.0.invoice_count', 1)
            ->assertJsonPath('data.0.payments_recorded', '0.00')
            ->assertJsonPath('data.0.outstanding', null);
    }

    public function test_payables_require_permission(): void
    {
        $plain = User::factory()->create(['is_active' => true]);
        Sanctum::actingAs($plain);

        $this->getJson('/api/v1/admin/financials/payables')->assertForbidden();
        $this->getJson('/api/v1/admin/financials/payables/summary')->assertForbidden();
    }

    private function supplierInvoice(string $number, string $amount, ?string $dueDate, string $currency = 'GHS'): SupplierInvoice
    {
        return SupplierInvoice::create([
            'reference' => 'SI-'.$number,
            'supplier_id' => $this->supplier->id,
            'invoice_number' => $number,
            'normalized_invoice_number' => SupplierInvoice::normalizeNumber($number),
            'invoice_date' => now()->subDays(5)->toDateString(),
            'due_date' => $dueDate,
            'currency' => $currency,
            'amount' => $amount,
            'recorded_by' => $this->financeUser->id,
        ]);
    }
}
