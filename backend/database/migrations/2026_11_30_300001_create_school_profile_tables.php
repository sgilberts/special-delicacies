<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 14 (P14.2) — school account foundation.
 *
 * A school is an ordinary `organisations` row with `type = 'school'`. These two
 * tables carry only the data that is school-specific, so no existing column is
 * altered and corporate organisations are unaffected:
 *
 * - `school_profiles` is a 1:1 operational profile for a school organisation.
 * - `school_delivery_locations` holds the school's delivery points. A school
 *   routinely has more than one (junior block, senior block, annex), so the
 *   location is a first-class record rather than a field on the profile.
 *
 * Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->unique()->constrained('organisations')->cascadeOnDelete();
            $table->string('registration_reference', 120)->nullable();
            $table->unsignedInteger('student_population')->nullable();
            $table->string('meal_coordinator_name', 120)->nullable();
            $table->string('meal_coordinator_email', 180)->nullable();
            $table->string('meal_coordinator_phone', 30)->nullable();
            $table->text('meal_service_notes')->nullable();
            $table->text('packaging_instructions')->nullable();
            $table->json('operational_preferences')->nullable();
            $table->timestamps();
        });

        Schema::create('school_delivery_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->string('label', 120);
            $table->string('contact_name', 120)->nullable();
            $table->string('contact_phone', 30)->nullable();
            $table->string('address_line', 500);
            $table->string('area', 120)->nullable();
            $table->string('city', 120);
            $table->string('region', 120)->nullable();
            $table->foreignId('delivery_zone_id')->nullable()->constrained('delivery_zones')->restrictOnDelete();
            $table->text('delivery_instructions')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['organisation_id', 'is_active'], 'school_locations_org_active_index');
            $table->index(['organisation_id', 'is_default'], 'school_locations_org_default_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_delivery_locations');
        Schema::dropIfExists('school_profiles');
    }
};
