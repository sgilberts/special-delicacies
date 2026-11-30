<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 13 — corporate links.
 *
 * - `orders.corporate_meal_order_id` links an ordinary order back to the
 *   corporate intake record that produced it.
 * - `organisations.requires_order_approval` is the organisation's own approval
 *   policy. It defaults to false, so every existing organisation keeps the
 *   direct-ordering behaviour it had before this phase.
 *
 * Additive only: no existing order, organisation or financial value changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('corporate_meal_order_id')
                ->nullable()
                ->after('catering_request_id')
                ->index()
                ->constrained('corporate_meal_orders')
                ->restrictOnDelete();
        });

        Schema::table('organisations', function (Blueprint $table) {
            $table->boolean('requires_order_approval')->default(false)->after('status');
        });

        Schema::table('corporate_meal_orders', function (Blueprint $table) {
            $table->foreign('order_id')->references('id')->on('orders')->restrictOnDelete();
            $table->foreign('quotation_id')->references('id')->on('commercial_documents')->restrictOnDelete();
            $table->foreign('invoice_id')->references('id')->on('commercial_documents')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('corporate_meal_orders', function (Blueprint $table) {
            if (DB::getDriverName() !== 'sqlite') {
                $table->dropForeign(['order_id']);
                $table->dropForeign(['quotation_id']);
                $table->dropForeign(['invoice_id']);
            }
        });

        Schema::table('organisations', function (Blueprint $table) {
            $table->dropColumn('requires_order_approval');
        });

        Schema::table('orders', function (Blueprint $table) {
            if (DB::getDriverName() !== 'sqlite') {
                $table->dropForeign(['corporate_meal_order_id']);
            }
            $table->dropColumn('corporate_meal_order_id');
        });
    }
};
