<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Link a saved customer address to the delivery zone it belongs to.
 *
 * The zone is optional for existing rows (and for a customer who only wants to
 * store an address), but when supplied the backend validates that it exists and
 * is active before saving. Delivery pricing continues to come from the zone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_addresses', function (Blueprint $table) {
            $table->foreignId('delivery_zone_id')
                ->nullable()
                ->after('region')
                ->constrained('delivery_zones')
                ->nullOnDelete();

            $table->index(['customer_id', 'delivery_zone_id']);
        });
    }

    public function down(): void
    {
        Schema::table('customer_addresses', function (Blueprint $table) {
            $table->dropForeign(['delivery_zone_id']);
            $table->dropIndex(['customer_id', 'delivery_zone_id']);
            $table->dropColumn('delivery_zone_id');
        });
    }
};
