<?php

namespace App\Http\Controllers\Api\V1\Admin\Procurement;

use App\Events\Procurement\ProcurementUpdated;
use App\Exceptions\InventoryRuleException;
use App\Http\Controllers\Controller;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Services\AuditService;
use App\Services\Inventory\Decimal;
use App\Services\Inventory\ReferenceGenerator;
use App\Services\Procurement\ProcurementReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Phase 21 (P7/P8, owner approved) — supplier invoice recording only.
 *
 * No payment, no paid status, no allocation and no accounts-payable settlement.
 * A due date is stored only when the supplier supplied one.
 */
class SupplierInvoiceController extends Controller
{
    public function __construct(
        private readonly ProcurementReportService $reports,
        private readonly AuditService $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'policy' => 'Supplier invoices are recorded claims. They are not paid, allocated or settled in Phase 21.',
        ] + $this->reports->invoices($request->query()));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'supplier_id' => ['required', 'exists:suppliers,id'],
            'invoice_number' => ['required', 'string', 'max:80'],
            'invoice_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:invoice_date'],
            'currency' => ['nullable', 'string', 'size:3'],
            'amount' => ['required', 'numeric', 'min:0'],
            'purchase_order_id' => ['nullable', 'exists:purchase_orders,id'],
            'goods_receipt_id' => ['nullable', 'exists:goods_receipts,id'],
            'document_reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
        ]);

        $supplier = Supplier::query()->findOrFail($validated['supplier_id']);

        if (! empty($validated['purchase_order_id'])) {
            $order = PurchaseOrder::query()->find($validated['purchase_order_id']);

            if (! $order || (int) $order->supplier_id !== (int) $supplier->id) {
                throw new InventoryRuleException('The referenced purchase order belongs to a different supplier.');
            }
        }

        if (! empty($validated['goods_receipt_id'])) {
            $receipt = GoodsReceipt::query()->find($validated['goods_receipt_id']);

            if (! $receipt || (! empty($validated['purchase_order_id']) && (int) $receipt->purchase_order_id !== (int) $validated['purchase_order_id'])) {
                throw new InventoryRuleException('The referenced goods receipt does not belong to this purchase order.');
            }
        }

        $normalized = SupplierInvoice::normalizeNumber($validated['invoice_number']);

        $duplicate = SupplierInvoice::query()
            ->where('supplier_id', $supplier->id)
            ->where('normalized_invoice_number', $normalized)
            ->exists();

        if ($duplicate) {
            throw new InventoryRuleException(
                "Supplier invoice {$validated['invoice_number']} has already been recorded for {$supplier->name}."
            );
        }

        $invoice = SupplierInvoice::create([
            'reference' => ReferenceGenerator::make('SINV'),
            'supplier_id' => $supplier->id,
            'invoice_number' => trim($validated['invoice_number']),
            'normalized_invoice_number' => $normalized,
            'invoice_date' => $validated['invoice_date'],
            'due_date' => $validated['due_date'] ?? null,
            'currency' => strtoupper((string) ($validated['currency'] ?? 'GHS')),
            'amount' => Decimal::money($validated['amount']),
            'purchase_order_id' => $validated['purchase_order_id'] ?? null,
            'goods_receipt_id' => $validated['goods_receipt_id'] ?? null,
            'document_reference' => $validated['document_reference'] ?? null,
            'notes' => $validated['notes'] ?? null,
            'recorded_by' => $request->user()->id,
        ]);

        $this->audit->log($request->user(), 'procurement.supplier_invoice_recorded', "Recorded supplier invoice {$invoice->reference} for {$supplier->name}", $invoice, null, [
            'invoice_number' => $invoice->invoice_number,
            'amount' => (string) $invoice->amount,
            'currency' => $invoice->currency,
        ]);

        ProcurementUpdated::dispatch('supplier_invoice', $invoice->reference, 'recorded', $invoice->id);

        return response()->json([
            'success' => true,
            'message' => 'Supplier invoice recorded. No payment or settlement was created.',
            'data' => [
                'id' => $invoice->id,
                'reference' => $invoice->reference,
                'supplier' => $supplier->name,
                'invoice_number' => $invoice->invoice_number,
                'invoice_date' => $invoice->invoice_date?->toDateString(),
                'due_date' => $invoice->due_date?->toDateString(),
                'currency' => $invoice->currency,
                'amount' => (string) $invoice->amount,
                'status' => 'recorded',
            ],
        ], 201);
    }
}
