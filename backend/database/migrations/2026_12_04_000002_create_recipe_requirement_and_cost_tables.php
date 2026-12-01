<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 22 (P22.4/P22.5/P22.6/P22.7) — requirement runs, availability lines,
 * cost snapshots and production ingredient issues.
 *
 * A requirement run is a read-only projection: it stores what was calculated and
 * the exact recipe version each source line used. Nothing here moves stock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ingredient_requirement_runs', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('window_from')->nullable();
            $table->timestamp('window_to')->nullable();
            $table->json('summary')->nullable();
            $table->json('unresolved')->nullable();
            $table->json('excluded')->nullable();
            $table->timestamps();
            $table->index('created_at', 'requirement_runs_created');
        });

        Schema::create('ingredient_requirement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('requirement_run_id')->constrained('ingredient_requirement_runs')->cascadeOnDelete();
            $table->foreignId('stock_item_id')->constrained('stock_items')->restrictOnDelete();
            $table->foreignId('stock_location_id')->constrained('stock_locations')->restrictOnDelete();
            $table->decimal('required_base_quantity', 18, 3);
            $table->decimal('available_quantity', 18, 3);
            $table->decimal('shortage_quantity', 18, 3);
            $table->decimal('minimum_quantity', 18, 3)->nullable();
            $table->json('sources')->nullable();
            $table->timestamps();
            $table->index(['requirement_run_id', 'stock_item_id'], 'requirement_lines_run_item');
        });

        Schema::create('recipe_cost_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recipe_version_id')->constrained('recipe_versions')->restrictOnDelete();
            $table->string('reason', 20)->default('approval');
            $table->char('currency', 3)->default('GHS');
            $table->string('status', 20)->default('complete');
            $table->decimal('batch_cost', 18, 2)->nullable();
            $table->unsignedInteger('portion_count')->nullable();
            $table->decimal('cost_per_portion', 18, 2)->nullable();
            $table->decimal('menu_price', 10, 2)->nullable();
            $table->decimal('margin_amount', 18, 2)->nullable();
            $table->decimal('margin_percentage', 8, 2)->nullable();
            $table->decimal('food_cost_percentage', 8, 2)->nullable();
            $table->json('lines')->nullable();
            $table->json('missing_items')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['recipe_version_id', 'created_at'], 'cost_snapshots_version_time');
        });

        Schema::create('production_ingredient_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_job_id')->constrained('production_jobs')->restrictOnDelete();
            $table->foreignId('recipe_version_id')->constrained('recipe_versions')->restrictOnDelete();
            $table->foreignId('stock_item_id')->constrained('stock_items')->restrictOnDelete();
            $table->foreignId('stock_location_id')->constrained('stock_locations')->restrictOnDelete();
            $table->foreignId('stock_batch_id')->nullable()->constrained('stock_batches')->restrictOnDelete();
            $table->decimal('quantity', 18, 3);
            $table->foreignId('unit_id')->constrained('stock_units')->restrictOnDelete();
            $table->decimal('base_quantity', 18, 3);
            $table->foreignId('movement_id')->constrained('stock_movements')->restrictOnDelete();
            $table->string('idempotency_key', 120)->unique();
            $table->foreignId('issued_by')->constrained('users')->restrictOnDelete();
            $table->string('notes', 500)->nullable();
            $table->timestamps();
            $table->index(['production_job_id', 'stock_item_id'], 'production_issues_job_item');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_ingredient_issues');
        Schema::dropIfExists('recipe_cost_snapshots');
        Schema::dropIfExists('ingredient_requirement_lines');
        Schema::dropIfExists('ingredient_requirement_runs');
    }
};
