<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 21 (P21.8) — supplier invoices.
 *
 * P7 (owner approved): a record only. There is no paid status, no payment
 * transaction and no accounts-payable settlement. The normalised invoice number
 * exists purely to make duplicate prevention reliable across case and whitespace
 * differences.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->string('invoice_number', 80);
            // Lower-cased, whitespace-collapsed copy used for the uniqueness
            // rule; the original is kept exactly as supplied.
            $table->string('normalized_invoice_number', 80);
            $table->date('invoice_date');
            // P8: only the date the supplier supplied. Never inferred.
            $table->date('due_date')->nullable();
            $table->string('currency', 3)->default('GHS');
            $table->decimal('amount', 18, 2);
            $table->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders')->nullOnDelete();
            $table->foreignId('goods_receipt_id')->nullable()->constrained('goods_receipts')->nullOnDelete();
            $table->string('document_reference', 255)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['supplier_id', 'normalized_invoice_number'], 'supplier_invoices_unique');
            $table->index(['supplier_id', 'invoice_date'], 'supplier_invoices_supplier_date');
            $table->index(['due_date'], 'supplier_invoices_due');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_invoices');
    }
};
