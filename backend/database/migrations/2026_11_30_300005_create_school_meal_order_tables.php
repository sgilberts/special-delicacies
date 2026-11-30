<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 14 (P14.5) — school weekly meal orders.
 *
 * The school order is the school-scoped intake, approval and allocation record.
 * It never becomes a second order engine: an approved record creates an
 * ordinary `orders` row, and quotations, invoices, payments and credit stay in
 * the existing commercial-document and payment-allocation architecture.
 *
 * - `school_meal_order_days` is the delivery-occurrence record (one row per
 *   actual delivery, priced by the existing delivery zone fee).
 * - `school_meal_order_items` carries the meal line, its class/group or
 *   individual allocation and its frozen price snapshot.
 * - `school_meal_order_item_dietary_instructions` freezes the dietary and
 *   preparation instructions that applied at submission. A later edit to a
 *   student's record can never rewrite an already-submitted order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_meal_orders', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete();
            $table->foreignId('weekly_menu_id')->constrained('weekly_menus')->restrictOnDelete();
            $table->foreignId('submitted_by_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('approved_by_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('rejected_by_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('status', 30)->default('pending_approval');
            $table->boolean('approval_required')->default(false);
            $table->string('contact_name', 120);
            $table->string('contact_phone', 30);
            $table->string('contact_email', 180)->nullable();
            $table->text('notes')->nullable();
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('delivery_fee', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->string('currency', 3)->default('GHS');
            $table->foreignId('assigned_staff_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('idempotency_key', 80)->nullable()->unique();
            $table->text('rejection_reason')->nullable();
            $table->text('internal_notes')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('order_created_at')->nullable();
            $table->timestamps();

            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->unsignedBigInteger('quotation_id')->nullable()->index();
            $table->unsignedBigInteger('invoice_id')->nullable()->index();

            $table->index(['organisation_id', 'status'], 'school_orders_org_status_index');
            $table->index(['status', 'created_at'], 'school_orders_status_created_index');
            $table->index(['weekly_menu_id', 'status'], 'school_orders_menu_status_index');
        });

        Schema::create('school_meal_order_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_meal_order_id')->constrained('school_meal_orders')->cascadeOnDelete();
            $table->date('service_date');
            $table->string('fulfilment_method', 20)->default('collection');
            $table->foreignId('school_delivery_location_id')->nullable()->constrained('school_delivery_locations')->restrictOnDelete();
            $table->foreignId('delivery_zone_id')->nullable()->constrained('delivery_zones')->restrictOnDelete();
            $table->text('delivery_address')->nullable();
            $table->decimal('delivery_fee', 10, 2)->default(0);
            $table->text('delivery_instructions')->nullable();
            $table->string('status', 30)->default('scheduled');
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->string('occurrence_key', 40);
            $table->timestamps();

            $table->unique(['school_meal_order_id', 'occurrence_key'], 'school_order_day_occurrence_unique');
            $table->index(['service_date', 'status'], 'school_order_days_date_status_index');
        });

        Schema::create('school_meal_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_meal_order_day_id')->constrained('school_meal_order_days')->cascadeOnDelete();
            $table->foreignId('weekly_menu_item_id')->nullable()->constrained('weekly_menu_items')->nullOnDelete();
            $table->foreignId('menu_item_id')->nullable()->constrained('menu_items')->nullOnDelete();
            $table->foreignId('meal_group_id')->nullable()->constrained('school_meal_groups')->nullOnDelete();
            $table->foreignId('student_id')->nullable()->constrained('school_students')->nullOnDelete();
            $table->string('item_name', 150);
            $table->string('meal_type', 60)->nullable();
            $table->decimal('unit_price', 10, 2);
            $table->unsignedInteger('quantity');
            $table->decimal('line_total', 12, 2);
            $table->string('dietary_profile', 30)->default('standard');
            $table->text('notes')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['school_meal_order_day_id', 'position'], 'school_order_items_order_index');
            $table->index(['meal_group_id'], 'school_order_items_group_index');
            $table->index(['student_id'], 'school_order_items_student_index');
        });

        Schema::create('school_meal_order_item_dietary_instructions', function (Blueprint $table) {
            $table->id();
            // Explicit short constraint names: MySQL limits identifiers to 64
            // characters and the generated names for this table would exceed it.
            $table->unsignedBigInteger('school_meal_order_item_id');
            $table->string('source_type', 20)->default('school');
            $table->unsignedBigInteger('source_id')->nullable();
            $table->foreignId('student_id')->nullable()->constrained('school_students', indexName: 'school_dietary_student_index')->nullOnDelete();
            $table->string('subject_label', 120)->nullable();
            $table->string('restriction_type', 30)->nullable();
            $table->string('allergen', 60)->nullable();
            $table->string('severity', 20)->default('advisory');
            $table->text('ingredients_to_avoid')->nullable();
            $table->text('preparation_instructions')->nullable();
            $table->text('packaging_instructions')->nullable();
            $table->text('cross_contact_instructions')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->foreign('school_meal_order_item_id', 'school_dietary_item_fk')
                ->references('id')->on('school_meal_order_items')->cascadeOnDelete();
            $table->index(['school_meal_order_item_id', 'severity'], 'school_order_dietary_item_severity_index');
            $table->index(['severity'], 'school_order_dietary_severity_index');
        });

        Schema::create('school_meal_order_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_meal_order_id')->constrained('school_meal_orders')->cascadeOnDelete();
            $table->string('actor_type', 20)->default('system');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('action', 60);
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['school_meal_order_id', 'created_at'], 'school_order_events_order_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_meal_order_events');
        Schema::dropIfExists('school_meal_order_item_dietary_instructions');
        Schema::dropIfExists('school_meal_order_items');
        Schema::dropIfExists('school_meal_order_days');
        Schema::dropIfExists('school_meal_orders');
    }
};
