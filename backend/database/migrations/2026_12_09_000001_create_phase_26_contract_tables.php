<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 26 — contracts, recurring meal plans and service occurrences.
 *
 * Purely additive. A contract is the formal agreement with an existing
 * organisation; a recurring plan is a scheduled meal commitment inside that
 * contract; an occurrence is one planned service event that can be converted
 * into an ordinary `orders` row.
 *
 * Nothing here replaces the order engine, the kitchen production pipeline or
 * the commercial-document / payment-allocation architecture. Occurrences link
 * to those records; they never duplicate them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_contracts', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->string('title', 160);
            $table->string('contract_type', 20)->default('corporate');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete();
            $table->foreignId('renewed_from_contract_id')->nullable()->constrained('service_contracts')->nullOnDelete();
            $table->string('status', 20)->default('draft');
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->string('billing_frequency', 20)->default('monthly');
            $table->string('price_basis', 20)->default('per_meal');
            $table->char('currency', 3)->default('GHS');
            $table->decimal('contract_value', 14, 2)->nullable();
            $table->unsignedSmallInteger('payment_terms_days')->nullable();
            $table->text('payment_terms')->nullable();
            $table->text('description')->nullable();
            $table->text('service_scope')->nullable();
            $table->text('dietary_requirements')->nullable();
            $table->text('service_level_commitments')->nullable();
            $table->boolean('auto_renew')->default(false);
            $table->unsignedSmallInteger('renewal_notice_days')->nullable();
            $table->string('primary_contact_name', 120);
            $table->string('primary_contact_phone', 30);
            $table->string('primary_contact_email', 180)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->text('suspension_reason')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->timestamp('terminated_at')->nullable();
            $table->text('termination_reason')->nullable();
            $table->timestamps();

            $table->index(['organisation_id', 'status'], 'service_contracts_org_status');
            $table->index(['status', 'start_date'], 'service_contracts_status_start');
            $table->index(['contract_type', 'status'], 'service_contracts_type_status');
        });

        Schema::create('service_contract_locations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('service_contract_id')->constrained('service_contracts')->cascadeOnDelete();
            $table->string('label', 120);
            $table->text('address')->nullable();
            $table->string('contact_name', 120)->nullable();
            $table->string('contact_phone', 30)->nullable();
            $table->foreignId('delivery_zone_id')->nullable()->constrained('delivery_zones')->nullOnDelete();
            // A school delivery point from Phase 14, reused rather than duplicated.
            $table->foreignId('school_delivery_location_id')->nullable()->constrained('school_delivery_locations')->nullOnDelete();
            $table->boolean('is_primary')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['service_contract_id', 'label'], 'service_contract_locations_label_unique');
        });

        Schema::create('service_contract_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('service_contract_id')->constrained('service_contracts')->cascadeOnDelete();
            $table->string('actor_type', 20)->default('staff');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('action', 60);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->json('metadata')->nullable();
            $table->string('reason', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['service_contract_id', 'created_at'], 'service_contract_events_order');
        });

        Schema::create('service_contract_amendments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('service_contract_id')->constrained('service_contracts')->cascadeOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->string('status', 20)->default('proposed');
            $table->string('summary', 255);
            $table->json('changes');
            $table->date('effective_date');
            $table->foreignId('proposed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('proposed_at');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestamps();

            $table->unique(['service_contract_id', 'version'], 'service_contract_amendments_version_unique');
        });

        Schema::create('recurring_service_plans', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('service_contract_id')->constrained('service_contracts')->restrictOnDelete();
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete();
            $table->foreignId('service_contract_location_id')->nullable()->constrained('service_contract_locations')->nullOnDelete();
            $table->string('name', 160);
            $table->string('meal_type', 20)->default('lunch');
            $table->foreignId('menu_item_id')->nullable()->constrained('menu_items')->nullOnDelete();
            $table->string('menu_name', 160);
            $table->text('dietary_notes')->nullable();
            $table->decimal('unit_price', 10, 2);
            $table->unsignedInteger('default_quantity');
            $table->unsignedInteger('min_quantity')->nullable();
            $table->unsignedInteger('max_quantity')->nullable();
            $table->string('frequency', 20)->default('weekly');
            $table->json('service_days')->nullable();
            $table->json('excluded_dates')->nullable();
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->unsignedSmallInteger('confirmation_cutoff_hours')->default(48);
            $table->string('billing_frequency', 20)->nullable();
            $table->string('status', 20)->default('draft');
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('paused_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('terminated_at')->nullable();
            $table->text('termination_reason')->nullable();
            $table->timestamps();

            $table->index(['service_contract_id', 'status'], 'recurring_plans_contract_status');
            $table->index(['organisation_id', 'status'], 'recurring_plans_org_status');
        });

        Schema::create('recurring_service_plan_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('recurring_service_plan_id')->constrained('recurring_service_plans')->cascadeOnDelete();
            $table->string('actor_type', 20)->default('staff');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('action', 60);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->json('metadata')->nullable();
            $table->string('reason', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['recurring_service_plan_id', 'created_at'], 'recurring_plan_events_order');
        });

        Schema::create('recurring_service_occurrences', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 40)->unique();
            // Stable identity for idempotent generation: plan + date + location + meal.
            $table->string('occurrence_key', 150)->unique();
            $table->foreignId('service_contract_id')->constrained('service_contracts')->restrictOnDelete();
            $table->foreignId('recurring_service_plan_id')->constrained('recurring_service_plans')->restrictOnDelete();
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete();
            // Explicit short constraint name: MySQL limits identifiers to 64 characters.
            $table->unsignedBigInteger('service_contract_location_id')->nullable();
            $table->foreign('service_contract_location_id', 'occ_location_fk')
                ->references('id')->on('service_contract_locations')->nullOnDelete();
            $table->date('service_date');
            $table->string('meal_type', 20);
            $table->foreignId('menu_item_id')->nullable()->constrained('menu_items')->nullOnDelete();
            $table->string('menu_name', 160);
            $table->unsignedInteger('planned_quantity');
            $table->unsignedInteger('requested_quantity')->nullable();
            $table->unsignedInteger('confirmed_quantity')->nullable();
            $table->json('dietary_breakdown')->nullable();
            $table->decimal('unit_price', 10, 2);
            $table->unsignedInteger('price_version')->default(1);
            $table->char('currency', 3)->default('GHS');
            $table->string('confirmation_status', 20)->default('pending');
            $table->timestamp('confirmation_deadline')->nullable();
            $table->string('operational_status', 20)->default('scheduled');
            $table->foreignId('confirmed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->timestamp('order_generated_at')->nullable();
            $table->foreignId('production_job_id')->nullable()->constrained('production_jobs')->nullOnDelete();
            $table->foreignId('commercial_document_id')->nullable()->constrained('commercial_documents')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->text('exception_note')->nullable();
            $table->timestamps();

            $table->index(['service_date', 'operational_status'], 'recurring_occurrences_date_status');
            $table->index(['service_contract_id', 'service_date'], 'recurring_occurrences_contract_date');
            $table->index(['recurring_service_plan_id', 'service_date'], 'recurring_occurrences_plan_date');
            $table->index(['organisation_id', 'service_date'], 'recurring_occurrences_org_date');
        });

        Schema::create('recurring_service_occurrence_events', function (Blueprint $table): void {
            $table->id();
            // Explicit short constraint name: the generated name would exceed
            // MySQL's 64-character identifier limit.
            $table->unsignedBigInteger('recurring_service_occurrence_id');
            $table->foreign('recurring_service_occurrence_id', 'occ_event_occurrence_fk')
                ->references('id')->on('recurring_service_occurrences')->cascadeOnDelete();
            $table->string('actor_type', 20)->default('system');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('action', 60);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->json('metadata')->nullable();
            $table->string('reason', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['recurring_service_occurrence_id', 'created_at'], 'recurring_occurrence_events_order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recurring_service_occurrence_events');
        Schema::dropIfExists('recurring_service_occurrences');
        Schema::dropIfExists('recurring_service_plan_events');
        Schema::dropIfExists('recurring_service_plans');
        Schema::dropIfExists('service_contract_amendments');
        Schema::dropIfExists('service_contract_events');
        Schema::dropIfExists('service_contract_locations');
        Schema::dropIfExists('service_contracts');
    }
};
