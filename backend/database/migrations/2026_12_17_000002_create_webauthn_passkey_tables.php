<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A registered WebAuthn credential. Only the public key material the
        // authenticator returned is stored — never a private key, a fingerprint
        // template or a facial template. Those never leave the device.
        Schema::create('webauthn_credentials', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 64)->unique();
            // 'staff' or 'customer': the owning guard, so a credential can never
            // be presented on the other surface.
            $table->string('guard', 20);
            $table->string('authenticatable_type', 191);
            $table->unsignedBigInteger('authenticatable_id');
            // Base64url raw credential ID. Globally unique: one authenticator
            // credential belongs to exactly one account.
            $table->string('credential_id', 255)->unique();
            // Opaque, stable per-account user handle sent to the authenticator.
            $table->char('user_handle', 64);
            // Serialised CredentialRecord (public key, AAGUID, trust path, …).
            $table->longText('credential_record');
            $table->string('attestation_type', 40)->nullable();
            $table->string('aaguid', 36)->nullable();
            $table->json('transports')->nullable();
            $table->boolean('backup_eligible')->nullable();
            $table->boolean('backup_status')->nullable();
            $table->unsignedBigInteger('signature_counter')->default(0);
            $table->string('label', 80)->nullable();
            $table->string('created_ip', 45)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['guard', 'authenticatable_type', 'authenticatable_id'], 'webauthn_credential_account');
            $table->index('user_handle', 'webauthn_credential_user_handle');
            $table->index('revoked_at', 'webauthn_credential_active');
        });

        // Pending registration and authentication ceremonies. The opaque token
        // is returned once and only its hash is stored; the row is single
        // purpose, expires quickly and records failed attempts.
        Schema::create('webauthn_challenges', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 64)->unique();
            $table->char('token_hash', 64);
            $table->string('guard', 20);
            $table->string('purpose', 20);
            $table->string('authenticatable_type', 191)->nullable();
            $table->unsignedBigInteger('authenticatable_id')->nullable();
            // Serialised PublicKeyCredentialCreationOptions/RequestOptions.
            $table->longText('options');
            $table->char('user_handle', 64)->nullable();
            $table->unsignedTinyInteger('failed_attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamps();

            $table->index(['guard', 'purpose'], 'webauthn_challenge_guard');
            $table->index(['expires_at', 'consumed_at'], 'webauthn_challenge_expiry');
        });

        // Stable, unguessable user handle per account. Generated on first use and
        // stored, so a passkey keeps resolving to its account across restarts and
        // key rotations.
        Schema::table('users', function (Blueprint $table): void {
            $table->char('passkey_user_handle', 64)->nullable()->unique();
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->char('passkey_user_handle', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropUnique(['passkey_user_handle']);
            $table->dropColumn('passkey_user_handle');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['passkey_user_handle']);
            $table->dropColumn('passkey_user_handle');
        });

        Schema::dropIfExists('webauthn_challenges');
        Schema::dropIfExists('webauthn_credentials');
    }
};
