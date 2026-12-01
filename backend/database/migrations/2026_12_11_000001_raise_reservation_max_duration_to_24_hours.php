<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Post-Phase-25 remediation — the approved reservation duration ceiling is
 * 24 hours (1440 minutes), raised from the provisional 4 hours (240 minutes)
 * that Phase 15 shipped pending owner approval.
 *
 * The ceiling is an owner-editable policy value, not a schema constraint, so
 * this migration moves the stored policy row only when it still holds the old
 * provisional default. A value the owner has deliberately configured is left
 * untouched, and no reservation record is read or modified.
 */
return new class extends Migration
{
    private const SETTING_KEY = 'reservation_max_duration_minutes';

    private const PROVISIONAL_MINUTES = '240';

    private const APPROVED_MINUTES = '1440';

    public function up(): void
    {
        if (! Schema::hasTable('restaurant_settings')) {
            return;
        }

        DB::table('restaurant_settings')
            ->where('key', self::SETTING_KEY)
            ->where('value', self::PROVISIONAL_MINUTES)
            ->update(['value' => self::APPROVED_MINUTES, 'updated_at' => now()]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('restaurant_settings')) {
            return;
        }

        DB::table('restaurant_settings')
            ->where('key', self::SETTING_KEY)
            ->where('value', self::APPROVED_MINUTES)
            ->update(['value' => self::PROVISIONAL_MINUTES, 'updated_at' => now()]);
    }
};
