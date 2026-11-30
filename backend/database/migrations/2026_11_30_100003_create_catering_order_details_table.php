<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 12 — production planning and fulfilment detail for confirmed catering
 * orders. The canonical order status stays on `orders`; this table carries the
 * catering-only operational stage and its recorded milestones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catering_order_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catering_request_id')->unique()->constrained('catering_requests')->restrictOnDelete();
            $table->foreignId('order_id')->unique()->constrained('orders')->restrictOnDelete();
            $table->string('stage', 40)->default('production_planning');
            $table->foreignId('assigned_staff_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('prep_notes')->nullable();
            $table->timestamp('quality_checked_at')->nullable();
            $table->foreignId('quality_checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('packed_at')->nullable();
            $table->foreignId('packed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('dispatch_notes')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('collected_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('cancelled_reason')->nullable();
            $table->timestamps();

            $table->index(['stage', 'created_at'], 'catering_order_details_stage_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catering_order_details');
    }
};
