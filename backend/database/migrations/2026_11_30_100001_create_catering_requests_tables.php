<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 12 — event catering and one-off bulk order requests.
 *
 * Additive only. Requests are the intake record for a one-off catering or bulk
 * order; they link (later) to the existing commercial document, invoice and
 * order architecture. No existing table is altered here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catering_requests', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->string('access_token_hash', 64)->nullable();
            $table->string('request_type', 20)->default('event');
            $table->string('status', 40)->default('received');
            $table->foreignId('customer_id')->nullable()->constrained('customers')->restrictOnDelete();
            $table->foreignId('organisation_id')->nullable()->constrained('organisations')->restrictOnDelete();
            $table->foreignId('submitted_by_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('event_name', 150)->nullable();
            $table->string('event_type', 60)->nullable();
            $table->date('event_date')->nullable();
            $table->string('service_time', 10)->nullable();
            $table->unsignedInteger('guest_count')->nullable();
            $table->string('venue_name', 150)->nullable();
            $table->text('venue_address')->nullable();
            $table->string('area', 120)->nullable();
            $table->string('fulfilment_method', 20)->default('delivery');
            $table->foreignId('delivery_zone_id')->nullable()->constrained('delivery_zones')->restrictOnDelete();
            $table->string('contact_name', 120);
            $table->string('contact_phone', 30);
            $table->string('contact_email', 180);
            $table->text('additional_info')->nullable();
            $table->text('special_instructions')->nullable();
            $table->text('internal_notes')->nullable();
            $table->foreignId('assigned_staff_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('clarification_message')->nullable();
            $table->text('decline_reason')->nullable();
            $table->string('idempotency_key', 80)->nullable()->unique();
            // Document/order links are constrained in the follow-up migration so
            // the circular references are created only once both tables exist.
            $table->unsignedBigInteger('quotation_id')->nullable()->index();
            $table->unsignedBigInteger('invoice_id')->nullable()->index();
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('quoted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'event_date'], 'catering_requests_status_event_index');
            $table->index(['customer_id', 'status'], 'catering_requests_customer_index');
            $table->index(['organisation_id', 'status'], 'catering_requests_org_index');
            $table->index(['event_date', 'status'], 'catering_requests_event_index');
        });

        Schema::create('catering_request_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catering_request_id')->constrained('catering_requests')->cascadeOnDelete();
            $table->foreignId('menu_item_id')->nullable()->constrained('menu_items')->nullOnDelete();
            $table->string('description', 255);
            $table->decimal('unit_price', 14, 2)->default(0);
            $table->decimal('quantity', 12, 3);
            $table->text('notes')->nullable();
            $table->text('special_instructions')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['catering_request_id', 'position'], 'catering_request_items_order_index');
        });

        Schema::create('catering_request_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catering_request_id')->constrained('catering_requests')->cascadeOnDelete();
            $table->string('actor_type', 20)->default('system');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('action', 60);
            $table->string('from_status', 40)->nullable();
            $table->string('to_status', 40)->nullable();
            $table->json('metadata')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['catering_request_id', 'created_at'], 'catering_request_events_order_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catering_request_events');
        Schema::dropIfExists('catering_request_items');
        Schema::dropIfExists('catering_requests');
    }
};
