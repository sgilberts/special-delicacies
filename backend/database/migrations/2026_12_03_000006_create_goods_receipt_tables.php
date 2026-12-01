<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 21 (P21.7) — goods receiving.
 *
 * P4/P5/P6 (owner approved): partial deliveries are allowed, excess delivery is
 * rejected, and delivered = accepted + rejected + damaged. Only the accepted
 * quantity creates a stock movement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('goods_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
            $table->foreignId('received_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('received_at');
            $table->text('notes')->nullable();
            $table->string('idempotency_key', 120)->nullable()->unique();
            $table->timestamps();
            $table->index(['purchase_order_id', 'received_at'], 'goods_receipts_order');
        });

        Schema::create('goods_receipt_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goods_receipt_id')->constrained('goods_receipts')->cascadeOnDelete();
            $table->foreignId('purchase_order_line_id')->constrained('purchase_order_lines')->restrictOnDelete();
            $table->foreignId('stock_item_id')->constrained('stock_items')->restrictOnDelete();
            $table->decimal('delivered_quantity', 18, 3);
            $table->decimal('accepted_quantity', 18, 3);
            $table->decimal('rejected_quantity', 18, 3)->default(0);
            $table->decimal('damaged_quantity', 18, 3)->default(0);
            $table->foreignId('unit_id')->constrained('stock_units')->restrictOnDelete();
            $table->string('batch_reference', 80)->nullable();
            $table->date('expiry_date')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->foreignId('stock_batch_id')->nullable()->constrained('stock_batches')->nullOnDelete();
            $table->timestamps();
            $table->index(['goods_receipt_id', 'stock_item_id'], 'goods_receipt_lines_item');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('goods_receipt_lines');
        Schema::dropIfExists('goods_receipts');
    }
};
