<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 23 (P23.9) — delayed preparation alerts.
 *
 * One alert row per (production job, expected completion) pair, enforced by the
 * dedupe key, so a repeated scan of an unchanged delay updates `last_raised_at`
 * instead of raising a second alert. The alert carries no financial or customer
 * contact detail and never changes a promised delivery time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_job_id')->constrained('production_jobs')->cascadeOnDelete();
            $table->string('alert_type', 30)->default('preparation_delayed');
            $table->string('dedupe_key', 191)->unique();
            $table->string('status', 20)->default('open');
            $table->timestamp('first_raised_at');
            $table->timestamp('last_raised_at');
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('acknowledgement_note')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['status', 'last_raised_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_alerts');
    }
};
