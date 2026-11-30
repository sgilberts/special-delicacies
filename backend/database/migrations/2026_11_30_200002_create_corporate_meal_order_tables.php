<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 13 — corporate weekly meal orders.
 *
 * The corporate meal order is the organisation-scoped intake and approval
 * record. It never replaces the order engine: an approved record creates an
 * ordinary `orders` row, and quotations, invoices and payments stay in the
 * existing commercial-document and payment-allocation architecture.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('corporate_meal_orders', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete();
            $table->foreignId('weekly_menu_id')->constrained('weekly_menus')->restrictOnDelete();
            $table->foreignId('submitted_by_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('approved_by_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('rejected_by_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('status', 30)->default('pending_approval');
            $table->boolean('approval_required')->default(false);
            $table->string('fulfilment_method', 20)->default('collection');
            $table->foreignId('delivery_zone_id')->nullable()->constrained('delivery_zones')->restrictOnDelete();
            $table->text('delivery_address')->nullable();
            $table->string('contact_name', 120);
            $table->string('contact_phone', 30);
            $table->string('contact_email', 180)->nullable();
            $table->text('notes')->nullable();
            $table->text('internal_notes')->nullable();
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('delivery_fee', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->string('currency', 3)->default('GHS');
            $table->foreignId('assigned_staff_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('idempotency_key', 80)->nullable()->unique();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('order_created_at')->nullable();
            $table->timestamps();

            // Order/document links are constrained after both sides exist.
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->unsignedBigInteger('quotation_id')->nullable()->index();
            $table->unsignedBigInteger('invoice_id')->nullable()->index();

            $table->index(['organisation_id', 'status'], 'corporate_orders_org_status_index');
            $table->index(['status', 'created_at'], 'corporate_orders_status_created_index');
            $table->index(['weekly_menu_id', 'status'], 'corporate_orders_menu_status_index');
        });

        Schema::create('corporate_meal_order_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('corporate_meal_order_id')->constrained('corporate_meal_orders')->cascadeOnDelete();
            $table->date('service_date');
            $table->string('fulfilment_method', 20)->default('collection');
            $table->foreignId('delivery_zone_id')->nullable()->constrained('delivery_zones')->restrictOnDelete();
            $table->text('delivery_address')->nullable();
            $table->decimal('delivery_fee', 10, 2)->default(0);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['corporate_meal_order_id', 'service_date'], 'corporate_order_day_unique');
        });

        Schema::create('corporate_meal_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('corporate_meal_order_day_id')->constrained('corporate_meal_order_days')->cascadeOnDelete();
            $table->foreignId('weekly_menu_item_id')->nullable()->constrained('weekly_menu_items')->nullOnDelete();
            $table->foreignId('menu_item_id')->nullable()->constrained('menu_items')->nullOnDelete();
            $table->string('item_name', 150);
            $table->decimal('unit_price', 10, 2);
            $table->unsignedInteger('quantity');
            $table->decimal('line_total', 12, 2);
            $table->string('recipient_name', 120)->nullable();
            $table->string('recipient_phone', 30)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['corporate_meal_order_day_id', 'position'], 'corporate_order_items_order_index');
        });

        Schema::create('corporate_meal_order_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('corporate_meal_order_id')->constrained('corporate_meal_orders')->cascadeOnDelete();
            $table->string('actor_type', 20)->default('system');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('action', 60);
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['corporate_meal_order_id', 'created_at'], 'corporate_order_events_order_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('corporate_meal_order_events');
        Schema::dropIfExists('corporate_meal_order_items');
        Schema::dropIfExists('corporate_meal_order_days');
        Schema::dropIfExists('corporate_meal_orders');
    }
};
