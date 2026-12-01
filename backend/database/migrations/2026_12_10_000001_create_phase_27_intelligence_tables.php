<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 27 — business intelligence records.
 *
 * Additive only. No Phase 19–26 table is altered. Three records are stored:
 *
 * 1. A forecast run: what was calculated, with which method and sources, so a
 *    displayed forecast can always be explained and compared later.
 * 2. An assistant exchange: the question, the allowlisted tool that answered it
 *    and the source references. The raw prompt is truncated; no personal data
 *    is copied here.
 * 3. An anomaly acknowledgement: management's review note for a detected
 *    operational indicator.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intelligence_forecast_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->string('domain', 30); // ingredient | production | purchasing | event
            $table->string('method', 40);
            $table->unsignedSmallInteger('horizon_days');
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('parameters')->nullable();
            $table->json('summary')->nullable();
            $table->json('warnings')->nullable();
            $table->json('accuracy')->nullable();
            $table->json('data_freshness')->nullable();
            $table->timestamps();
            $table->index(['domain', 'created_at'], 'intelligence_runs_domain_time');
            $table->index(['generated_by', 'created_at'], 'intelligence_runs_actor_time');
        });

        Schema::create('intelligence_assistant_exchanges', function (Blueprint $table): void {
            $table->id();
            $table->uuid('reference')->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('question', 500);
            $table->string('tool', 60)->nullable();
            $table->string('status', 30); // answered | insufficient_data | denied | unsupported | provider_unavailable
            $table->json('parameters')->nullable();
            $table->json('sources')->nullable();
            $table->json('response')->nullable();
            $table->string('provider', 40);
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'created_at'], 'intelligence_assistant_user_time');
            $table->index(['status', 'created_at'], 'intelligence_assistant_status_time');
        });

        Schema::create('intelligence_anomaly_acknowledgements', function (Blueprint $table): void {
            $table->id();
            $table->string('anomaly_key', 120)->unique();
            $table->string('module', 40);
            $table->string('severity', 20);
            $table->foreignId('acknowledged_by')->constrained('users')->restrictOnDelete();
            $table->string('note', 500)->nullable();
            $table->timestamp('acknowledged_at');
            $table->timestamps();
            $table->index(['module', 'acknowledged_at'], 'intelligence_ack_module_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intelligence_anomaly_acknowledgements');
        Schema::dropIfExists('intelligence_assistant_exchanges');
        Schema::dropIfExists('intelligence_forecast_runs');
    }
};
