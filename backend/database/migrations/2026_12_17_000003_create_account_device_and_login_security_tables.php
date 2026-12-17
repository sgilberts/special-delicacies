<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Login devices, sessions, events, alerts, blocking and confirmation links.
 *
 * Additive only: existing session and token records are untouched. A physical
 * device record is separate from an authentication session, which is separate
 * from a login event, so one device can hold several sessions and every login
 * attempt keeps its own auditable row. Nothing here stores a password, a TOTP
 * secret, a recovery code or a passkey private key.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A device the account has signed in from. The recognition identifier is
        // stored as a SHA-256 hash; the plaintext value lives only in the
        // account's HttpOnly cookie.
        Schema::create('account_devices', function (Blueprint $table): void {
            $table->id();
            $table->string('authenticatable_type', 191);
            $table->unsignedBigInteger('authenticatable_id');
            $table->char('device_key', 64);
            $table->string('label', 60)->nullable();
            $table->string('device_category', 20)->default('unknown');
            $table->string('os_family', 20)->default('unknown');
            $table->string('os_version', 40)->nullable();
            $table->string('browser_family', 30)->default('unknown');
            $table->string('browser_version', 40)->nullable();
            $table->string('browser_engine', 20)->nullable();
            $table->string('client_type', 20)->default('web');
            $table->string('app_name', 60)->nullable();
            $table->string('app_version', 40)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('recognized_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoke_reason', 120)->nullable();
            $table->timestamps();

            $table->unique(
                ['authenticatable_type', 'authenticatable_id', 'device_key'],
                'account_devices_account_key_unique'
            );
            $table->index(
                ['authenticatable_type', 'authenticatable_id', 'last_seen_at'],
                'account_devices_account_seen_index'
            );
        });

        // One authentication session: the link between an account, a device and
        // the Sanctum token that actually authorises requests.
        Schema::create('account_login_sessions', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->string('authenticatable_type', 191);
            $table->unsignedBigInteger('authenticatable_id');
            $table->foreignId('account_device_id')->nullable()
                ->constrained('account_devices')->nullOnDelete();
            $table->unsignedBigInteger('personal_access_token_id')->nullable()->unique();
            $table->string('auth_method', 30)->default('password');
            $table->boolean('mfa_satisfied')->default(false);
            $table->boolean('remember_me')->default(false);
            $table->boolean('passkey_used')->default(false);
            $table->timestamp('authenticated_at');
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->char('geo_country_code', 2)->nullable();
            $table->string('geo_country', 80)->nullable();
            $table->string('geo_region', 120)->nullable();
            $table->string('geo_city', 120)->nullable();
            $table->decimal('geo_latitude', 10, 7)->nullable();
            $table->decimal('geo_longitude', 10, 7)->nullable();
            $table->unsignedTinyInteger('geo_confidence')->nullable();
            $table->string('geo_provider', 40)->nullable();
            $table->string('risk_level', 12)->default('low');
            $table->json('risk_signals')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoke_reason', 120)->nullable();
            $table->unsignedBigInteger('revoked_by_user_id')->nullable();
            $table->timestamps();

            $table->foreign('personal_access_token_id')
                ->references('id')->on('personal_access_tokens')->nullOnDelete();
            $table->index(
                ['authenticatable_type', 'authenticatable_id', 'revoked_at'],
                'account_sessions_account_active_index'
            );
            $table->index(['account_device_id', 'revoked_at'], 'account_sessions_device_index');
            $table->index('last_activity_at', 'account_sessions_activity_index');
        });

        // Every login attempt, successful or not, with the risk classification
        // and the account holder's was-this-you response.
        Schema::create('account_login_events', function (Blueprint $table): void {
            $table->id();
            $table->string('authenticatable_type', 191)->nullable();
            $table->unsignedBigInteger('authenticatable_id')->nullable();
            $table->unsignedBigInteger('account_device_id')->nullable();
            $table->unsignedBigInteger('account_login_session_id')->nullable();
            $table->string('attempted_identifier', 191)->nullable();
            $table->string('result', 10);
            $table->string('failure_reason', 60)->nullable();
            $table->string('auth_method', 30)->nullable();
            $table->string('device_category', 20)->nullable();
            $table->string('os_family', 20)->nullable();
            $table->string('browser_family', 30)->nullable();
            $table->string('client_type', 20)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->char('geo_country_code', 2)->nullable();
            $table->string('geo_country', 80)->nullable();
            $table->string('geo_region', 120)->nullable();
            $table->string('geo_city', 120)->nullable();
            $table->decimal('geo_latitude', 10, 7)->nullable();
            $table->decimal('geo_longitude', 10, 7)->nullable();
            $table->unsignedTinyInteger('geo_confidence')->nullable();
            $table->string('geo_provider', 40)->nullable();
            $table->boolean('is_new_device')->default(false);
            $table->string('risk_level', 12)->default('low');
            $table->json('risk_signals')->nullable();
            $table->string('confirmation_status', 20)->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->string('confirmation_method', 30)->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(
                ['authenticatable_type', 'authenticatable_id', 'occurred_at'],
                'account_login_events_account_time_index'
            );
            $table->index(['result', 'occurred_at'], 'account_login_events_result_index');
            $table->index('account_device_id', 'account_login_events_device_index');
            $table->index('ip_address', 'account_login_events_ip_index');
        });

        // A security alert raised for an account: new device, suspicious login,
        // impossible travel, blocked-device attempt and so on.
        Schema::create('account_security_alerts', function (Blueprint $table): void {
            $table->id();
            $table->string('authenticatable_type', 191);
            $table->unsignedBigInteger('authenticatable_id');
            $table->foreignId('account_login_event_id')->nullable()
                ->constrained('account_login_events')->nullOnDelete();
            $table->foreignId('account_device_id')->nullable()
                ->constrained('account_devices')->nullOnDelete();
            $table->string('type', 40);
            $table->string('risk_level', 12)->default('low');
            $table->string('title', 160);
            $table->text('message')->nullable();
            $table->string('status', 20)->default('open');
            $table->timestamp('notified_at')->nullable();
            $table->string('notification_error', 255)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->unsignedBigInteger('reviewed_by_user_id')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamps();

            $table->unique(['account_login_event_id', 'type'], 'account_alerts_event_type_unique');
            $table->index(
                ['authenticatable_type', 'authenticatable_id', 'status', 'created_at'],
                'account_alerts_account_status_index'
            );
            $table->index(['type', 'created_at'], 'account_alerts_type_index');
        });

        // An account-scoped device block. A block never becomes a global
        // hardware blacklist and never erases the device's history.
        Schema::create('account_blocked_devices', function (Blueprint $table): void {
            $table->id();
            $table->string('authenticatable_type', 191);
            $table->unsignedBigInteger('authenticatable_id');
            $table->foreignId('account_device_id')->constrained('account_devices')->cascadeOnDelete();
            $table->string('reason', 255)->nullable();
            $table->string('blocked_by_type', 20)->default('account');
            $table->unsignedBigInteger('blocked_by_user_id')->nullable();
            $table->timestamp('blocked_at');
            $table->timestamp('unblocked_at')->nullable();
            $table->unsignedBigInteger('unblocked_by_user_id')->nullable();
            $table->string('unblock_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['account_device_id', 'unblocked_at'], 'account_blocked_devices_active_index');
            $table->index(
                ['authenticatable_type', 'authenticatable_id', 'unblocked_at'],
                'account_blocked_devices_account_index'
            );
        });

        // Single-use, time-limited "was this you?" action tokens. Only a hash is
        // stored and redeeming one never creates an authenticated session.
        Schema::create('account_security_confirmations', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->char('token_hash', 64);
            $table->string('authenticatable_type', 191);
            $table->unsignedBigInteger('authenticatable_id');
            $table->foreignId('account_login_event_id')->constrained('account_login_events')->cascadeOnDelete();
            $table->string('purpose', 30)->default('login_confirmation');
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->string('action', 20)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();

            $table->index('account_login_event_id', 'account_confirmations_event_index');
            $table->index(['expires_at', 'used_at'], 'account_confirmations_expiry_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_security_confirmations');
        Schema::dropIfExists('account_blocked_devices');
        Schema::dropIfExists('account_security_alerts');
        Schema::dropIfExists('account_login_events');
        Schema::dropIfExists('account_login_sessions');
        Schema::dropIfExists('account_devices');
    }
};
