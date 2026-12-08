<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reservation-specific invoice terms, additive to the existing commercial
 * document foundation. An invoice remains a CommercialDocument: no parallel
 * document, payment or allocation ledger is introduced.
 *
 * - `reservation_id` links the invoice to exactly one booking (nullable for the
 *   existing non-reservation invoices).
 * - the minimum confirmation percentage and amount are stored on the invoice so
 *   they are frozen when it is issued and cannot drift after acceptance.
 * - `accepted_revision` records the exact total/minimum snapshot the customer
 *   accepted, so a later revision can require re-acceptance.
 * - `non_refundable_notice` carries the owner-supplied wording shown before
 *   acceptance; nothing is invented when no wording is supplied.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_documents', function (Blueprint $table): void {
            $table->foreignId('reservation_id')->nullable()->after('school_meal_order_id')
                ->constrained('reservations')->nullOnDelete();
            $table->decimal('minimum_payment_percentage', 5, 2)->nullable()->after('total');
            $table->decimal('minimum_payment_amount', 14, 2)->nullable()->after('minimum_payment_percentage');
            $table->text('non_refundable_notice')->nullable()->after('minimum_payment_amount');
            $table->string('accepted_revision', 64)->nullable()->after('accepted_at');
            $table->index(['reservation_id', 'status'], 'commercial_documents_reservation_status_index');
        });

        Schema::table('payment_transactions', function (Blueprint $table): void {
            $table->foreignId('commercial_document_id')->nullable()->after('reservation_id')
                ->constrained('commercial_documents')->nullOnDelete();
            $table->index(['commercial_document_id', 'status'], 'payment_transactions_document_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('payment_transactions', function (Blueprint $table): void {
            $table->dropForeign(['commercial_document_id']);
            $table->dropIndex('payment_transactions_document_status_index');
            $table->dropColumn('commercial_document_id');
        });

        Schema::table('commercial_documents', function (Blueprint $table): void {
            $table->dropForeign(['reservation_id']);
            $table->dropIndex('commercial_documents_reservation_status_index');
            $table->dropColumn([
                'reservation_id',
                'minimum_payment_percentage',
                'minimum_payment_amount',
                'non_refundable_notice',
                'accepted_revision',
            ]);
        });
    }
};
