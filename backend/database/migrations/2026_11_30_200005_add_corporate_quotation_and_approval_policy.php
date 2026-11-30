<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 13 completion — corporate quotations and approval-policy auditing.
 *
 * - `commercial_documents.corporate_meal_order_id` links an ordinary quotation
 *   or invoice document to the corporate order it belongs to. Existing
 *   documents keep NULL links, so no historical record changes.
 * - `commercial_documents.corporate_revision` numbers the quotation revisions
 *   of a bespoke corporate order (an issued quotation is never overwritten).
 * - `organisations.approval_policy_updated_by` / `..._at` record which staff
 *   member changed `requires_order_approval` and when. Existing organisations
 *   keep their current policy and NULL history.
 *
 * Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_documents', function (Blueprint $table) {
            $table->foreignId('corporate_meal_order_id')
                ->nullable()
                ->after('catering_request_id')
                ->index()
                ->constrained('corporate_meal_orders')
                ->restrictOnDelete();
            $table->unsignedInteger('corporate_revision')->default(1)->after('corporate_meal_order_id');
        });

        Schema::table('organisations', function (Blueprint $table) {
            $table->foreignId('approval_policy_updated_by')
                ->nullable()
                ->after('requires_order_approval')
                ->index()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('approval_policy_updated_at')->nullable()->after('approval_policy_updated_by');
        });
    }

    public function down(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            if (DB::getDriverName() !== 'sqlite') {
                $table->dropForeign(['approval_policy_updated_by']);
            }
            $table->dropColumn(['approval_policy_updated_by', 'approval_policy_updated_at']);
        });

        Schema::table('commercial_documents', function (Blueprint $table) {
            if (DB::getDriverName() !== 'sqlite') {
                $table->dropForeign(['corporate_meal_order_id']);
            }
            $table->dropColumn(['corporate_meal_order_id', 'corporate_revision']);
        });
    }
};
