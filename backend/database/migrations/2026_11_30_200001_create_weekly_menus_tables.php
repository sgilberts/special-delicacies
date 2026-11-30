<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 13 — corporate weekly menus.
 *
 * Additive only. A weekly menu is a publication wrapper around the existing
 * menu items: it snapshots the item name, description, image and the price that
 * applies for that week, so later restaurant menu edits never rewrite an
 * already-accepted weekly meal order. No existing menu table is altered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weekly_menus', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->string('title', 150);
            $table->date('week_start');
            $table->date('week_end');
            $table->string('status', 20)->default('draft');
            $table->string('visibility', 20)->default('all_corporate');
            $table->timestamp('order_cutoff_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'week_start'], 'weekly_menus_status_week_index');
            $table->index(['week_end', 'status'], 'weekly_menus_end_status_index');
        });

        Schema::create('weekly_menu_organisations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('weekly_menu_id')->constrained('weekly_menus')->cascadeOnDelete();
            $table->foreignId('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['weekly_menu_id', 'organisation_id'], 'weekly_menu_org_unique');
        });

        Schema::create('weekly_menu_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('weekly_menu_id')->constrained('weekly_menus')->cascadeOnDelete();
            $table->foreignId('menu_item_id')->nullable()->constrained('menu_items')->nullOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('menu_categories')->nullOnDelete();
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->string('image_path')->nullable();
            $table->decimal('unit_price', 10, 2);
            $table->boolean('is_enabled')->default(true);
            $table->json('available_days')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['weekly_menu_id', 'position'], 'weekly_menu_items_order_index');
            $table->index(['weekly_menu_id', 'is_enabled'], 'weekly_menu_items_enabled_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weekly_menu_items');
        Schema::dropIfExists('weekly_menu_organisations');
        Schema::dropIfExists('weekly_menus');
    }
};
