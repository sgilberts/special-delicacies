<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 21 (P21.3) — ingredient batches.
 *
 * S9 (owner approved): a batch is always selected explicitly; nothing here
 * applies FIFO or FEFO. S10: expiry is optional and never invented.
 *
 * `goods_receipt_id` is indexed but not constrained here because the goods
 * receipt tables are created by the next migration; the relationship is still
 * enforced by the service that writes both rows in one transaction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_item_id')->constrained('stock_items')->restrictOnDelete();
            $table->foreignId('stock_location_id')->constrained('stock_locations')->restrictOnDelete();
            $table->string('batch_reference', 80);
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->unsignedBigInteger('goods_receipt_id')->nullable();
            $table->decimal('received_quantity', 18, 3);
            $table->decimal('remaining_quantity', 18, 3);
            $table->date('received_at');
            // S10: null means no expiry date was supplied. Never calculated.
            $table->date('expiry_date')->nullable();
            $table->string('status', 20)->default('accepted');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['stock_item_id', 'stock_location_id', 'batch_reference'], 'stock_batches_unique');
            $table->index(['stock_item_id', 'expiry_date'], 'stock_batches_expiry');
            $table->index(['stock_location_id', 'remaining_quantity'], 'stock_batches_remaining');
            $table->index(['goods_receipt_id'], 'stock_batches_receipt');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_batches');
    }
};
