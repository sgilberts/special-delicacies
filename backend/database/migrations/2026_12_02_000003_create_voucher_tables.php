<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 20 (P20.5) — vouchers.
 *
 * V3 (owner approved): a voucher redemption is a record. It never changes
 * `orders.total` and never changes the amount the payment gateway is asked for,
 * so no column is added to `orders` and no existing financial row is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vouchers', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->string('description', 255)->nullable();
            // V1 (open) default: fixed only. Percent is stored for a future
            // approved rule but rejected by validation today.
            $table->string('discount_type', 20)->default('fixed');
            $table->decimal('discount_value', 14, 2);
            $table->char('currency', 3)->default('GHS');
            $table->decimal('minimum_order_value', 14, 2)->nullable();
            $table->decimal('maximum_discount', 14, 2)->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedInteger('usage_limit_total')->nullable();
            $table->unsignedInteger('usage_limit_per_customer')->nullable();
            $table->string('eligibility', 30)->default('specific_customers');
            $table->string('service_scope', 20)->default('order');
            $table->boolean('is_active')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['is_active', 'starts_at', 'ends_at'], 'vouchers_availability');
        });

        Schema::create('voucher_issuances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('voucher_id')->constrained('vouchers')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 20)->default('staff');
            $table->timestamp('issued_at')->useCurrent();
            $table->timestamps();
            $table->unique(['voucher_id', 'customer_id'], 'voucher_issuance_unique');
        });

        Schema::create('voucher_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('voucher_id')->constrained('vouchers')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->string('subject_type', 40)->default('order');
            $table->unsignedBigInteger('subject_id');
            // Recorded for audit only. `orders.total` is never rewritten (V3).
            $table->decimal('discount_amount', 14, 2);
            $table->char('currency', 3)->default('GHS');
            $table->string('status', 20)->default('applied');
            $table->string('idempotency_key', 191)->unique();
            $table->timestamp('applied_at')->useCurrent();
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reversal_reason', 500)->nullable();
            $table->timestamps();
            $table->unique(['voucher_id', 'subject_type', 'subject_id'], 'voucher_redemption_subject_unique');
            $table->index(['customer_id', 'voucher_id'], 'voucher_redemption_customer');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voucher_redemptions');
        Schema::dropIfExists('voucher_issuances');
        Schema::dropIfExists('vouchers');
    }
};
