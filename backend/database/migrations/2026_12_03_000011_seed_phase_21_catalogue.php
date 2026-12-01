<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 21 (P21.1) — the approved initial catalogue.
 *
 * S1: Main Store and Kitchen Store only.
 * S2: Ingredients, Packaging, Consumables and Finished Goods only.
 * S3: the nine approved units. Package sizes stay item-specific, so `pack`,
 *     `carton`, `bottle` and `bag` carry no global factor.
 * S4: the only global conversions are the two same-dimension pairs.
 *
 * No stock item, quantity, price or expiry date is seeded: those are owner
 * supplied operational data, never invented.
 */
return new class extends Migration
{
    private const UNITS = [
        ['code' => 'kg', 'name' => 'Kilogram', 'dimension' => 'mass', 'factor_to_base' => 1000],
        ['code' => 'g', 'name' => 'Gram', 'dimension' => 'mass', 'factor_to_base' => 1],
        ['code' => 'L', 'name' => 'Litre', 'dimension' => 'volume', 'factor_to_base' => 1000],
        ['code' => 'ml', 'name' => 'Millilitre', 'dimension' => 'volume', 'factor_to_base' => 1],
        ['code' => 'piece', 'name' => 'Piece', 'dimension' => 'count', 'factor_to_base' => 1],
        ['code' => 'pack', 'name' => 'Pack', 'dimension' => 'package', 'factor_to_base' => null],
        ['code' => 'carton', 'name' => 'Carton', 'dimension' => 'package', 'factor_to_base' => null],
        ['code' => 'bottle', 'name' => 'Bottle', 'dimension' => 'package', 'factor_to_base' => null],
        ['code' => 'bag', 'name' => 'Bag', 'dimension' => 'package', 'factor_to_base' => null],
    ];

    private const CATEGORIES = [
        ['slug' => 'ingredients', 'name' => 'Ingredients', 'description' => 'Food ingredients held for kitchen use.', 'sort_order' => 10],
        ['slug' => 'packaging', 'name' => 'Packaging', 'description' => 'Takeaway and delivery packaging.', 'sort_order' => 20],
        ['slug' => 'consumables', 'name' => 'Consumables', 'description' => 'Cleaning and other consumable supplies.', 'sort_order' => 30],
        ['slug' => 'finished-goods', 'name' => 'Finished Goods', 'description' => 'Prepared items held as stock.', 'sort_order' => 40],
    ];

    private const LOCATIONS = [
        ['code' => 'main-store', 'name' => 'Main Store', 'description' => 'Primary dry and bulk storage.'],
        ['code' => 'kitchen-store', 'name' => 'Kitchen Store', 'description' => 'Kitchen-side storage for daily production.'],
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::UNITS as $unit) {
            DB::table('stock_units')->updateOrInsert(
                ['code' => $unit['code']],
                $unit + ['is_active' => true, 'created_at' => $now, 'updated_at' => $now]
            );
        }

        foreach (self::CATEGORIES as $category) {
            DB::table('stock_categories')->updateOrInsert(
                ['slug' => $category['slug']],
                $category + ['is_active' => true, 'created_at' => $now, 'updated_at' => $now]
            );
        }

        foreach (self::LOCATIONS as $location) {
            DB::table('stock_locations')->updateOrInsert(
                ['code' => $location['code']],
                $location + ['is_active' => true, 'created_at' => $now, 'updated_at' => $now]
            );
        }

        $units = DB::table('stock_units')->pluck('id', 'code');

        $globals = [
            ['kg', 'g', 1000],
            ['g', 'kg', 0.001],
            ['L', 'ml', 1000],
            ['ml', 'L', 0.001],
        ];

        foreach ($globals as [$from, $to, $factor]) {
            DB::table('stock_unit_conversions')->updateOrInsert(
                ['stock_item_id' => null, 'from_unit_id' => $units[$from], 'to_unit_id' => $units[$to]],
                ['factor' => $factor, 'created_at' => $now, 'updated_at' => $now]
            );
        }
    }

    /**
     * Only the global conversions are removed here. The seeded locations,
     * categories and units may already be referenced by operational rows, and
     * the migrations that created those tables are rolled back immediately
     * after this one; deleting referenced parents here would fail the rollback
     * and leave the schema half-migrated.
     */
    public function down(): void
    {
        DB::table('stock_unit_conversions')->whereNull('stock_item_id')->delete();
    }
};
