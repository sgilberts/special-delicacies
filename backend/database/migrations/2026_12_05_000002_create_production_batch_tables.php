<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 23 (P23.5) — traceable batch and bulk preparation.
 *
 * A batch groups preparation work that the kitchen chooses to cook together. It
 * never replaces a production job: every originating production job (and, where
 * recorded, its item) keeps an explicit allocation row, so customer ownership,
 * destination and quantity allocation survive the grouping.
 *
 * No yield, wastage or batch-size rule is encoded here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_batches', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->unsignedBigInteger('kitchen_station_id')->nullable();
            $table->string('station_label', 60)->nullable();
            $table->foreignId('recipe_version_id')->nullable()->constrained('recipe_versions')->nullOnDelete();
            $table->decimal('planned_quantity', 12, 3)->default(0);
            $table->decimal('actual_quantity', 12, 3)->nullable();
            $table->string('status', 20)->default('planned');
            $table->text('notes')->nullable();
            $table->text('exception_notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancelled_reason')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::create('production_batch_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_batch_id')->constrained('production_batches')->cascadeOnDelete();
            $table->foreignId('production_job_id')->constrained('production_jobs')->cascadeOnDelete();
            $table->foreignId('production_job_item_id')->nullable()->constrained('production_job_items')->nullOnDelete();
            $table->decimal('allocated_quantity', 12, 3)->default(0);
            $table->timestamps();

            // A source line can appear only once in the same batch.
            $table->unique(['production_batch_id', 'production_job_id', 'production_job_item_id'], 'production_batch_jobs_source_unique');
            $table->index('production_job_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_batch_jobs');
        Schema::dropIfExists('production_batches');
    }
};
