<?php

namespace App\Http\Controllers\Api\V1\Admin\Procurement;

use App\Http\Controllers\Concerns\SortsListings;
use App\Http\Controllers\Controller;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Services\AuditService;
use App\Services\Inventory\Decimal;
use App\Services\Inventory\ReferenceGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Phase 21 (P9, owner approved) — the supplier directory.
 *
 * Supplier activity is raw operational counts and recorded dates. No performance
 * score or rating is calculated and no default payment terms are stored.
 */
class SupplierController extends Controller
{
    use SortsListings;

    public function __construct(private readonly AuditService $audit) {}

    public function index(Request $request): JsonResponse
    {
        $query = Supplier::query()->with('categories:id,name');

        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->query('search')).'%';
            $query->where(fn ($inner) => $inner->where('name', 'like', $term)
                ->orWhere('code', 'like', $term)
                ->orWhere('email', 'like', $term)
                ->orWhere('phone', 'like', $term));
        }

        if ($request->filled('status')) {
            $query->where('is_active', $request->query('status') === 'active');
        }

        if ($request->filled('category_id')) {
            $categoryId = $request->integer('category_id');
            $query->whereHas('categories', fn ($category) => $category->where('stock_categories.id', $categoryId));
        }

        $this->applySort($query, $request, [
            'code' => 'code',
            'supplier' => 'name',
            'contact' => 'contact_person',
            'status' => 'is_active',
        ], 'name', 'asc');

        $page = $query->paginate(max(1, min($request->integer('per_page', 25), 100)));

        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn (Supplier $supplier) => $this->present($supplier))->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateSupplier($request);

        $supplier = Supplier::create([
            'code' => $validated['code'] ?? ReferenceGenerator::make('SUP'),
            'name' => $validated['name'],
            'contact_person' => $validated['contact_person'] ?? null,
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'address' => $validated['address'] ?? null,
            'notes' => $validated['notes'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
            'created_by' => $request->user()->id,
        ]);

        $supplier->categories()->sync($validated['category_ids'] ?? []);
        $this->audit->log($request->user(), 'suppliers.created', "Created supplier {$supplier->name}", $supplier);

        return response()->json(['success' => true, 'message' => 'Supplier created.', 'data' => $this->present($supplier->load('categories'))], 201);
    }

    public function show(int $id): JsonResponse
    {
        $supplier = Supplier::query()->with('categories:id,name')->findOrFail($id);

        $orders = PurchaseOrder::query()->where('supplier_id', $supplier->id);
        $orderIds = (clone $orders)->select('id');
        $receipts = GoodsReceipt::query()->whereIn('purchase_order_id', $orderIds);
        $receiptIds = (clone $receipts)->select('id');

        return response()->json([
            'success' => true,
            'data' => $this->present($supplier) + [
                'address' => $supplier->address,
                'notes' => $supplier->notes,
                'created_at' => $supplier->created_at?->toIso8601String(),
                'activity' => [
                    'purchase_orders' => (clone $orders)->count(),
                    'completed_receipts' => (clone $receipts)->count(),
                    'partial_receipts' => (clone $orders)->where('status', PurchaseOrder::STATUS_PARTIALLY_RECEIVED)->count(),
                    'rejected_or_damaged_lines' => \Illuminate\Support\Facades\DB::table('goods_receipt_lines')
                        ->whereIn('goods_receipt_id', $receiptIds)
                        ->where(fn ($inner) => $inner->where('rejected_quantity', '>', 0)->orWhere('damaged_quantity', '>', 0))
                        ->count(),
                    'last_delivery_date' => (clone $receipts)->max('received_at'),
                    'recorded_invoice_count' => SupplierInvoice::query()->where('supplier_id', $supplier->id)->count(),
                    'recorded_invoice_amount' => Decimal::money(SupplierInvoice::query()->where('supplier_id', $supplier->id)->sum('amount')),
                ],
                'recent_purchase_orders' => (clone $orders)->withCount('lines')->orderByDesc('id')->limit(10)->get()->map(fn (PurchaseOrder $order) => [
                    'reference' => $order->reference,
                    'status' => $order->status,
                    'status_label' => PurchaseOrder::LABELS[$order->status] ?? $order->status,
                    'total_amount' => (string) $order->total_amount,
                    'currency' => $order->currency,
                    'lines_count' => $order->lines_count,
                    'created_at' => $order->created_at?->toDateString(),
                ])->all(),
                'recent_receipts' => (clone $receipts)->orderByDesc('id')->limit(10)->get()->map(fn (GoodsReceipt $receipt) => [
                    'reference' => $receipt->reference,
                    'received_at' => $receipt->received_at?->toIso8601String(),
                    'purchase_order_id' => $receipt->purchase_order_id,
                ])->all(),
                'recent_invoices' => SupplierInvoice::query()->where('supplier_id', $supplier->id)->orderByDesc('id')->limit(10)->get()->map(fn (SupplierInvoice $invoice) => [
                    'reference' => $invoice->reference,
                    'invoice_number' => $invoice->invoice_number,
                    'invoice_date' => $invoice->invoice_date?->toDateString(),
                    'due_date' => $invoice->due_date?->toDateString(),
                    'amount' => (string) $invoice->amount,
                    'currency' => $invoice->currency,
                ])->all(),
            ],
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $supplier = Supplier::query()->findOrFail($id);
        $validated = $this->validateSupplier($request, $supplier);

        $old = $supplier->only(['code', 'name', 'email', 'phone', 'is_active']);

        $supplier->fill(array_filter([
            'code' => $validated['code'] ?? null,
            'name' => $validated['name'] ?? null,
            'contact_person' => $validated['contact_person'] ?? null,
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'address' => $validated['address'] ?? null,
            'notes' => $validated['notes'] ?? null,
            'is_active' => $validated['is_active'] ?? null,
        ], fn ($value) => $value !== null))->save();

        if (array_key_exists('category_ids', $validated)) {
            $supplier->categories()->sync($validated['category_ids'] ?? []);
        }

        $this->audit->log($request->user(), 'suppliers.updated', "Updated supplier {$supplier->name}", $supplier, $old, $supplier->only(array_keys($old)));

        return response()->json(['success' => true, 'message' => 'Supplier updated.', 'data' => $this->present($supplier->fresh('categories'))]);
    }

    public function deactivate(Request $request, int $id): JsonResponse
    {
        $supplier = Supplier::query()->findOrFail($id);
        $supplier->forceFill(['is_active' => false])->save();

        $this->audit->log($request->user(), 'suppliers.deactivated', "Deactivated supplier {$supplier->name}", $supplier);

        return response()->json(['success' => true, 'message' => 'Supplier deactivated. Historical orders and invoices are preserved.']);
    }

    private function validateSupplier(Request $request, ?Supplier $supplier = null): array
    {
        return $request->validate([
            'code' => ['nullable', 'string', 'max:40', Rule::unique('suppliers', 'code')->ignore($supplier?->id)],
            'name' => [$supplier ? 'sometimes' : 'required', 'string', 'max:160'],
            'contact_person' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string'],
            'is_active' => ['sometimes', 'boolean'],
            'category_ids' => ['sometimes', 'array'],
            'category_ids.*' => ['integer', 'exists:stock_categories,id'],
        ]);
    }

    private function present(Supplier $supplier): array
    {
        return [
            'id' => $supplier->id,
            'code' => $supplier->code,
            'name' => $supplier->name,
            'contact_person' => $supplier->contact_person,
            'email' => $supplier->email,
            'phone' => $supplier->phone,
            'is_active' => $supplier->is_active,
            'categories' => $supplier->relationLoaded('categories') ? $supplier->categories->map(fn ($category) => ['id' => $category->id, 'name' => $category->name])->all() : [],
        ];
    }
}
