<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 20 (P20.3 / P20.4) — loyalty ledger.
 *
 * Deliberately separate from `customer_credit_ledger_entries`: points are not
 * money, are never a payment transaction and are never an invoice allocation.
 *
 * The ledger is append-only. A correction is a new `reverse`/`adjust` entry,
 * never an edit of an existing row, and every entry carries the rate and the
 * eligible amount it was calculated from so a later configuration change cannot
 * alter a historical award.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_programme_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_enabled')->default(true);
            $table->char('currency', 3)->default('GHS');
            $table->string('earning_basis', 30)->default('verified_receipt');
            // Points per 1.00 of eligible spend. L2 (owner approved): 10.0000.
            $table->decimal('points_per_unit', 10, 4)->default(10);
            $table->string('rounding_mode', 20)->default('floor');
            $table->decimal('minimum_qualifying_amount', 14, 2)->nullable();
            $table->unsignedInteger('maximum_points_per_source')->nullable();
            $table->string('award_trigger', 30)->default('payment_verified');
            $table->unsignedSmallInteger('expiry_months')->nullable();
            $table->boolean('include_delivery_fee')->default(false);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('loyalty_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->unique()->constrained('customers')->cascadeOnDelete();
            $table->bigInteger('points_balance')->default(0);
            $table->bigInteger('lifetime_earned')->default(0);
            $table->bigInteger('lifetime_reversed')->default(0);
            $table->bigInteger('lifetime_redeemed')->default(0);
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->index('status');
        });

        Schema::create('loyalty_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loyalty_account_id')->constrained('loyalty_accounts')->restrictOnDelete();
            // earn | reverse | adjust | redeem | expire
            $table->string('entry_type', 20);
            $table->bigInteger('points');
            $table->bigInteger('balance_before');
            $table->bigInteger('balance_after');
            $table->string('source_type', 40)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('idempotency_key', 191)->unique();
            $table->decimal('eligible_amount', 14, 2)->nullable();
            $table->char('currency', 3)->nullable();
            $table->decimal('earning_rate', 10, 4)->nullable();
            $table->json('calculation')->nullable();
            $table->text('reason')->nullable();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['loyalty_account_id', 'created_at'], 'loyalty_ledger_account_history');
            $table->index(['source_type', 'source_id'], 'loyalty_ledger_source');
        });

        Schema::create('loyalty_rewards', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->unsignedInteger('points_cost');
            // L8 (owner approved): no reward is active until the owner approves
            // the catalogue, so every row starts inactive.
            $table->boolean('is_active')->default(false);
            $table->timestamp('available_from')->nullable();
            $table->timestamp('available_until')->nullable();
            $table->string('service_scope', 20)->default('order');
            $table->decimal('minimum_spend', 14, 2)->nullable();
            $table->unsignedInteger('max_redemptions_per_customer')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['is_active', 'available_from', 'available_until'], 'loyalty_rewards_availability');
        });

        Schema::create('loyalty_redemptions', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('loyalty_account_id')->constrained('loyalty_accounts')->restrictOnDelete();
            $table->foreignId('loyalty_reward_id')->constrained('loyalty_rewards')->restrictOnDelete();
            $table->unsignedInteger('points_spent');
            $table->string('status', 20)->default('pending');
            $table->string('subject_type', 40)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('idempotency_key', 191)->unique();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('redeemed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancellation_reason', 500)->nullable();
            $table->timestamps();
            $table->index(['loyalty_account_id', 'status'], 'loyalty_redemptions_account');
        });

        // The single settings row. L2 (owner approved): 10 points per GHS 1.00.
        DB::table('loyalty_programme_settings')->insert([
            'is_enabled' => true,
            'currency' => 'GHS',
            'earning_basis' => 'verified_receipt',
            'points_per_unit' => 10,
            'rounding_mode' => 'floor',
            'award_trigger' => 'payment_verified',
            'include_delivery_fee' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE loyalty_accounts ADD CONSTRAINT loyalty_accounts_balance_non_negative CHECK (points_balance >= 0)');
            DB::statement('ALTER TABLE loyalty_ledger_entries ADD CONSTRAINT loyalty_ledger_earn_positive CHECK ((entry_type <> \'earn\') OR points > 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('loyalty_redemptions');
        Schema::dropIfExists('loyalty_rewards');
        Schema::dropIfExists('loyalty_ledger_entries');
        Schema::dropIfExists('loyalty_accounts');
        Schema::dropIfExists('loyalty_programme_settings');
    }
};
