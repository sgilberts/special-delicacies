<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 12 — link catering requests to the existing commercial documents and
 * orders, and constrain the request's document/order references.
 *
 * Additive only: existing quotations, invoices and orders keep NULL catering
 * links, so no historical financial or order record changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_documents', function (Blueprint $table) {
            $table->foreignId('catering_request_id')
                ->nullable()
                ->after('organisation_id')
                ->index()
                ->constrained('catering_requests')
                ->restrictOnDelete();
            $table->unsignedInteger('catering_revision')->default(1)->after('catering_request_id');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('catering_request_id')
                ->nullable()
                ->after('commercial_document_id')
                ->index()
                ->constrained('catering_requests')
                ->restrictOnDelete();
        });

        Schema::table('catering_requests', function (Blueprint $table) {
            $table->foreign('quotation_id', 'catering_requests_quotation_foreign')
                ->references('id')->on('commercial_documents')->nullOnDelete();
            $table->foreign('invoice_id', 'catering_requests_invoice_foreign')
                ->references('id')->on('commercial_documents')->nullOnDelete();
            $table->foreign('order_id', 'catering_requests_order_foreign')
                ->references('id')->on('orders')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('catering_requests', function (Blueprint $table) {
                $table->dropForeign('catering_requests_quotation_foreign');
                $table->dropForeign('catering_requests_invoice_foreign');
                $table->dropForeign('catering_requests_order_foreign');
            });
        }

        Schema::table('orders', function (Blueprint $table) {
            if (DB::getDriverName() !== 'sqlite') {
                $table->dropForeign(['catering_request_id']);
            }
            $table->dropColumn('catering_request_id');
        });

        Schema::table('commercial_documents', function (Blueprint $table) {
            if (DB::getDriverName() !== 'sqlite') {
                $table->dropForeign(['catering_request_id']);
            }
            $table->dropColumn(['catering_request_id', 'catering_revision']);
        });
    }
};
