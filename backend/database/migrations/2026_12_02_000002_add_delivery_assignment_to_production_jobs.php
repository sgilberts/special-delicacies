<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 24 — dispatch assignment, proof of delivery and delivery exceptions.
 *
 * The Phase 17 dispatch lane on `production_jobs` remains the single delivery
 * lifecycle. These additions record who is driving, in what vehicle, what
 * happened to the assignment, how completion was evidenced and what went wrong.
 * No order financial column is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_jobs', function (Blueprint $table) {
            $table->foreignId('driver_profile_id')->nullable()->after('dispatch_assigned_at')
                ->constrained('driver_profiles')->nullOnDelete();
            $table->foreignId('delivery_vehicle_id')->nullable()->after('driver_profile_id')
                ->constrained('delivery_vehicles')->nullOnDelete();
            $table->timestamp('driver_accepted_at')->nullable()->after('delivery_vehicle_id');
            $table->timestamp('driver_arrived_at')->nullable()->after('driver_accepted_at');
        });

        // Append-only assignment history: who assigned whom, why, and when.
        Schema::create('delivery_assignment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_job_id')->constrained('production_jobs')->cascadeOnDelete();
            $table->string('event', 40); // assigned|reassigned|unassigned|accepted|arrived|progress|exception|cancelled
            $table->string('from_dispatch_status', 30)->nullable();
            $table->string('to_dispatch_status', 30)->nullable();
            $table->foreignId('driver_profile_id')->nullable()->constrained('driver_profiles')->nullOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained('delivery_vehicles')->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['production_job_id', 'created_at'], 'delivery_assignment_events_job_index');
        });

        // One proof record per delivery; the evidence required for completion.
        Schema::create('delivery_proofs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_job_id')->unique()->constrained('production_jobs')->cascadeOnDelete();
            $table->string('method', 40); // recipient_confirmation|confirmation_code
            $table->string('recipient_name');
            $table->string('confirmation_code_hash')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recorded_at');
            $table->json('meta')->nullable();
            $table->timestamps();
        });

        Schema::create('delivery_exceptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_job_id')->constrained('production_jobs')->cascadeOnDelete();
            $table->string('category', 40);
            $table->text('description');
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reported_at');
            $table->string('delivery_state', 30)->nullable();
            $table->string('resolution_status', 20)->default('open'); // open|resolved|dismissed
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->timestamps();

            $table->index(['resolution_status', 'reported_at'], 'delivery_exceptions_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_exceptions');
        Schema::dropIfExists('delivery_proofs');
        Schema::dropIfExists('delivery_assignment_events');

        Schema::table('production_jobs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('driver_profile_id');
            $table->dropConstrainedForeignId('delivery_vehicle_id');
            $table->dropColumn(['driver_accepted_at', 'driver_arrived_at']);
        });
    }
};
