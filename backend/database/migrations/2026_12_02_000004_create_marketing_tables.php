<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 20 (P20.6) — marketing consent and campaign foundation.
 *
 * Consent is append-only and completely separate from `notification_preferences`
 * (which is transactional). Current consent is the latest event per customer and
 * channel; no event means no consent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_consent_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('channel', 20);
            $table->string('state', 20);
            $table->string('source', 20)->default('portal');
            $table->string('lawful_basis_note', 255)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recorded_at')->useCurrent();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();
            $table->index(['customer_id', 'channel', 'recorded_at'], 'marketing_consent_current');
        });

        Schema::create('marketing_campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('description', 255)->nullable();
            $table->string('channel', 20)->default('email');
            $table->string('audience_type', 30)->default('all_consented');
            $table->string('audience_key', 60)->nullable();
            $table->foreignId('voucher_id')->nullable()->constrained('vouchers')->nullOnDelete();
            $table->string('subject', 200);
            $table->text('body');
            $table->string('status', 30)->default('draft');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedInteger('estimated_recipients')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at'], 'marketing_campaigns_status');
        });

        Schema::create('marketing_campaign_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marketing_campaign_id')->constrained('marketing_campaigns')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->string('channel', 20);
            $table->string('consent_state_at_queue', 20)->nullable();
            // queued | sent | failed | skipped_no_consent | skipped_invalid_channel
            $table->string('status', 30);
            $table->string('provider_message_id', 191)->nullable();
            $table->string('failure_detail', 500)->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['marketing_campaign_id', 'customer_id', 'channel'], 'marketing_campaign_recipient_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_campaign_recipients');
        Schema::dropIfExists('marketing_campaigns');
        Schema::dropIfExists('marketing_consent_events');
    }
};
