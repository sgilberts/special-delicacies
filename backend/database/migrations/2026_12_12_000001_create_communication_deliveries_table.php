<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Administrator-configurable email/SMS delivery for password recovery.
 *
 * Additive only: a delivery log that never stores the OTP or the full
 * recipient, plus a nullable OTP hash on the existing security challenges so
 * one recovery request can be verified either by its emailed link token or by
 * the six-digit code delivered over email/SMS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('communication_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->string('channel', 16);
            $table->string('provider', 32);
            $table->string('purpose', 40)->default('password_recovery');
            $table->char('recipient_hash', 64);
            $table->string('status', 20);
            $table->string('failure_category', 40)->nullable();
            $table->string('provider_reference', 120)->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['channel', 'created_at'], 'communication_delivery_channel_time');
            $table->index(['status', 'created_at'], 'communication_delivery_status_time');
        });

        Schema::table('account_security_challenges', function (Blueprint $table): void {
            $table->string('otp_hash', 255)->nullable()->after('secret_hash');
        });
    }

    public function down(): void
    {
        Schema::table('account_security_challenges', function (Blueprint $table): void {
            $table->dropColumn('otp_hash');
        });
        Schema::dropIfExists('communication_deliveries');
    }
};
