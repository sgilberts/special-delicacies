<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 21 (P21.4) — stock counts and reconciliation.
 *
 * S14 (owner approved): a count is submitted by the counter and approved by a
 * different authorised person. The system quantity is snapshotted when the count
 * is created; a movement after that snapshot must be surfaced before approval can
 * overwrite it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_count_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('stock_location_id')->constrained('stock_locations')->restrictOnDelete();
            $table->string('status', 20)->default('counting');
            $table->string('scope_notes', 500)->nullable();
            $table->timestamp('snapshot_at');
            // Highest ledger id at snapshot time. Any later movement is an
            // intervening movement that must be surfaced before approval.
            $table->unsignedBigInteger('snapshot_movement_id')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_notes', 500)->nullable();
            $table->timestamps();
            $table->index(['stock_location_id', 'status'], 'stock_count_sessions_location');
        });

        Schema::create('stock_count_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_count_session_id')->constrained('stock_count_sessions')->cascadeOnDelete();
            $table->foreignId('stock_item_id')->constrained('stock_items')->restrictOnDelete();
            $table->foreignId('stock_batch_id')->nullable()->constrained('stock_batches')->nullOnDelete();
            $table->unsignedBigInteger('batch_key')->default(0);
            $table->decimal('system_quantity', 18, 3);
            $table->decimal('physical_quantity', 18, 3)->nullable();
            $table->decimal('variance', 18, 3)->nullable();
            $table->foreignId('unit_id')->constrained('stock_units')->restrictOnDelete();
            $table->string('notes', 500)->nullable();
            $table->foreignId('counted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('counted_at')->nullable();
            $table->timestamps();
            $table->unique(['stock_count_session_id', 'stock_item_id', 'batch_key'], 'stock_count_lines_unique');
            $table->index(['stock_count_session_id', 'physical_quantity'], 'stock_count_lines_progress');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_count_lines');
        Schema::dropIfExists('stock_count_sessions');
    }
};
