<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 21 (P21.7) — purchase orders.
 *
 * P3 (owner approved): an approved order is immutable. A replacement is a new
 * order that points back at the cancelled one; the original rows are never
 * rewritten. P7 (owner approved): no paid status exists anywhere on this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('purchase_requisition_id')->nullable()->constrained('purchase_requisitions')->nullOnDelete();
            $table->string('status', 24)->default('draft');
            $table->string('currency', 3)->default('GHS');
            $table->decimal('total_amount', 18, 2)->default(0);
            $table->date('expected_delivery_date')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancellation_reason', 500)->nullable();
            $table->foreignId('replaces_purchase_order_id')->nullable()->constrained('purchase_orders')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'created_at'], 'purchase_orders_status');
            $table->index(['supplier_id', 'status'], 'purchase_orders_supplier');
        });

        Schema::create('purchase_order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
            $table->foreignId('stock_item_id')->constrained('stock_items')->restrictOnDelete();
            $table->decimal('quantity', 18, 3);
            // Accepted quantity booked against this line by goods receipts.
            $table->decimal('received_quantity', 18, 3)->default(0);
            $table->foreignId('unit_id')->constrained('stock_units')->restrictOnDelete();
            // The price the supplier supplied. Never calculated or invented.
            $table->decimal('unit_price', 18, 4)->default(0);
            $table->decimal('line_total', 18, 2)->default(0);
            $table->string('notes', 255)->nullable();
            $table->timestamps();
            $table->index(['purchase_order_id', 'stock_item_id'], 'purchase_order_lines_item');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_order_lines');
        Schema::dropIfExists('purchase_orders');
    }
};
