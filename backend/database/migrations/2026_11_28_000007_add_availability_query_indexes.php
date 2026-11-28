<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 5.3 — availability query index.
 *
 * Every availability evaluation and every allocation-guard check asks which
 * active dine-in orders occupy a set of physical tables. The existing
 * `(order_type, status)` index cannot serve that lookup because the table
 * filter is the selective column. Existing venue, allocation-period and
 * maintenance-period indexes already cover the other Stage 5.3 queries, so no
 * further index is added.
 *
 * Additive and reversible: no column or record is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->index(['restaurant_table_id', 'order_type', 'status'], 'orders_table_occupancy_index');
        });
    }

    public function down(): void
    {
        // MySQL supports the `orders.restaurant_table_id` foreign key with this
        // composite index (it is the only index leading with that column), so a
        // replacement index must exist before the composite can be dropped.
        // The replacement is the plain foreign-key index MySQL would otherwise
        // create itself.
        if (! Schema::hasIndex('orders', 'orders_restaurant_table_id_index')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->index('restaurant_table_id', 'orders_restaurant_table_id_index');
            });
        }

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex('orders_table_occupancy_index');
        });
    }
};
