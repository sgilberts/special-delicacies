<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 11B.5 — customer-owned address book.
 *
 * Addresses belong to a customer account only. They are deliberately separate
 * from organisations, memberships and staff records, and guest checkout is
 * unaffected because addresses are never required to place an order.
 *
 * The single-default rule per customer is enforced in the application layer
 * inside a locked transaction (MySQL 8.4 has no partial unique index), which is
 * why `is_default` carries a supporting composite index instead of a unique key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('label', 60);
            $table->string('contact_name', 120);
            $table->string('contact_phone', 30);
            $table->string('address_line', 500);
            $table->string('area', 120)->nullable();
            $table->string('city', 120);
            $table->string('region', 120)->nullable();
            $table->text('delivery_instructions')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['customer_id', 'is_active']);
            $table->index(['customer_id', 'is_default']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_addresses');
    }
};
