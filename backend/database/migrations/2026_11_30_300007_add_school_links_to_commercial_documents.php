<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 14 (P14.7) — school links into the existing commercial architecture.
 *
 * - `commercial_documents.school_meal_order_id` links a quotation or invoice to
 *   the school order that produced it, exactly like the corporate link.
 * - `commercial_documents.school_revision` numbers quotation revisions for the
 *   school programme without touching the corporate revision counter.
 * - `orders.school_meal_order_id` links the ordinary order the kitchen and the
 *   delivery dashboard work from back to the school intake record.
 *
 * Additive only: every new column is nullable, existing rows keep their
 * meaning, and financial references use restrict-on-delete so an issued
 * document can never be orphaned.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_documents', function (Blueprint $table) {
            $table->foreignId('school_meal_order_id')
                ->nullable()
                ->after('corporate_meal_order_id')
                ->index()
                ->constrained('school_meal_orders')
                ->restrictOnDelete();
            $table->unsignedInteger('school_revision')->nullable()->after('corporate_revision');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('school_meal_order_id')
                ->nullable()
                ->after('corporate_meal_order_id')
                ->index()
                ->constrained('school_meal_orders')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (DB::getDriverName() !== 'sqlite') {
                $table->dropForeign(['school_meal_order_id']);
            }
            $table->dropColumn('school_meal_order_id');
        });

        Schema::table('commercial_documents', function (Blueprint $table) {
            if (DB::getDriverName() !== 'sqlite') {
                $table->dropForeign(['school_meal_order_id']);
            }
            $table->dropColumn(['school_meal_order_id', 'school_revision']);
        });
    }
};
