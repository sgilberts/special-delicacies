<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 23 (P23.3) — configurable kitchen preparation stations.
 *
 * Additive only. A station is an operational grouping the restaurant configures
 * itself; no station is seeded and no menu category is assumed to be a station.
 * The Phase 17 `production_jobs.kitchen_station` label stays authoritative for
 * existing records; `kitchen_station_id` links a job to a configured station when
 * one is assigned.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kitchen_stations', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('code', 40)->unique();
            $table->string('description', 255)->nullable();
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('kitchen_station_menu_category', function (Blueprint $table) {
            $table->foreignId('kitchen_station_id')->constrained('kitchen_stations')->cascadeOnDelete();
            $table->foreignId('menu_category_id')->constrained('menu_categories')->cascadeOnDelete();
            $table->primary(['kitchen_station_id', 'menu_category_id']);
        });

        Schema::create('kitchen_station_user', function (Blueprint $table) {
            $table->foreignId('kitchen_station_id')->constrained('kitchen_stations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->primary(['kitchen_station_id', 'user_id']);
        });

        // Link a production job to a configured station. No foreign key is added
        // so the column can be introduced on both MySQL and the SQLite test
        // database; the service validates the station before writing.
        Schema::table('production_jobs', function (Blueprint $table) {
            $table->unsignedBigInteger('kitchen_station_id')->nullable()->after('kitchen_station');
            $table->index(['kitchen_station_id', 'status'], 'production_jobs_station_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('production_jobs', function (Blueprint $table) {
            $table->dropIndex('production_jobs_station_status_index');
            $table->dropColumn('kitchen_station_id');
        });

        Schema::dropIfExists('kitchen_station_user');
        Schema::dropIfExists('kitchen_station_menu_category');
        Schema::dropIfExists('kitchen_stations');
    }
};
