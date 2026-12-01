<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 24 — delivery fleet foundation.
 *
 * Additive only. A driver profile is an operational record attached to an
 * existing staff account: it never stores credentials and never replaces the
 * staff identity, role or permission model. Vehicles are optional operational
 * records — no inspection, insurance or licensing policy is encoded here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('reference', 40)->unique();
            $table->string('display_name');
            $table->string('contact_phone', 40)->nullable();
            // Account-style lifecycle, separate from day-to-day availability.
            $table->string('status', 20)->default('active');       // active|inactive|suspended|archived
            $table->string('availability', 20)->default('available'); // available|assigned|on_delivery|on_break|unavailable
            $table->text('notes')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'availability'], 'driver_profiles_status_availability_index');
        });

        Schema::create('delivery_vehicles', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->string('vehicle_type', 60);
            $table->string('registration_number', 40)->unique();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('operational_status', 20)->default('available'); // available|in_use|maintenance|retired
            $table->foreignId('assigned_driver_id')->nullable()->constrained('driver_profiles')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_vehicles');
        Schema::dropIfExists('driver_profiles');
    }
};
