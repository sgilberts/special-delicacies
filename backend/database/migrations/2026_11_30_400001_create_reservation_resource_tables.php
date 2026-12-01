<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 15 (P15.2) — bookable restaurant resources.
 *
 * Additive only: the existing `restaurant_tables` rows, QR codes and order
 * relationships are preserved. Tables gain a seating area, a display name and
 * a booking-eligibility flag; nothing is renamed or dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seating_areas', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120)->unique();
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('capacity')->default(0);
            $table->boolean('is_bookable')->default(true);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('display_order')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'is_bookable', 'display_order']);
        });

        Schema::table('restaurant_tables', function (Blueprint $table): void {
            $table->string('display_name', 120)->nullable()->after('table_number');
            $table->foreignId('seating_area_id')->nullable()->after('capacity')
                ->constrained('seating_areas')->nullOnDelete();
            $table->boolean('booking_eligible')->default(true)->after('is_active');
            $table->text('description')->nullable()->after('booking_eligible');
            $table->unsignedInteger('display_order')->default(0)->after('description');

            $table->index(['seating_area_id', 'booking_eligible'], 'restaurant_tables_area_bookable_index');
        });

        Schema::create('reservation_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 120);
            $table->text('description')->nullable();
            // per_guest: price is derived from the configured per-guest rate.
            // quote: price is set by authorized staff on the individual booking.
            $table->string('pricing_mode', 16)->default('quote');
            $table->decimal('price_per_guest', 12, 2)->nullable();
            // Category-level starting point for the deposit requirement. The
            // percentage actually applied is snapshotted on each reservation.
            $table->decimal('deposit_percentage', 5, 2)->default(0);
            $table->boolean('requires_approval')->default(false);
            $table->unsignedSmallInteger('hold_minutes')->nullable();
            $table->unsignedSmallInteger('buffer_minutes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('display_order')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'display_order']);
        });

        // A single row every availability-affecting write locks FOR UPDATE.
        // MySQL has no exclusion constraint for overlapping ranges, so the
        // booking transaction serialises writers here and re-checks conflicts
        // inside the same transaction (see ReservationService).
        Schema::create('reservation_locks', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 40)->unique();
            $table->timestamps();
        });

        DB::table('reservation_locks')->insert([
            'name' => 'reservations',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            // The composite index backs the seating_area foreign key, so the
            // key must go before the index.
            Schema::table('restaurant_tables', function (Blueprint $table): void {
                $table->dropForeign(['seating_area_id']);
                $table->dropIndex('restaurant_tables_area_bookable_index');
                $table->dropColumn(['seating_area_id', 'display_name', 'booking_eligible', 'description', 'display_order']);
            });
        } else {
            Schema::table('restaurant_tables', function (Blueprint $table): void {
                $table->dropIndex('restaurant_tables_area_bookable_index');
                $table->dropConstrainedForeignId('seating_area_id');
                $table->dropColumn(['display_name', 'booking_eligible', 'description', 'display_order']);
            });
        }

        Schema::dropIfExists('reservation_locks');
        Schema::dropIfExists('reservation_categories');
        Schema::dropIfExists('seating_areas');
    }
};
