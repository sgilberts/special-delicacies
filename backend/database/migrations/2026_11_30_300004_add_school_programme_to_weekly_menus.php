<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 14 (P14.4) — school programme on the existing weekly-menu tables.
 *
 * Additive only, no parallel menu system:
 *
 * - `weekly_menus.programme` distinguishes corporate menus from school menus.
 *   It defaults to `corporate`, so every existing row keeps its current meaning
 *   and every existing corporate query keeps working.
 * - `service_dates` holds the explicit list of dates the menu is served on,
 *   derived from the week but stored so a mid-week menu is representable.
 * - `publication_notes` is staff-facing publication information for schools.
 * - `weekly_menu_items` gains the ingredient, capacity and dietary-tag fields a
 *   school needs to browse and a kitchen needs to pre-plan. The price snapshot
 *   behaviour of Phase 13 is unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('weekly_menus', function (Blueprint $table) {
            $table->string('programme', 20)->default('corporate')->after('title');
            $table->json('service_dates')->nullable()->after('week_end');
            $table->text('publication_notes')->nullable()->after('notes');

            $table->index(['programme', 'status', 'week_start'], 'weekly_menus_programme_status_index');
        });

        Schema::table('weekly_menu_items', function (Blueprint $table) {
            $table->text('ingredients')->nullable()->after('description');
            $table->unsignedInteger('capacity')->nullable()->after('is_enabled');
            $table->json('dietary_tags')->nullable()->after('capacity');
        });
    }

    public function down(): void
    {
        Schema::table('weekly_menu_items', function (Blueprint $table) {
            $table->dropColumn(['ingredients', 'capacity', 'dietary_tags']);
        });

        Schema::table('weekly_menus', function (Blueprint $table) {
            $table->dropIndex('weekly_menus_programme_status_index');
            $table->dropColumn(['programme', 'service_dates', 'publication_notes']);
        });
    }
};
