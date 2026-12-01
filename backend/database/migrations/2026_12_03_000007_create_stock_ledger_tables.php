<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 21 (P21.2) — the append-only stock movement ledger and the derived
 * balances.
 *
 * The ledger is authoritative. `stock_balances` is a transactional cache of the
 * sum of posted movements and is never edited directly by an operator.
 *
 * `batch_key` exists because MySQL unique indexes do not treat NULLs as equal:
 * coalescing the batch id to 0 gives one balance row per item/location when the
 * item is not batch tracked, while still keeping per-batch rows for a tracked
 * item.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('stock_item_id')->constrained('stock_items')->restrictOnDelete();
            $table->foreignId('stock_location_id')->constrained('stock_locations')->restrictOnDelete();
            $table->foreignId('stock_batch_id')->nullable()->constrained('stock_batches')->restrictOnDelete();
            $table->unsignedBigInteger('batch_key')->default(0);
            $table->string('movement_type', 40);
            $table->string('direction', 3); // in | out
            $table->decimal('quantity', 18, 3);
            // Movement quantity converted to the item's base unit. All balance
            // arithmetic uses this value, so a movement keeps the unit that was
            // actually entered while the ledger stays exactly comparable.
            $table->decimal('base_quantity', 18, 3);
            $table->foreignId('unit_id')->constrained('stock_units')->restrictOnDelete();
            $table->decimal('unit_cost', 18, 4)->nullable();
            $table->string('source_type', 60)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('source_reference', 80)->nullable();
            $table->string('reason', 500);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('idempotency_key', 120)->nullable()->unique();
            $table->timestamp('occurred_at');
            $table->timestamps();
            $table->index(['stock_item_id', 'stock_location_id', 'created_at'], 'stock_movements_item_location_time');
            $table->index(['movement_type', 'created_at'], 'stock_movements_type_time');
            $table->index(['source_type', 'source_id'], 'stock_movements_source');
        });

        Schema::create('stock_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_item_id')->constrained('stock_items')->restrictOnDelete();
            $table->foreignId('stock_location_id')->constrained('stock_locations')->restrictOnDelete();
            $table->foreignId('stock_batch_id')->nullable()->constrained('stock_batches')->restrictOnDelete();
            $table->unsignedBigInteger('batch_key')->default(0);
            $table->decimal('quantity', 18, 3)->default(0);
            $table->timestamp('last_movement_at')->nullable();
            $table->timestamps();
            $table->unique(['stock_item_id', 'stock_location_id', 'batch_key'], 'stock_balances_unique');
            $table->index(['stock_location_id', 'quantity'], 'stock_balances_location_quantity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_balances');
        Schema::dropIfExists('stock_movements');
    }
};
