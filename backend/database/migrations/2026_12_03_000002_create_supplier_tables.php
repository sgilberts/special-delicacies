<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 21 (P21.5) — supplier directory.
 *
 * A supplier is a trading counterparty, not a customer. It is deliberately kept
 * out of `customers`/`organisations` so customer identity, credit and loyalty
 * semantics are never widened to cover suppliers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 160);
            $table->string('contact_person', 120)->nullable();
            $table->string('email', 160)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('address', 500)->nullable();
            $table->text('notes')->nullable();
            // P8 (owner approved): no invented payment terms are stored. A due
            // date is only ever the one supplied on a supplier invoice.
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['is_active', 'name'], 'suppliers_active_name');
            $table->index(['name'], 'suppliers_name');
        });

        Schema::create('supplier_stock_category', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
            $table->foreignId('stock_category_id')->constrained('stock_categories')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['supplier_id', 'stock_category_id'], 'supplier_stock_category_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_stock_category');
        Schema::dropIfExists('suppliers');
    }
};
