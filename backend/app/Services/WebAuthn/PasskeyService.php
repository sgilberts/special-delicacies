<?php

namespace App\Services\WebAuthn;

use App\Mail\PasskeySecurityAlertMail;
use App\Models\AccountSecurityEvent;
use App\Models\Customer;
use App\Models\User;
use App\Models\WebAuthnChallenge;
use App\Models\WebAuthnCredential;
use App\Services\CompatiblePasswordHasher;
use App\Services\TwoFactor\TwoFactorService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ParagonIE\ConstantTime\Base64UrlSafe;

/**
 * Passkey lifecycle: enrollment, passwordless sign-in, device management and
 * the security trail behind them.
 *
 * The service only ever sees the public credential material the authenticator
 * returns. It never receives, derives or stores a private key, a fingerprint
 * template, a facial template or a device PIN.
 */
class PasskeyService
{
    public const GUARD_STAFF = 'staff';

    public const GUARD_CUSTOMER = 'customer';

    private const INVALID_CHALLENGE = 'This passkey request is invalid or has expired. Start again.';

    public function __construct(
        private readonly WebAuthnService $webauthn,
        private readonly TwoFactorService $twoFactor,
    ) {}

    /** @return list<array<string, mixed>> */
    public function listPasskeys(Model $account): array
    {
        return $account->passkeys()
            ->orderByDesc('id')
            ->get()
            ->map(fn (WebAuthnCredential $credential): array => $credential->devicePayload())
            ->all();
    }

    /** @return list<array<string, mixed>> */
    public function recentEvents(Model $account, int $limit = 12): array
    {
        return AccountSecurityEvent::query()
            ->when($account instanceof Customer, fn ($query) => $query->where('customer_id', $account->id))
            ->when($account instanceof User, fn ($query) => $query->where('user_id', $account->id))
            ->where('event', 'like', 'webauthn_%')
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get()
            ->map(fn (AccountSecurityEvent $event): array => [
                'event' => $event->event,
                'occurred_at' => optional($event->created_at)->toIso8601String(),
                'ip_address' => $event->ip_address,
                'metadata' => $event->metadata,
            ])->all();
    }

    /**
     * Start a registration ceremony for the signed-in account. The account is
     * taken from the session — never from the request body — so a credential can
     * only ever be attached to the account that is actually signed in.
     *
     * @return array{challenge: array<string, string>, options: array<string, mixed>}
     */
    public function beginRegistration(Model $account, Request $request): array
    {
        $this->reauthenticate($account, $request);

        $existing = $account->activePasskeys()->get();
        $maximum = (int) config('webauthn.max_credentials_per_account', 10);
        if ($existing->count() >= $maximum) {
            throw ValidationException::withMessages([
                'passkey' => ['You have reached the maximum number of registered passkeys. Remove one before adding another.'],
            ]);
        }

        $options = $this->webauthn->creationOptions($account, $existing);
        $challenge = $this->createChallenge(
            $account,
            $account->passkeyGuard(),
            WebAuthnChallenge::PURPOSE_REGISTRATION,
            $this->webauthn->optionsToJson($options),
            $account->passkeyUserHandle(),
            $request,
        );

        $this->record($account, 'webauthn_registration_challenge_started', $request);

        return ['challenge' => $challenge, 'options' => $this->webauthn->optionsToArray($options)];
    }

    /**
     * Verify the attestation and store the credential against the signed-in
     * account. The stored identity is the session's, never a submitted id.
     */
    public function completeRegistration(Model $account, Request $request): WebAuthnCredential
    {
        $validated = $request->validate([
            'challenge_id' => ['required', 'string', 'max:64'],
            'token' => ['required', 'string', 'max:128'],
            'label' => ['nullable', 'string', 'max:60'],
            'credential' => ['required', 'array'],
        ]);

        $challenge = $this->resolveChallenge(
            $validated['challenge_id'],
            $validated['token'],
            WebAuthnChallenge::PURPOSE_REGISTRATION,
            $account->passkeyGuard(),
        );

        if ($challenge->authenticatable_type !== $account->getMorphClass()
            || (int) $challenge->authenticatable_id !== (int) $account->getKey()) {
            $this->record($account, 'webauthn_credential_ownership_mismatch', $request);

            throw ValidationException::withMessages(['challenge' => [self::INVALID_CHALLENGE]]);
        }

        $options = $this->webauthn->creationOptionsFromJson($challenge->options);
        $publicKeyCredential = $this->webauthn->credentialFromArray($validated['credential']);

        try {
            $record = $this->webauthn->verifyRegistration($publicKeyCredential, $options);
        } catch (ValidationException $exception) {
            $this->failChallenge($challenge);
            $this->record($account, 'webauthn_registration_failed', $request);

            throw $exception;
        }

        // The credential must carry this account's user handle. A credential
        // created for another account can never be attached here.
        if (! hash_equals($account->passkeyUserHandle(), $record->userHandle)) {
            $this->failChallenge($challenge);
            $this->record($account, 'webauthn_credential_ownership_mismatch', $request);

            throw ValidationException::withMessages(['challenge' => [self::INVALID_CHALLENGE]]);
        }

        $credentialId = Base64UrlSafe::encodeUnpadded($record->publicKeyCredentialId);
        if (WebAuthnCredential::query()->where('credential_id', $credentialId)->exists()) {
            $this->failChallenge($challenge);
            $this->record($account, 'webauthn_duplicate_credential_rejected', $request);

            throw ValidationException::withMessages([
                'credential' => ['This passkey is already registered. Use a different device or remove the existing passkey first.'],
            ]);
        }

        $label = trim((string) ($validated['label'] ?? ''));

        $credential = DB::transaction(function () use ($account, $record, $credentialId, $label, $challenge, $request): WebAuthnCredential {
            $credential = WebAuthnCredential::query()->create([
                'public_id' => Str::random(40),
                'guard' => $account->passkeyGuard(),
                'authenticatable_type' => $account->getMorphClass(),
                'authenticatable_id' => $account->getKey(),
                'credential_id' => $credentialId,
                'user_handle' => $record->userHandle,
                'credential_record' => $this->webauthn->recordToJson($record),
                'attestation_type' => $record->attestationType,
                'aaguid' => $record->aaguid->toRfc4122(),
                'transports' => array_values($record->transports),
                'backup_eligible' => $record->backupEligible,
                'backup_status' => $record->backupStatus,
                'signature_counter' => $record->counter,
                'label' => $label !== '' ? $label : null,
                'created_ip' => $request->ip(),
            ]);

            $this->consumeChallenge($challenge);

            return $credential;
        });

        $this->record($account, 'webauthn_credential_registered', $request, metadata: [
            'credential' => $credential->public_id,
            'label' => $credential->label,
        ]);
        $this->notify($account, 'passkey_registered', ['device' => $credential->label]);

        return $credential;
    }

    /**
     * Start a sign-in ceremony. Without an identifier the ceremony is
     * discoverable: the authenticator chooses the passkey and the assertion
     * identifies the account. An identifier binds the ceremony to that account
     * so a credential from another account cannot be substituted.
     *
     * @return array{challenge: array<string, string>, options: array<string, mixed>}
     */
    public function beginAuthentication(string $guard, ?string $identifier, Request $request): array
    {
        $account = $this->findAccount($guard, $identifier);

        $allow = [];
        if ($account !== null) {
            foreach ($account->activePasskeys()->get() as $credential) {
                $allow[] = $this->webauthn->credentialDescriptor(
                    $credential->credential_id,
                    $credential->transports ?? [],
                );
            }
        }

        $options = $this->webauthn->requestOptions($allow);
        $challenge = $this->createChallenge(
            $account,
            $guard,
            WebAuthnChallenge::PURPOSE_AUTHENTICATION,
            $this->webauthn->optionsToJson($options),
            $account?->passkeyUserHandle(),
            $request,
        );

        if ($account !== null) {
            $this->record($account, 'webauthn_authentication_challenge_started', $request);
        }

        return ['challenge' => $challenge, 'options' => $this->webauthn->optionsToArray($options)];
    }

    /**
     * Verify an assertion and resolve the account it belongs to. No session is
     * issued here; the caller issues it through the existing session services.
     *
     * @return array{account: Model, credential: WebAuthnCredential, guard: string}
     */
    public function completeAuthentication(string $guard, Request $request): array
    {
        $validated = $request->validate([
            'challenge_id' => ['required', 'string', 'max:64'],
            'token' => ['required', 'string', 'max:128'],
            'credential' => ['required', 'array'],
        ]);

        $challenge = $this->resolveChallenge(
            $validated['challenge_id'],
            $validated['token'],
            WebAuthnChallenge::PURPOSE_AUTHENTICATION,
            $guard,
        );

        $publicKeyCredential = $this->webauthn->credentialFromArray($validated['credential']);
        $rawId = Base64UrlSafe::encodeUnpadded($publicKeyCredential->rawId);

        $stored = WebAuthnCredential::query()->where('credential_id', $rawId)->first();
        if ($stored === null) {
            $this->failChallenge($challenge);
            $this->record(null, 'webauthn_unknown_credential_rejected', $request);

            throw $this->authenticationRejected();
        }

        /** @var Model|null $account */
        $account = $stored->account;

        if ($account === null
            || $stored->guard !== $guard
            || $account->passkeyGuard() !== $guard) {
            $this->failChallenge($challenge);
            $this->record($account, 'webauthn_credential_ownership_mismatch', $request);

            throw $this->authenticationRejected();
        }

        if (! $stored->isActive()) {
            $this->failChallenge($challenge);
            $this->record($account, 'webauthn_revoked_credential_rejected', $request);

            throw $this->authenticationRejected();
        }

        if ($challenge->user_handle !== null && ! hash_equals($challenge->user_handle, $stored->user_handle)) {
            $this->failChallenge($challenge);
            $this->record($account, 'webauthn_credential_ownership_mismatch', $request);

            throw $this->authenticationRejected();
        }

        $options = $this->webauthn->requestOptionsFromJson($challenge->options);
        $record = $this->webauthn->recordFromJson($stored->credential_record);

        try {
            $updated = $this->webauthn->verifyAssertion($record, $publicKeyCredential, $options, $stored->user_handle);
        } catch (ValidationException $exception) {
            $this->failChallenge($challenge);
            $this->record($account, 'webauthn_authentication_failed', $request);

            throw $exception;
        }

        $stored->forceFill([
            'credential_record' => $this->webauthn->recordToJson($updated),
            'signature_counter' => $updated->counter,
            'backup_eligible' => $updated->backupEligible,
            'backup_status' => $updated->backupStatus,
            'last_used_at' => now(),
        ])->save();

        $this->consumeChallenge($challenge);
        $this->record($account, 'webauthn_authentication_succeeded', $request, metadata: [
            'credential' => $stored->public_id,
        ]);

        return ['account' => $account, 'credential' => $stored, 'guard' => $guard];
    }

    public function rename(Model $account, string $publicId, ?string $label, Request $request): WebAuthnCredential
    {
        // A label change is still a credential-management action: it needs the
        // same password (+ second factor when enrolled) proof as revocation, and
        // it is verified against the session's own account, never a submitted id.
        $this->reauthenticate($account, $request);

        $credential = $this->ownedCredential($account, $publicId);

        $label = $label !== null && trim($label) !== '' ? trim($label) : null;

        // A repeated identical request (double submit) changes nothing and must
        // not write a second audit event.
        if ($credential->label === $label) {
            return $credential;
        }

        $credential->forceFill(['label' => $label])->save();

        $this->record($account, 'webauthn_credential_renamed', $request, metadata: [
            'credential' => $credential->public_id,
            'label' => $credential->label,
        ]);

        return $credential;
    }

    public function revoke(Model $account, string $publicId, Request $request): WebAuthnCredential
    {
        $this->reauthenticate($account, $request);

        $credential = $this->ownedCredential($account, $publicId);
        $credential->forceFill([
            'revoked_at' => now(),
            'revoked_reason' => 'revoked_by_owner',
        ])->save();

        $this->record($account, 'webauthn_credential_revoked', $request, metadata: [
            'credential' => $credential->public_id,
            'label' => $credential->label,
        ]);
        $this->notify($account, 'passkey_revoked', ['device' => $credential->label]);

        return $credential;
    }

    public function revokeAll(Model $account, Request $request): int
    {
        $this->reauthenticate($account, $request);

        $revoked = $account->activePasskeys()->update([
            'revoked_at' => now(),
            'revoked_reason' => 'revoked_by_owner',
            'updated_at' => now(),
        ]);

        $this->record($account, 'webauthn_credentials_revoked_all', $request, metadata: ['count' => $revoked]);
        $this->notify($account, 'passkeys_revoked_all', ['count' => $revoked]);

        return (int) $revoked;
    }

    /**
     * Re-authenticate before a sensitive credential change: the account password
     * always, plus the existing second factor whenever the account has one.
     */
    public function reauthenticate(Model $account, Request $request): void
    {
        $validated = $request->validate([
            'password' => ['required', 'string'],
            'code' => ['nullable', 'string', 'max:16'],
            'recovery_code' => ['nullable', 'string', 'max:32'],
        ]);

        if (! app(CompatiblePasswordHasher::class)->check($validated['password'], (string) $account->getAttribute('password'))) {
            $this->record($account, 'webauthn_reauthentication_failed', $request, reason: 'password');

            throw ValidationException::withMessages(['password' => ['The password you entered is incorrect.']]);
        }

        if ($account->hasEnabledTwoFactor()) {
            if (empty($validated['code']) && empty($validated['recovery_code'])) {
                throw ValidationException::withMessages([
                    'code' => ['Enter the current code from your authenticator app to continue.'],
                ]);
            }

            $passed = ! empty($validated['recovery_code'])
                ? $this->twoFactor->useRecoveryCode($account, $validated['recovery_code'], $request)
                : $this->twoFactor->verifyTotp($account, $validated['code'], $request);

            if (! $passed) {
                $this->record($account, 'webauthn_reauthentication_failed', $request, reason: 'second_factor');

                throw ValidationException::withMessages(['code' => ['That authenticator or recovery code is not valid.']]);
            }
        }

        $this->record($account, 'webauthn_reauthentication_succeeded', $request);
    }

    /**
     * Whether the existing second factor still has to follow a verified passkey
     * for this audience. The approved policy is preserved unless the owner
     * explicitly recognises passkey user verification as the second factor.
     */
    public function staffSecondFactorStillRequired(User $user): bool
    {
        if (! $user->hasEnabledTwoFactor()) {
            return true;
        }

        return ! (bool) config('webauthn.staff_passkey_satisfies_mfa', false);
    }

    public function customerSecondFactorStillRequired(Customer $customer): bool
    {
        if (! $customer->hasEnabledTwoFactor()) {
            return false;
        }

        return ! (bool) config('webauthn.customer_passkey_satisfies_mfa', false);
    }

    public function record(
        ?Model $account,
        string $event,
        Request $request,
        ?string $reason = null,
        ?array $metadata = null,
    ): AccountSecurityEvent {
        return AccountSecurityEvent::query()->create([
            'customer_id' => $account instanceof Customer ? $account->id : null,
            'user_id' => $account instanceof User ? $account->id : null,
            'event' => $event,
            'reason' => $reason,
            'metadata' => $metadata,
            'channel' => 'webauthn',
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 500),
            'created_at' => now(),
        ]);
    }

    /** Notify the account owner through the existing mail infrastructure. */
    public function notify(Model $account, string $event, array $context = []): void
    {
        $email = trim((string) ($account->getAttribute('email') ?? ''));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        try {
            Mail::to($email)->send(new PasskeySecurityAlertMail($event, $context));
        } catch (\Throwable $exception) {
            Log::warning('Passkey security notification could not be delivered.', [
                'event' => $event,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /** @return array{challenge_id:string, token:string, expires_at:string} */
    private function createChallenge(
        ?Model $account,
        string $guard,
        string $purpose,
        string $optionsJson,
        ?string $userHandle,
        Request $request,
    ): array {
        if ($account !== null) {
            // A new ceremony supersedes any earlier pending ceremony for the
            // same account and purpose.
            WebAuthnChallenge::query()
                ->where('authenticatable_type', $account->getMorphClass())
                ->where('authenticatable_id', $account->getKey())
                ->where('purpose', $purpose)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);
        }

        $token = Str::random(64);

        $challenge = WebAuthnChallenge::query()->create([
            'public_id' => Str::random(40),
            'token_hash' => hash('sha256', $token),
            'guard' => $guard,
            'purpose' => $purpose,
            'authenticatable_type' => $account?->getMorphClass(),
            'authenticatable_id' => $account?->getKey(),
            'options' => $optionsJson,
            'user_handle' => $userHandle,
            'expires_at' => now()->addMinutes((int) config('webauthn.challenge_minutes', 5)),
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 255),
        ]);

        return [
            'challenge_id' => $challenge->public_id,
            'token' => $token,
            'expires_at' => $challenge->expires_at->toIso8601String(),
        ];
    }

    private function resolveChallenge(string $publicId, string $token, string $purpose, string $guard): WebAuthnChallenge
    {
        $challenge = WebAuthnChallenge::query()->where('public_id', $publicId)->first();

        if ($challenge === null
            || ! hash_equals($challenge->token_hash, hash('sha256', $token))
            || $challenge->purpose !== $purpose
            || $challenge->guard !== $guard
            || ! $challenge->isUsable()) {
            throw ValidationException::withMessages(['challenge' => [self::INVALID_CHALLENGE]]);
        }

        return $challenge;
    }

    private function failChallenge(WebAuthnChallenge $challenge): void
    {
        $attempts = (int) $challenge->failed_attempts + 1;
        $challenge->forceFill([
            'failed_attempts' => $attempts,
            'consumed_at' => $attempts >= (int) config('webauthn.max_attempts', 5) ? now() : null,
        ])->save();
    }

    private function consumeChallenge(WebAuthnChallenge $challenge): void
    {
        $challenge->forceFill(['consumed_at' => now()])->save();
    }

    private function ownedCredential(Model $account, string $publicId): WebAuthnCredential
    {
        $credential = $account->passkeys()->where('public_id', $publicId)->first();

        if ($credential === null) {
            abort(404, 'That passkey was not found on this account.');
        }

        return $credential;
    }

    private function findAccount(string $guard, ?string $identifier): ?Model
    {
        $identifier = trim((string) $identifier);
        if ($identifier === '') {
            return null;
        }

        if ($guard === self::GUARD_CUSTOMER) {
            return str_contains($identifier, '@')
                ? Customer::query()->where('email', mb_strtolower($identifier))->first()
                : Customer::query()->where('phone', $identifier)->first();
        }

        return User::query()->where('email', mb_strtolower($identifier))->first();
    }

    private function authenticationRejected(): ValidationException
    {
        return ValidationException::withMessages([
            'credential' => ['That passkey could not be used to sign in. Try again, or sign in with your password.'],
        ]);
    }
}
