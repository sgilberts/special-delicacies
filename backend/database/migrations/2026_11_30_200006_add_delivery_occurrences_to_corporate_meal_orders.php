<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 13 — multiple delivery occurrences on one service date.
 *
 * A `corporate_meal_order_days` row already carries the service date, the
 * fulfilment method, the delivery zone, the delivery address and the delivery
 * fee, so it is promoted to the delivery-occurrence record: one row per actual
 * delivery (service date + location). The old "one row per date" unique index
 * is replaced by a per-occurrence identity so several locations can be
 * delivered on the same date, while the same intended occurrence can never be
 * created twice (including under concurrent submissions).
 *
 * MySQL keeps the foreign-key index on `corporate_meal_order_id` inside the old
 * unique index, so the replacement index is created before the old one is
 * dropped. Each step checks what is already there, which keeps the migration
 * safe to re-run after a partial failure.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('corporate_meal_order_days', 'occurrence_key')) {
            Schema::table('corporate_meal_order_days', function (Blueprint $table) {
                $table->string('occurrence_key', 40)->nullable()->after('position');
            });
        }

        // Every pre-existing service day is exactly one delivery occurrence.
        DB::table('corporate_meal_order_days')->orderBy('id')->chunkById(200, function ($rows): void {
            foreach ($rows as $row) {
                if ($row->occurrence_key !== null) {
                    continue;
                }

                $address = mb_strtolower(trim(preg_replace('/\s+/', ' ', (string) ($row->delivery_address ?? ''))));
                $key = sha1(implode('|', [
                    (string) $row->service_date,
                    (string) $row->fulfilment_method,
                    (string) ($row->delivery_zone_id ?? ''),
                    $row->fulfilment_method === 'delivery' ? $address : '',
                ]));

                DB::table('corporate_meal_order_days')->where('id', $row->id)->update(['occurrence_key' => $key]);
            }
        });

        $indexes = collect(Schema::getIndexes('corporate_meal_order_days'))->pluck('name')->all();

        if (! in_array('corporate_order_day_date_index', $indexes, true)) {
            Schema::table('corporate_meal_order_days', function (Blueprint $table) {
                $table->index(['corporate_meal_order_id', 'service_date'], 'corporate_order_day_date_index');
            });
        }

        if (in_array('corporate_order_day_unique', $indexes, true)) {
            Schema::table('corporate_meal_order_days', function (Blueprint $table) {
                $table->dropUnique('corporate_order_day_unique');
            });
        }

        if (! in_array('corporate_order_day_occurrence_unique', $indexes, true)) {
            Schema::table('corporate_meal_order_days', function (Blueprint $table) {
                $table->unique(['corporate_meal_order_id', 'occurrence_key'], 'corporate_order_day_occurrence_unique');
            });
        }
    }

    public function down(): void
    {
        $indexes = collect(Schema::getIndexes('corporate_meal_order_days'))->pluck('name')->all();

        if (! in_array('corporate_order_day_unique', $indexes, true)) {
            Schema::table('corporate_meal_order_days', function (Blueprint $table) {
                $table->unique(['corporate_meal_order_id', 'service_date'], 'corporate_order_day_unique');
            });
        }

        if (in_array('corporate_order_day_occurrence_unique', $indexes, true)) {
            Schema::table('corporate_meal_order_days', function (Blueprint $table) {
                $table->dropUnique('corporate_order_day_occurrence_unique');
            });
        }

        if (in_array('corporate_order_day_date_index', $indexes, true)) {
            Schema::table('corporate_meal_order_days', function (Blueprint $table) {
                $table->dropIndex('corporate_order_day_date_index');
            });
        }

        if (Schema::hasColumn('corporate_meal_order_days', 'occurrence_key')) {
            Schema::table('corporate_meal_order_days', function (Blueprint $table) {
                $table->dropColumn('occurrence_key');
            });
        }
    }
};
