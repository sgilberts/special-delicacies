<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 28 — customer-facing seating-area imagery.
 *
 * Additive only: the seating-area record, its tables and every historical
 * reservation allocation are untouched. Images are stored on the existing
 * public media disk (the same disk the gallery and logo already use) and only
 * the relative path is persisted; no binary ever lands in a database column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seating_areas', function (Blueprint $table): void {
            $table->string('image_path', 255)->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('seating_areas', function (Blueprint $table): void {
            $table->dropColumn('image_path');
        });
    }
};
