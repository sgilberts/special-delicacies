<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 22 (P22.2/P22.3) — recipes, immutable versions, ingredients and steps.
 *
 * Additive only: no Phase 21 table, column or record is altered. Recipes are
 * global restaurant recipes (R1). Versions are numbered and immutable once
 * approved (R4); `recipes.current_version_id` is deliberately not a foreign key
 * so the recipes ↔ versions cycle does not block creation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recipe_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 140)->unique();
            $table->string('description', 500)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('recipes', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('recipe_category_id')->constrained('recipe_categories')->restrictOnDelete();
            $table->foreignId('menu_item_id')->nullable()->constrained('menu_items')->nullOnDelete();
            $table->string('name', 160);
            $table->text('description')->nullable();
            // R1: a future per-location override layer is additive, never a rewrite.
            $table->string('scope', 20)->default('global');
            // R2: lifecycle of the newest version. "Active" is derived from the
            // approved current version and the menu-item link.
            $table->string('status', 20)->default('draft');
            // R4: the approved version that is operationally current. No foreign
            // key: recipes and recipe_versions reference each other.
            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->string('archive_reason', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['status', 'name'], 'recipes_status_name');
            $table->index('menu_item_id', 'recipes_menu_item');
        });

        Schema::create('recipe_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recipe_id')->constrained('recipes')->restrictOnDelete();
            $table->unsignedInteger('version_number');
            $table->string('status', 20)->default('draft');
            // R5: the quantity and unit the ingredient list produces. Required at
            // submission, not at draft creation.
            $table->decimal('yield_quantity', 18, 3)->nullable();
            $table->foreignId('yield_unit_id')->nullable()->constrained('stock_units')->restrictOnDelete();
            $table->unsignedInteger('portion_count')->nullable();
            $table->unsignedInteger('preparation_minutes')->nullable();
            $table->unsignedInteger('cooking_minutes')->nullable();
            $table->text('notes')->nullable();
            // R15: controlled vocabulary plus an explicit verification state.
            $table->json('contains_allergens')->nullable();
            $table->boolean('allergens_verified')->default(false);
            $table->json('dietary_tags')->nullable();
            $table->string('vegetarian_status', 20)->default('unknown');
            $table->string('vegan_status', 20)->default('unknown');
            $table->text('handling_notes')->nullable();
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->timestamps();
            $table->unique(['recipe_id', 'version_number'], 'recipe_versions_number_unique');
            $table->index(['status', 'created_at'], 'recipe_versions_status_time');
        });

        Schema::create('recipe_ingredients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recipe_version_id')->constrained('recipe_versions')->cascadeOnDelete();
            $table->foreignId('stock_item_id')->constrained('stock_items')->restrictOnDelete();
            // R6: the entered quantity and unit, plus the base quantity computed
            // once at save time so a later factor edit cannot restate history.
            $table->decimal('quantity', 18, 3);
            $table->foreignId('unit_id')->constrained('stock_units')->restrictOnDelete();
            $table->decimal('base_quantity', 18, 3);
            $table->string('preparation_note', 500)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['recipe_version_id', 'stock_item_id'], 'recipe_ingredients_item_unique');
            $table->index('stock_item_id', 'recipe_ingredients_stock_item');
        });

        Schema::create('recipe_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recipe_version_id')->constrained('recipe_versions')->cascadeOnDelete();
            $table->unsignedInteger('step_number');
            $table->text('instruction');
            $table->timestamps();
            $table->unique(['recipe_version_id', 'step_number'], 'recipe_steps_number_unique');
        });

        Schema::create('recipe_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recipe_version_id')->constrained('recipe_versions')->cascadeOnDelete();
            $table->string('action', 20);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('reason', 500)->nullable();
            $table->timestamps();
            $table->index(['recipe_version_id', 'created_at'], 'recipe_approvals_version_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recipe_steps');
        Schema::dropIfExists('recipe_ingredients');
        Schema::dropIfExists('recipe_approvals');
        Schema::dropIfExists('recipe_versions');
        Schema::dropIfExists('recipes');
        Schema::dropIfExists('recipe_categories');
    }
};
