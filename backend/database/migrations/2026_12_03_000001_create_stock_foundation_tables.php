<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 21 (P21.1) — inventory foundation.
 *
 * Additive only. Units, categories, locations, stock items and the
 * item/location configuration that decides where an item may be held.
 *
 * S3 (owner approved): the nine units are seeded with their physical dimension.
 * S4 (owner approved): only same-dimension global conversions exist (kg↔g,
 * L↔ml). A package unit carries no global factor because pack, carton and bag
 * sizes are item-specific; cross-dimensional conversions must be configured per
 * item.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_units', function (Blueprint $table) {
            $table->id();
            $table->string('code', 16)->unique();
            $table->string('name', 60);
            $table->string('dimension', 20); // mass | volume | count | package
            // Quantity of the dimension's base unit held by one of this unit.
            // Null for package units: their size is item-specific (S3/S4).
            $table->decimal('factor_to_base', 18, 6)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['dimension', 'is_active'], 'stock_units_dimension_active');
        });

        Schema::create('stock_categories', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 60)->unique();
            $table->string('name', 80);
            $table->string('description', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['is_active', 'sort_order'], 'stock_categories_active_order');
        });

        Schema::create('stock_locations', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->string('description', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['is_active'], 'stock_locations_active');
        });

        Schema::create('stock_items', function (Blueprint $table) {
            $table->id();
            $table->string('sku', 60)->unique();
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->foreignId('stock_category_id')->constrained('stock_categories')->restrictOnDelete();
            $table->foreignId('base_unit_id')->constrained('stock_units')->restrictOnDelete();
            // S10 (owner approved): batch/expiry tracking is item level and is
            // only switched on where the ingredient needs it.
            $table->boolean('tracks_batches')->default(false);
            $table->boolean('tracks_expiry')->default(false);
            // S11 (owner approved): item-level minimum stock threshold. A
            // location-specific override lives on stock_item_location.
            $table->decimal('minimum_stock_quantity', 18, 3)->nullable();
            // Informational only until Phase 22 defines an approved recipe
            // relationship; never used to deduct stock.
            $table->foreignId('menu_item_id')->nullable()->constrained('menu_items')->nullOnDelete();
            $table->string('notes', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['stock_category_id', 'is_active'], 'stock_items_category_active');
            $table->index(['is_active', 'name'], 'stock_items_name');
        });

        Schema::create('stock_unit_conversions', function (Blueprint $table) {
            $table->id();
            // Null item_id means a global conversion between two units of the
            // same physical dimension.
            $table->foreignId('stock_item_id')->nullable()->constrained('stock_items')->cascadeOnDelete();
            $table->foreignId('from_unit_id')->constrained('stock_units')->restrictOnDelete();
            $table->foreignId('to_unit_id')->constrained('stock_units')->restrictOnDelete();
            $table->decimal('factor', 18, 6);
            $table->timestamps();
            $table->unique(['stock_item_id', 'from_unit_id', 'to_unit_id'], 'stock_unit_conversion_unique');
            $table->index(['from_unit_id', 'to_unit_id'], 'stock_unit_conversion_lookup');
        });

        Schema::create('stock_item_location', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_item_id')->constrained('stock_items')->cascadeOnDelete();
            $table->foreignId('stock_location_id')->constrained('stock_locations')->cascadeOnDelete();
            $table->decimal('minimum_stock_quantity', 18, 3)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['stock_item_id', 'stock_location_id'], 'stock_item_location_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_item_location');
        Schema::dropIfExists('stock_unit_conversions');
        Schema::dropIfExists('stock_items');
        Schema::dropIfExists('stock_locations');
        Schema::dropIfExists('stock_categories');
        Schema::dropIfExists('stock_units');
    }
};
