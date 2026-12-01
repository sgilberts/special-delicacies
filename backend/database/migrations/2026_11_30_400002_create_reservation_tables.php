<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 15 (P15.3-P15.7) — reservations, resource allocations, status history,
 * deposit-change audit, and the link from the shared payment ledger.
 *
 * The payment ledger is NOT duplicated: `payment_transactions` gains an
 * optional reservation link and its order link becomes optional, so a
 * reservation deposit is a first-class transaction in the existing ledger.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservations', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->string('access_token_hash', 64)->nullable()->index();
            $table->foreignId('reservation_category_id')->constrained('reservation_categories')->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('organisation_id')->nullable()->constrained('organisations')->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('resource_mode', 16); // table | seating_area | venue
            $table->string('status', 24)->default('pending');
            $table->string('payment_status', 24)->default('not_required');
            $table->unsignedSmallInteger('party_size')->default(1);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('contact_name', 120);
            $table->string('contact_phone', 30);
            $table->string('contact_email', 255)->nullable();
            $table->text('special_requests')->nullable();
            $table->text('internal_notes')->nullable();
            $table->decimal('price_total', 12, 2)->default(0);
            $table->json('price_breakdown')->nullable();
            $table->char('currency', 3)->default('GHS');
            $table->decimal('deposit_percentage', 5, 2)->default(0);
            $table->decimal('deposit_required', 12, 2)->default(0);
            $table->decimal('amount_paid', 12, 2)->default(0);
            $table->timestamp('hold_expires_at')->nullable()->index();
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->foreignId('quotation_id')->nullable()->constrained('commercial_documents')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->timestamps();

            $table->index(['status', 'starts_at'], 'reservations_status_start_index');
            $table->index(['starts_at', 'ends_at'], 'reservations_period_index');
            $table->index(['customer_id', 'starts_at'], 'reservations_customer_index');
        });

        Schema::create('reservation_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('reservation_id')->constrained('reservations')->cascadeOnDelete();
            $table->string('resource_type', 16); // table | seating_area | venue
            $table->foreignId('restaurant_table_id')->nullable()->constrained('restaurant_tables')->restrictOnDelete();
            $table->foreignId('seating_area_id')->nullable()->constrained('seating_areas')->restrictOnDelete();
            // Buffered occupancy window: starts_at/ends_at already include the
            // configured setup and cleanup buffer, so overlap checks are exact.
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->unsignedSmallInteger('buffer_before_minutes')->default(0);
            $table->unsignedSmallInteger('buffer_after_minutes')->default(0);
            $table->timestamps();

            $table->index(['resource_type', 'starts_at', 'ends_at'], 'reservation_allocations_resource_period');
            $table->index(['restaurant_table_id', 'starts_at', 'ends_at'], 'reservation_allocations_table_period');
            $table->index(['seating_area_id', 'starts_at', 'ends_at'], 'reservation_allocations_area_period');
        });

        Schema::create('reservation_status_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('reservation_id')->constrained('reservations')->cascadeOnDelete();
            $table->string('event_type', 40);
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24)->nullable();
            $table->string('actor_type', 16); // customer | staff | system
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['reservation_id', 'created_at'], 'reservation_events_reservation_index');
        });

        Schema::create('reservation_deposit_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('reservation_id')->constrained('reservations')->cascadeOnDelete();
            $table->decimal('old_percentage', 5, 2);
            $table->decimal('new_percentage', 5, 2);
            $table->decimal('old_price_total', 12, 2);
            $table->decimal('new_price_total', 12, 2);
            $table->decimal('old_deposit_required', 12, 2);
            $table->decimal('new_deposit_required', 12, 2);
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['reservation_id', 'created_at'], 'reservation_deposit_changes_index');
        });

        Schema::table('payment_transactions', function (Blueprint $table): void {
            $table->foreignId('order_id')->nullable()->change();
            $table->foreignId('reservation_id')->nullable()->after('order_id')
                ->constrained('reservations')->nullOnDelete();
            $table->index(['reservation_id', 'status'], 'payment_transactions_reservation_status_index');
        });

        // MySQL 8.4 refuses a CHECK constraint over columns that carry a
        // referential action, so "exactly one subject" is enforced by the
        // services that write the ledger rather than by a database constraint.
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            // MySQL will not drop an index the foreign key still needs.
            Schema::table('payment_transactions', function (Blueprint $table): void {
                $table->dropForeign(['reservation_id']);
                $table->dropIndex('payment_transactions_reservation_status_index');
                $table->dropColumn('reservation_id');
            });
        } else {
            Schema::table('payment_transactions', function (Blueprint $table): void {
                $table->dropIndex('payment_transactions_reservation_status_index');
                $table->dropConstrainedForeignId('reservation_id');
            });
        }

        Schema::dropIfExists('reservation_deposit_changes');
        Schema::dropIfExists('reservation_status_events');
        Schema::dropIfExists('reservation_allocations');
        Schema::dropIfExists('reservations');
    }
};
