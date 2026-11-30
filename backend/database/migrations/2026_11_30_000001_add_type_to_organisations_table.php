<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Organisation classification for the corporate and school meal workstreams.
     *
     * Nullable on purpose: organisations created before Phase 11B.5 stay
     * unclassified rather than being silently relabelled corporate or school.
     * No existing row is written by this migration.
     */
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            $table->string('type', 20)->nullable()->after('name')->index();
        });
    }

    public function down(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            $table->dropIndex(['type']);
            $table->dropColumn('type');
        });
    }
};
