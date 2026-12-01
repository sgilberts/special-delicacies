<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 17 (P17.2–P17.10) — unified production and fulfilment records.
 *
 * Additive only: no Phase 1–16 table is altered. Every job keeps a traceable
 * link to its source module and to the canonical `orders` row, carries an
 * immutable operational snapshot, and holds no financial column at all —
 * production can never prove or alter payment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();

            // Source ownership: the module row and the canonical order.
            $table->string('source_type', 20);          // order | catering | corporate | school
            $table->unsignedBigInteger('source_id');
            $table->foreignId('source_order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('source_reference', 60)->nullable();
            $table->foreignId('organisation_id')->nullable()->constrained('organisations')->nullOnDelete();
            $table->string('occurrence_key', 64)->default('single');

            // Frozen operational snapshot.
            $table->string('fulfilment_method', 20);    // pickup | collection | delivery | service
            $table->date('fulfilment_date')->nullable();
            $table->timestamp('required_ready_at')->nullable();
            $table->string('service_time', 10)->nullable();
            $table->string('location_label', 160)->nullable();
            $table->text('delivery_address')->nullable();
            $table->foreignId('delivery_zone_id')->nullable()->constrained('delivery_zones')->nullOnDelete();
            $table->text('delivery_instructions')->nullable();
            $table->string('customer_label', 160)->nullable();
            $table->string('subject_label', 160)->nullable();
            $table->text('preparation_notes')->nullable();

            // Operational state.
            $table->string('priority', 20)->default('normal');
            $table->string('status', 30)->default('queued');
            $table->string('kitchen_station', 60)->nullable();
            $table->foreignId('assigned_staff_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('internal_notes')->nullable();

            // Safety flags kept denormalised for queue filtering.
            $table->boolean('has_safety_warnings')->default(false);
            $table->unsignedSmallInteger('safety_critical_count')->default(0);
            $table->boolean('requires_review')->default(false);
            $table->text('review_reason')->nullable();

            // Recorded milestones.
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('preparation_started_at')->nullable();
            $table->timestamp('preparation_completed_at')->nullable();
            $table->timestamp('quality_checked_at')->nullable();
            $table->foreignId('quality_checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('packaging_started_at')->nullable();
            $table->foreignId('packaging_started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('packaged_at')->nullable();
            $table->foreignId('packaged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('collected_at')->nullable();
            $table->foreignId('collected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancelled_reason')->nullable();

            // Dispatch lane (delivery fulfilment only).
            $table->string('dispatch_status', 30)->nullable();
            $table->foreignId('dispatch_assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dispatch_assigned_at')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('delivery_completed_at')->nullable();
            $table->timestamp('delivery_failed_at')->nullable();
            $table->text('delivery_failure_reason')->nullable();

            $table->json('snapshot')->nullable();
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Idempotent generation contract.
            $table->unique(['source_type', 'source_id', 'occurrence_key'], 'production_jobs_source_unique');
            $table->index(['status', 'required_ready_at'], 'production_jobs_status_due_index');
            $table->index(['source_type', 'fulfilment_date'], 'production_jobs_source_date_index');
            $table->index('dispatch_status', 'production_jobs_dispatch_index');
            $table->index(['organisation_id', 'status'], 'production_jobs_org_status_index');
        });

        Schema::create('production_job_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_job_id')->constrained('production_jobs')->cascadeOnDelete();
            $table->string('source_item_type', 40)->nullable();
            $table->unsignedBigInteger('source_item_id')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->string('item_name', 160);
            $table->string('meal_type', 60)->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->string('student_label', 120)->nullable();
            $table->string('meal_group_label', 120)->nullable();
            $table->string('dietary_profile', 40)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('packaging_required')->default(true);
            $table->timestamp('packaged_at')->nullable();
            $table->foreignId('packaged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('package_verified_at')->nullable();
            $table->foreignId('package_verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('label_code', 60)->nullable()->unique();
            $table->timestamp('label_issued_at')->nullable();
            $table->unsignedSmallInteger('label_issue_count')->default(0);
            $table->timestamps();

            $table->index(['production_job_id', 'position'], 'production_job_items_position_index');
        });

        Schema::create('production_job_dietary_warnings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_job_id')->constrained('production_jobs')->cascadeOnDelete();
            $table->foreignId('production_job_item_id')->nullable()->constrained('production_job_items')->cascadeOnDelete();
            $table->string('source_type', 20)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('subject_label', 160)->nullable();
            $table->string('restriction_type', 40)->nullable();
            $table->string('allergen', 120)->nullable();
            $table->string('severity', 30)->default('advisory');
            $table->text('ingredients_to_avoid')->nullable();
            $table->text('preparation_instructions')->nullable();
            $table->text('packaging_instructions')->nullable();
            $table->text('cross_contact_instructions')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('requires_review')->default(false);
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['production_job_id', 'severity'], 'production_warnings_job_severity_index');
        });

        Schema::create('production_job_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_job_id')->constrained('production_jobs')->cascadeOnDelete();
            $table->string('event_type', 40);
            $table->string('previous_status', 30)->nullable();
            $table->string('new_status', 30)->nullable();
            $table->string('actor_type', 20)->default('staff');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_label', 120)->nullable();
            $table->text('note')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['production_job_id', 'id'], 'production_job_events_job_index');
        });

        Schema::create('production_package_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_job_id')->constrained('production_jobs')->cascadeOnDelete();
            $table->foreignId('production_job_item_id')->nullable()->constrained('production_job_items')->cascadeOnDelete();
            $table->string('check_type', 40);
            $table->boolean('passed')->default(true);
            $table->text('note')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['production_job_id', 'check_type'], 'production_package_checks_job_type_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_package_checks');
        Schema::dropIfExists('production_job_events');
        Schema::dropIfExists('production_job_dietary_warnings');
        Schema::dropIfExists('production_job_items');
        Schema::dropIfExists('production_jobs');
    }
};
