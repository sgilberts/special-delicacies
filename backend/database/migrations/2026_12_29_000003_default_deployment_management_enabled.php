<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deployment management is enabled by default.
 *
 * A fresh installation gets the setting from `deploy:install`. An installation
 * that already exists without the key, or with an empty value, is initialised
 * here. An explicit "false" that an administrator chose is never overwritten,
 * and the value is never removed on rollback: it belongs to the administrator.
 */
return new class extends Migration
{
    private const KEY = 'deployment.management_enabled';

    public function up(): void
    {
        if (! Schema::hasTable('restaurant_settings')) {
            return;
        }

        $existing = DB::table('restaurant_settings')->where('key', self::KEY)->first();

        if ($existing === null) {
            DB::table('restaurant_settings')->insert([
                'key' => self::KEY,
                'value' => 'true',
                'group' => 'deployment',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return;
        }

        if ($existing->value === null || $existing->value === '') {
            DB::table('restaurant_settings')->where('id', $existing->id)->update([
                'value' => 'true',
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        //
    }
};
