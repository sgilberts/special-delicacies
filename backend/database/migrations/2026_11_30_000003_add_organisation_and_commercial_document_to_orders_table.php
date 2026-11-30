<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DEC-03 / Phase 11B.6.2 — optional organisation ownership for orders and the
 * optional link to the canonical commercial document an order settles.
 *
 * Additive only: existing personal and guest orders keep NULL for both columns,
 * so no historical order is reassigned and no financial record changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('organisation_id')
                ->nullable()
                ->after('customer_id')
                ->index()
                ->constrained('organisations')
                ->restrictOnDelete();

            $table->foreignId('commercial_document_id')
                ->nullable()
                ->after('organisation_id')
                ->index()
                ->constrained('commercial_documents')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // SQLite cannot drop a foreign key in place; dropping the column
            // removes the constraint with it.
            if (DB::getDriverName() !== 'sqlite') {
                $table->dropForeign(['organisation_id']);
                $table->dropForeign(['commercial_document_id']);
            }
            $table->dropColumn(['organisation_id', 'commercial_document_id']);
        });
    }
};
