<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 18 — tracking and notification foundation.
 *
 * Additive only: three new tables, no existing column is altered, renamed or
 * dropped, so the accepted Phase 12–17 schema and every financial record stay
 * exactly as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->cascadeOnDelete();
            $table->foreignId('organisation_id')->nullable()->constrained('organisations')->nullOnDelete();
            // customer | guest — a guest record is communication history only and
            // never appears in an account inbox.
            $table->string('recipient_type', 16)->default('customer');
            $table->string('recipient_email')->nullable();
            $table->string('recipient_phone', 32)->nullable();
            $table->string('category', 32);
            $table->string('event', 64);
            $table->string('title', 160);
            $table->text('body')->nullable();
            $table->string('subject_type', 40)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('subject_reference', 64)->nullable();
            $table->string('action_path')->nullable();
            $table->json('channels')->nullable();
            $table->timestamp('read_at')->nullable();
            // Idempotency: the same lifecycle milestone is never recorded twice.
            $table->string('dedupe_key', 191)->unique();
            $table->timestamps();

            $table->index(['customer_id', 'read_at', 'created_at']);
            $table->index(['organisation_id', 'created_at']);
            $table->index(['category', 'created_at']);
        });

        Schema::create('notification_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_notification_id')->constrained('customer_notifications')->cascadeOnDelete();
            $table->string('channel', 16);
            $table->string('status', 16);
            $table->text('detail')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['customer_notification_id', 'channel']);
        });

        Schema::create('notification_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->unique()->constrained('customers')->cascadeOnDelete();
            // In-application notifications are always recorded: they are the
            // customer's own communication history. Only the external channels
            // can be switched off.
            $table->boolean('email_enabled')->default(true);
            $table->boolean('sms_enabled')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_preferences');
        Schema::dropIfExists('notification_deliveries');
        Schema::dropIfExists('customer_notifications');
    }
};
