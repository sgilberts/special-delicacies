<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 5.5 — reservation deposit foundation.
 *
 * Two additive tables only:
 *
 *  - `reservation_deposit_policies` — the configuration an owner approves. It
 *    ships empty: no percentage, fixed amount or default row is seeded, so no
 *    reservation can acquire a deposit obligation until a policy exists.
 *  - `reservation_deposit_obligations` — the immutable record of what a
 *    reservation was calculated to owe under one policy version, with the
 *    policy configuration snapshotted alongside it.
 *
 * Money is stored in integer minor units (pesewas). Percentages are stored in
 * basis points (2500 = 25.00 %) so calculation never uses floating point.
 *
 * An obligation is deliberately NOT a payment: no `payment_transactions`,
 * `payment_receipt_intents` or customer credit row is written or referenced
 * here. Payment collection is Stage 5.6.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservation_deposit_policies', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->text('description')->nullable();

            // draft | active | inactive — only a draft may be edited.
            $table->string('status', 20)->default('draft');

            // percentage | fixed_amount — the calculation basis (D-5E pending).
            $table->string('basis', 20);

            // Percentage expressed in basis points: 2500 = 25.00 %.
            $table->unsignedInteger('percentage_basis_points')->nullable();

            // Fixed amount and optional clamps, in integer minor units.
            $table->unsignedBigInteger('fixed_amount_minor')->nullable();
            $table->unsignedBigInteger('minimum_amount_minor')->nullable();
            $table->unsignedBigInteger('maximum_amount_minor')->nullable();

            $table->char('currency', 3)->default('GHS');

            // Applicability selectors (D-5F pending). NULL means "any".
            $table->string('category', 30)->nullable();
            $table->foreignId('venue_id')->nullable()->constrained('venues')->restrictOnDelete();

            // Effective window applied to the reservation date (D-5G pending).
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('deactivated_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'category', 'venue_id'], 'deposit_policies_applicability_index');
            $table->index(['effective_from', 'effective_to'], 'deposit_policies_effective_index');
        });

        Schema::create('reservation_deposit_obligations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('reservation_id')->constrained('reservations')->restrictOnDelete();
            $table->foreignId('policy_id')->constrained('reservation_deposit_policies')->restrictOnDelete();

            // manual | confirmation — the policy event that produced the obligation.
            $table->string('trigger', 30)->default('manual');

            // open | superseded | cancelled. Never "paid": payment is a separate
            // fact owned by the Stage 5.6 payment workflow.
            $table->string('status', 20)->default('open');

            // Snapshot of the policy configuration actually applied.
            $table->string('basis', 20);
            $table->unsignedInteger('percentage_basis_points')->nullable();
            $table->unsignedBigInteger('fixed_amount_minor')->nullable();
            $table->unsignedBigInteger('minimum_amount_minor')->nullable();
            $table->unsignedBigInteger('maximum_amount_minor')->nullable();

            // Snapshot of the calculation inputs.
            $table->unsignedBigInteger('booking_value_minor')->nullable();
            $table->unsignedSmallInteger('guest_count');

            // The obligation itself, in integer minor units.
            $table->unsignedBigInteger('required_amount_minor');
            $table->char('currency', 3);
            $table->json('policy_snapshot');

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->timestamps();

            // One obligation per reservation, policy and policy event.
            $table->unique(['reservation_id', 'policy_id', 'trigger'], 'deposit_obligations_unique');
            $table->index(['reservation_id', 'status'], 'deposit_obligations_reservation_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_deposit_obligations');
        Schema::dropIfExists('reservation_deposit_policies');
    }
};
