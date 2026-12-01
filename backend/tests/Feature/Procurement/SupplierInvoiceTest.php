<?php

namespace Tests\Feature\Procurement;

use App\Models\SupplierInvoice;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\TestCase;

/**
 * Phase 21 (P7/P8, owner approved) — supplier invoice recording only: duplicate
 * prevention, optional due date, and no payment semantics anywhere.
 */
class SupplierInvoiceTest extends TestCase
{
    use CreatesInventoryFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_a_supplier_invoice_is_recorded_without_a_paid_status(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');
        $supplier = $this->supplier();

        $response = $this->postJson('/api/v1/admin/supplier-invoices', [
            'supplier_id' => $supplier->id,
            'invoice_number' => 'INV-2026-001',
            'invoice_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'currency' => 'GHS',
            'amount' => 1250.75,
        ])->assertCreated();

        $this->assertSame('recorded', $response->json('data.status'));
        $this->assertArrayNotHasKey('paid_at', $response->json('data'));
        $this->assertArrayNotHasKey('paid_status', $response->json('data'));

        $invoice = SupplierInvoice::query()->firstOrFail();
        $this->assertSame('1250.75', $invoice->amount);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('supplier_invoices', 'paid_at'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('supplier_invoices', 'status'));
    }

    public function test_a_duplicate_supplier_invoice_is_rejected_after_normalisation(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');
        $supplier = $this->supplier();

        $this->postJson('/api/v1/admin/supplier-invoices', [
            'supplier_id' => $supplier->id,
            'invoice_number' => 'INV-777',
            'invoice_date' => now()->toDateString(),
            'amount' => 100,
        ])->assertCreated();

        $this->postJson('/api/v1/admin/supplier-invoices', [
            'supplier_id' => $supplier->id,
            'invoice_number' => '  inv-777  ',
            'invoice_date' => now()->toDateString(),
            'amount' => 100,
        ])->assertStatus(422);

        $this->assertSame(1, SupplierInvoice::query()->count());
    }

    public function test_a_due_date_is_optional_and_never_invented(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');
        $supplier = $this->supplier();

        $this->postJson('/api/v1/admin/supplier-invoices', [
            'supplier_id' => $supplier->id,
            'invoice_number' => 'INV-NO-DUE',
            'invoice_date' => now()->toDateString(),
            'amount' => 50,
        ])->assertCreated()->assertJsonPath('data.due_date', null);

        $this->assertNull(SupplierInvoice::query()->firstOrFail()->due_date);
    }

    public function test_the_invoice_is_never_stored_as_a_customer_commercial_document(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');
        $supplier = $this->supplier();

        $this->postJson('/api/v1/admin/supplier-invoices', [
            'supplier_id' => $supplier->id,
            'invoice_number' => 'INV-SEPARATE',
            'invoice_date' => now()->toDateString(),
            'amount' => 10,
        ])->assertCreated();

        $this->assertSame(0, DB::table('commercial_documents')->count());
        $this->assertSame(1, SupplierInvoice::query()->count());
    }

    public function test_an_invoice_cannot_reference_another_suppliers_order(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');
        $item = $this->item();
        $supplierA = $this->supplier();
        $supplierB = $this->supplier();
        $order = $this->approvedPurchaseOrder($item, $supplierA);

        $this->postJson('/api/v1/admin/supplier-invoices', [
            'supplier_id' => $supplierB->id,
            'invoice_number' => 'INV-WRONG-PO',
            'invoice_date' => now()->toDateString(),
            'amount' => 10,
            'purchase_order_id' => $order->id,
        ])->assertStatus(422);
    }

    public function test_recording_a_supplier_invoice_requires_its_permission(): void
    {
        $this->actingAs($this->staffWith(['procurement.view']), 'sanctum');

        $this->postJson('/api/v1/admin/supplier-invoices', [
            'supplier_id' => $this->supplier()->id,
            'invoice_number' => 'INV-NO-PERM',
            'invoice_date' => now()->toDateString(),
            'amount' => 1,
        ])->assertForbidden();
    }
}
