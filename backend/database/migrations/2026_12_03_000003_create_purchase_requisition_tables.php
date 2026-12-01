<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 21 (P21.6) — purchase requisitions and their approval history.
 *
 * P1/P2 (owner approved): one approval level for every amount, and the
 * requester may never approve their own requisition. The decision is enforced in
 * the service and recorded in `purchase_requisition_events`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_requisitions', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('requesting_location_id')->nullable()->constrained('stock_locations')->nullOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('status', 20)->default('draft');
            $table->string('reason', 500);
            $table->date('required_date')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_notes', 500)->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at'], 'purchase_requisitions_status');
            $table->index(['requested_by', 'status'], 'purchase_requisitions_requester');
        });

        Schema::create('purchase_requisition_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_requisition_id')->constrained('purchase_requisitions')->cascadeOnDelete();
            $table->foreignId('stock_item_id')->constrained('stock_items')->restrictOnDelete();
            $table->decimal('quantity', 18, 3);
            $table->foreignId('unit_id')->constrained('stock_units')->restrictOnDelete();
            $table->foreignId('preferred_supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->string('notes', 255)->nullable();
            $table->timestamps();
            $table->index(['purchase_requisition_id', 'stock_item_id'], 'requisition_lines_item');
        });

        Schema::create('purchase_requisition_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_requisition_id')->constrained('purchase_requisitions')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 40);
            $table->string('notes', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['purchase_requisition_id', 'created_at'], 'requisition_events_history');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_requisition_events');
        Schema::dropIfExists('purchase_requisition_lines');
        Schema::dropIfExists('purchase_requisitions');
    }
};
