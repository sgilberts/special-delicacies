<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One enrollment record per customer or staff account. The authenticator
        // secret is stored through Laravel's encrypted cast, so the column holds
        // ciphertext only; a pending (unconfirmed) secret never activates 2FA.
        Schema::create('two_factor_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('authenticatable_type', 191);
            $table->unsignedBigInteger('authenticatable_id');
            $table->text('secret');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->unsignedBigInteger('last_used_counter')->nullable();
            $table->timestamps();

            $table->unique(['authenticatable_type', 'authenticatable_id'], 'two_factor_settings_account_unique');
        });

        // Recovery codes are single-use. Only a SHA-256 hash of each code is
        // stored, so the plaintext codes exist only in the generation response.
        Schema::create('two_factor_recovery_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('two_factor_setting_id')->constrained('two_factor_settings')->cascadeOnDelete();
            $table->char('code_hash', 64);
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->index(['two_factor_setting_id', 'used_at'], 'two_factor_recovery_available');
        });

        // Pending login and enrollment challenges. The opaque token is returned
        // once and only its hash is stored; the row is single purpose, expires
        // quickly and records failed attempts so it can be locked out.
        Schema::create('two_factor_challenges', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 64)->unique();
            $table->char('token_hash', 64);
            $table->string('authenticatable_type', 191);
            $table->unsignedBigInteger('authenticatable_id');
            $table->string('purpose', 20);
            $table->unsignedTinyInteger('failed_attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamps();

            $table->index(['authenticatable_type', 'authenticatable_id', 'purpose'], 'two_factor_challenge_account');
            $table->index(['expires_at', 'consumed_at'], 'two_factor_challenge_expiry');
        });

        // Remembered browsers. The selector identifies the row, the hashed
        // validator proves possession; the plaintext value lives only in an
        // HttpOnly cookie.
        Schema::create('two_factor_trusted_devices', function (Blueprint $table): void {
            $table->id();
            $table->string('authenticatable_type', 191);
            $table->unsignedBigInteger('authenticatable_id');
            $table->char('selector', 32)->unique();
            $table->char('token_hash', 64);
            $table->string('label', 80)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['authenticatable_type', 'authenticatable_id'], 'two_factor_device_account');
        });

        // Reuse the existing security event stream for 2FA audit history, adding
        // the acting administrator and reason required for administrative
        // recovery and other security-sensitive actions.
        Schema::table('account_security_events', function (Blueprint $table): void {
            $table->foreignId('actor_user_id')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
            $table->string('reason', 255)->nullable()->after('event');
            $table->json('metadata')->nullable()->after('reason');
        });
    }

    public function down(): void
    {
        Schema::table('account_security_events', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('actor_user_id');
            $table->dropColumn(['reason', 'metadata']);
        });

        Schema::dropIfExists('two_factor_trusted_devices');
        Schema::dropIfExists('two_factor_challenges');
        Schema::dropIfExists('two_factor_recovery_codes');
        Schema::dropIfExists('two_factor_settings');
    }
};
