<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Customer-owned delivery addresses for signed-in customer accounts.
     *
     * Additive only: guest checkout keeps using the free-text delivery address
     * on the order, and no existing table is altered.
     *
     * "One default address per customer" is enforced by the application inside a
     * transaction (a partial unique index is not portable to both MySQL 8.4 and
     * SQLite), so the indexes below support the ownership and default lookups.
     */
    public function up(): void
    {
        Schema::create('customer_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('label', 60)->nullable();
            $table->string('recipient_name', 120);
            $table->string('phone', 30);
            $table->string('address_line', 500);
            $table->string('area', 120)->nullable();
            $table->string('city', 120);
            $table->string('region', 120)->nullable();
            $table->text('delivery_instructions')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['customer_id', 'is_default']);
            $table->index(['customer_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_addresses');
    }
};
