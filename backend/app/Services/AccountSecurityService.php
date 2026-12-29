<?php

namespace App\Services;

use App\Contracts\ReportsProviderReference;
use App\Contracts\SmsOtpDelivery;
use App\Events\ProfileRecordUpdated;
use App\Exceptions\OtpDeliveryUnavailable;
use App\Exceptions\OtpCooldownActive;
use App\Mail\AccountOtpMail;
use App\Mail\PasswordRecoveryMail;
use App\Models\AccountSecurityChallenge;
use App\Models\AccountSecurityEvent;
use App\Models\Customer;
use App\Models\User;
use App\Services\Communication\CommunicationDeliveryLogger;
use App\Services\Communication\CommunicationSettings;
use App\Services\Sms\ConfiguredSmsOtpDelivery;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AccountSecurityService
{
    /** How long a verified PIN authorises choosing the new password. */
    public const RESET_TRANSACTION_MINUTES = 10;

    /**
     * Last-resort duplicate-send guard for recovery challenges. The user-facing
     * cooldown is PasswordRecoveryLimiter; this stays shorter so a resend that
     * the limiter allows is never silently dropped here.
     */
    private const RECOVERY_DUPLICATE_GUARD_SECONDS = 45;

    private const INVALID_PIN = 'That PIN is incorrect or has expired. Check the newest message, or request a new PIN.';

    public function __construct(
        private readonly SmsOtpDelivery $sms,
        private readonly CommunicationSettings $communication,
        private readonly CommunicationDeliveryLogger $deliveries,
    ) {}

    public function requestVerification(Customer|User $account, string $channel, Request $request): string
    {
        if (! in_array($channel, ['phone', 'email'], true)) {
            throw ValidationException::withMessages(['channel' => ['This verification channel is not available for the account.']]);
        }
        $recipient = $channel === 'phone' ? GhanaPhoneNumber::normalize((string) $account->phone) : mb_strtolower(trim((string) $account->email));
        if ($recipient === '') throw ValidationException::withMessages([$channel => ['Add a valid contact detail before requesting verification.']]);
        if ($channel === 'email' && ! filter_var($recipient, FILTER_VALIDATE_EMAIL)) throw ValidationException::withMessages(['email' => ['Add a valid email address before requesting verification.']]);
        $verifiedField = $channel.'_verified_at';
        if ($account->{$verifiedField}) throw ValidationException::withMessages([$channel => ['This contact detail is already verified.']]);
        if ($channel === 'phone') app(PhoneOwnership::class)->assertNotVerifiedElsewhere($account::class, $recipient, $account->id);

        $code = (string) random_int(100000, 999999);
        $challenge = $this->createChallenge($account, 'verification', $channel, $recipient, Hash::make($code));
        try {
            $this->deliverOtp($channel, $recipient, $code, $channel === 'phone' ? 'verify your phone number' : 'verify your email address');
            $challenge->forceFill(['sent_at' => now()])->save();
            $this->event($account, $channel.'_verification_requested', $channel, $request);
            return $challenge->public_id;
        } catch (\Throwable $exception) {
            $challenge->forceFill(['consumed_at' => now()])->save();
            $this->event($account, 'verification_delivery_unavailable', $channel, $request);
            if ($exception instanceof OtpDeliveryUnavailable) throw $exception;
            throw new OtpDeliveryUnavailable('Verification delivery is unavailable.');
        }
    }

    public function verifyContact(Customer|User $account, string $channel, string $challengeId, string $code, Request $request): void
    {
        $check = fn (): bool => DB::transaction(function () use ($account, $channel, $challengeId, $code, $request): bool {
            $challenge = $this->lockedChallenge($challengeId);
            // Staff may have changed the contact detail since this page loaded;
            // a code only ever verifies the detail it was sent to.
            $account->newQuery()->whereKey($account->getKey())->lockForUpdate()->value('id');
            $account->refresh();
            $this->assertChallenge($challenge, $account, 'verification', $channel);
            if (! app(CompatiblePasswordHasher::class)->check($code, $challenge->secret_hash)) {
                $this->failedAttempt($challenge);
                $this->event($account, 'verification_code_rejected', $channel, $request);
                return false;
            }
            $challenge->forceFill(['consumed_at' => now()])->save();
            $account->forceFill([$channel.'_verified_at' => now()])->save();
            $this->event($account, $channel.'_verified', $channel, $request);
            return true;
        }, 3);
        $verified = $channel === 'phone'
            ? app(PhoneOwnership::class)->verify($account::class, (string) $account->phone, $account->id, $check)
            : $check();
        if ($verified) ProfileRecordUpdated::announce($account);
        if (! $verified) throw ValidationException::withMessages(['code' => ['The verification code is invalid or expired.']]);
    }

    public function requestEmailPasswordReset(string $accountType, string $email, Request $request): void
    {
        $email = mb_strtolower(trim($email));
        $account = $this->recoveryAccount($accountType, 'email', $email);
        if (! $account || ! filter_var($email, FILTER_VALIDATE_EMAIL)) return;

        $plan = $this->communication->recoveryChannels($account, 'email');
        if (! $plan['email'] && ! $plan['sms']) {
            $this->event($account, 'password_recovery_channel_unavailable', null, $request);
            return;
        }

        $expiry = $this->communication->otpExpiryMinutes();
        $code = (string) random_int(100000, 999999);
        $rawToken = Str::random(64);
        try {
            $challenge = $this->createChallenge($account, 'password_recovery', 'email', $email, Hash::make($rawToken), $expiry, Hash::make($code));
        } catch (\Throwable) {
            return;
        }
        $base = rtrim((string) config('app.frontend_url', config('app.url')), '/');
        $path = $accountType === 'customer' ? '/account/password/reset' : '/admin/password/reset';
        $link = $base.$path.'?challenge='.$challenge->public_id.'&token='.urlencode($rawToken);

        $delivered = false;
        if ($plan['email']) {
            try {
                $this->deliverEmail($email, new PasswordRecoveryMail($link, $code, $expiry, $challenge->public_id));
                $this->deliveries->record('email', $this->emailProviderLabel(), 'password_recovery', $email, 'accepted');
                $delivered = true;
            } catch (\Throwable) {
                $this->deliveries->record('email', $this->emailProviderLabel(), 'password_recovery', $email, 'failed', 'delivery_failed');
                $this->event($account, 'password_recovery_delivery_unavailable', 'email', $request);
            }
        }
        if ($plan['sms'] && $this->sendRecoverySms($account, $code, $challenge, $request)) {
            $delivered = true;
        }

        if ($delivered) {
            $challenge->forceFill(['sent_at' => now()])->save();
            $this->event($account, 'password_recovery_requested', $plan['email'] ? 'email' : 'sms', $request);
        } else {
            $challenge->forceFill(['consumed_at' => now()])->save();
        }
    }

    public function requestPhonePasswordReset(string $accountType, string $phone, Request $request): void
    {
        try {
            $normalized = GhanaPhoneNumber::normalize($phone);
        } catch (ValidationException) {
            return;
        }
        $account = $this->recoveryAccount($accountType, 'phone', $normalized);
        if (! $account) return;

        $plan = $this->communication->recoveryChannels($account, 'phone');
        if (! $plan['email'] && ! $plan['sms']) {
            $this->event($account, 'password_recovery_channel_unavailable', null, $request);
            return;
        }

        $expiry = $this->communication->otpExpiryMinutes();
        $code = (string) random_int(100000, 999999);
        try {
            $challenge = $this->createChallenge($account, 'password_recovery', 'phone', $normalized, Hash::make($code), $expiry);
        } catch (\Throwable) {
            return;
        }

        $delivered = false;
        if ($plan['sms'] && $this->sendRecoverySms($account, $code, $challenge, $request)) {
            $delivered = true;
        }
        if ($plan['email']) {
            $email = mb_strtolower(trim((string) $account->email));
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                try {
                    // The code was delivered by phone; the email repeats it for
                    // administrators who configured both channels.
                    $this->deliverEmail($email, new PasswordRecoveryMail(null, $code, $expiry, $challenge->public_id));
                    $this->deliveries->record('email', $this->emailProviderLabel(), 'password_recovery', $email, 'accepted');
                    $delivered = true;
                } catch (\Throwable) {
                    $this->deliveries->record('email', $this->emailProviderLabel(), 'password_recovery', $email, 'failed', 'delivery_failed');
                    $this->event($account, 'password_recovery_delivery_unavailable', 'email', $request);
                }
            }
        }

        if ($delivered) {
            $challenge->forceFill(['sent_at' => now()])->save();
            $this->event($account, 'password_recovery_requested', $plan['sms'] ? 'phone' : 'email', $request);
        } else {
            $challenge->forceFill(['consumed_at' => now()])->save();
        }
    }

    public function resetWithEmailToken(string $accountType, string $challengeId, string $token, string $password, Request $request): void
    {
        $completed = DB::transaction(function () use ($accountType, $challengeId, $token, $password, $request): bool {
            $challenge = $this->lockedChallenge($challengeId);
            $account = $this->accountFromChallenge($challenge, $accountType);
            // The token is either the emailed link token or the one issued after
            // a verified PIN, so a phone recovery completes here as well.
            $channel = $challenge->channel === 'phone' ? 'phone' : 'email';
            $this->assertChallenge($challenge, $account, 'password_recovery', $channel);
            if (! app(CompatiblePasswordHasher::class)->check($token, $challenge->secret_hash)) {
                $this->failedAttempt($challenge);
                $this->event($account, 'password_recovery_token_rejected', $channel, $request);
                return false;
            }
            $this->completePasswordReset($account, $challenge, $password, $request, $channel);
            return true;
        }, 3);
        if (! $completed) throw ValidationException::withMessages(['token' => ['The password reset link is invalid or expired.']]);
    }

    /**
     * Exchange a correct six-digit PIN for a short-lived reset transaction.
     *
     * The PIN is spent on success: its hash and the emailed link token are both
     * replaced by a fresh random token, so neither can be redeemed afterwards.
     * Every failure (unknown account, wrong, expired, reused or exhausted PIN)
     * returns one identical error, so the endpoint cannot confirm an account.
     *
     * @return array{challenge_id: string, token: string, expires_in: int}
     */
    public function verifyRecoveryPin(string $accountType, string $channel, string $identifier, string $code, Request $request): array
    {
        $result = DB::transaction(function () use ($accountType, $channel, $identifier, $code, $request): ?array {
            $account = $this->recoveryAccount($accountType, $channel, $identifier);
            $challenge = $account === null ? null : AccountSecurityChallenge::query()
                ->where($account instanceof Customer ? 'customer_id' : 'user_id', $account->id)
                ->where('purpose', 'password_recovery')
                ->where('channel', $channel)
                ->whereNull('consumed_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();
            if ($challenge === null) {
                // Spend comparable time so a missing account is not faster.
                Hash::make($code);
                return null;
            }

            try {
                $this->assertChallenge($challenge, $account, 'password_recovery', $channel);
            } catch (ValidationException) {
                return null;
            }

            // Email challenges keep the PIN beside the link token; phone
            // challenges have no link, so the PIN is the secret itself.
            $pinHash = $channel === 'email' ? $challenge->otp_hash : $challenge->secret_hash;
            if ($pinHash === null || ! app(CompatiblePasswordHasher::class)->check($code, $pinHash)) {
                $this->failedAttempt($challenge);
                $this->event($account, 'password_recovery_code_rejected', $channel, $request);
                return null;
            }

            $token = Str::random(64);
            $challenge->forceFill([
                'secret_hash' => Hash::make($token),
                'otp_hash' => null,
                'failed_attempts' => 0,
                'expires_at' => now()->addMinutes(self::RESET_TRANSACTION_MINUTES),
            ])->save();
            $this->event($account, 'password_recovery_code_verified', $channel, $request);

            return [
                'challenge_id' => $challenge->public_id,
                'token' => $token,
                'expires_in' => self::RESET_TRANSACTION_MINUTES * 60,
            ];
        }, 3);

        if ($result === null) throw ValidationException::withMessages(['code' => [self::INVALID_PIN]]);

        return $result;
    }

    /**
     * False only when no recovery message could reach anyone (the mailer is not
     * configured). It never depends on the address, so it reveals no account.
     */
    public function emailRecoveryAvailable(): bool
    {
        return $this->mailerCanDeliver()
            || ($this->communication->hasStoredSettings() && $this->communication->smsEnabled());
    }

    /** The one active account a recovery identifier resolves to, if any. */
    private function recoveryAccount(string $accountType, string $channel, string $identifier): Customer|User|null
    {
        $model = $accountType === 'staff' ? User::class : Customer::class;
        if ($channel === 'email') {
            return $model::query()->where('is_active', true)->where('email', mb_strtolower(trim($identifier)))->first();
        }

        // Normalized phone formats can collide even when the stored strings differ.
        // Refuse recovery when the number cannot be tied to exactly one account.
        $accounts = app(PhoneOwnership::class)->matching($model, $identifier)
            ->where('is_active', true)
            ->limit(2)
            ->get();

        return $accounts->count() === 1 ? $accounts->first() : null;
    }

    /**
     * Complete an email recovery request with the six-digit code that was
     * delivered by email and/or SMS, instead of the emailed link token.
     */
    public function resetWithEmailCode(string $accountType, string $challengeId, string $code, string $password, Request $request): void
    {
        $completed = DB::transaction(function () use ($accountType, $challengeId, $code, $password, $request): bool {
            $challenge = $this->lockedChallenge($challengeId);
            $account = $this->accountFromChallenge($challenge, $accountType);
            $this->assertChallenge($challenge, $account, 'password_recovery', 'email');
            if ($challenge->otp_hash === null || ! app(CompatiblePasswordHasher::class)->check($code, $challenge->otp_hash)) {
                $this->failedAttempt($challenge);
                $this->event($account, 'password_recovery_code_rejected', 'email', $request);
                return false;
            }
            $this->completePasswordReset($account, $challenge, $password, $request, 'email');
            return true;
        }, 3);
        if (! $completed) throw ValidationException::withMessages(['code' => ['The verification code is invalid or expired.']]);
    }

    public function resetCustomerWithPhoneOtp(string $challengeId, string $code, string $password, Request $request): void
    {
        $this->resetWithPhoneOtp('customer', $challengeId, $code, $password, $request);
    }

    public function resetStaffWithPhoneOtp(string $challengeId, string $code, string $password, Request $request): void
    {
        $this->resetWithPhoneOtp('staff', $challengeId, $code, $password, $request);
    }

    private function resetWithPhoneOtp(string $accountType, string $challengeId, string $code, string $password, Request $request): void
    {
        $completed = DB::transaction(function () use ($accountType, $challengeId, $code, $password, $request): bool {
            $challenge = $this->lockedChallenge($challengeId);
            $account = $this->accountFromChallenge($challenge, $accountType);
            $this->assertChallenge($challenge, $account, 'password_recovery', 'phone');
            if (! app(CompatiblePasswordHasher::class)->check($code, $challenge->secret_hash)) {
                $this->failedAttempt($challenge);
                $this->event($account, 'password_recovery_code_rejected', 'phone', $request);
                return false;
            }
            $this->completePasswordReset($account, $challenge, $password, $request, 'phone');
            return true;
        }, 3);
        if (! $completed) throw ValidationException::withMessages(['code' => ['The verification code is invalid or expired.']]);
    }

    private function createChallenge(Customer|User $account, string $purpose, string $channel, string $recipient, string $hash, int $expiresMinutes = 10, ?string $otpHash = null): AccountSecurityChallenge
    {
        $accountQuery = AccountSecurityChallenge::query()->where('purpose', $purpose)->where('channel', $channel)->where('created_at', '>=', now()->subSeconds($purpose === 'password_recovery' ? self::RECOVERY_DUPLICATE_GUARD_SECONDS : 60));
        $account instanceof Customer ? $accountQuery->where('customer_id', $account->id) : $accountQuery->where('user_id', $account->id);
        if ($accountQuery->exists()) throw new OtpCooldownActive('Please wait before requesting another code.');

        // A new recovery request invalidates any earlier unused challenge for
        // the same account, so only the newest code can be redeemed.
        $previous = AccountSecurityChallenge::query()->where('purpose', $purpose)->whereNull('consumed_at');
        $account instanceof Customer ? $previous->where('customer_id', $account->id) : $previous->where('user_id', $account->id);
        $previous->update(['consumed_at' => now()]);

        return AccountSecurityChallenge::query()->create([
            'public_id' => bin2hex(random_bytes(24)),
            'customer_id' => $account instanceof Customer ? $account->id : null,
            'user_id' => $account instanceof User ? $account->id : null,
            'purpose' => $purpose, 'channel' => $channel,
            'recipient_hash' => hash('sha256', mb_strtolower(trim($recipient))), 'secret_hash' => $hash,
            'otp_hash' => $otpHash,
            'expires_at' => now()->addMinutes($expiresMinutes),
        ]);
    }

    /**
     * Deliver a recovery code by SMS through the administrator's selected
     * provider, recording the outcome without the code or the full number.
     */
    private function sendRecoverySms(Customer|User $account, string $code, AccountSecurityChallenge $challenge, Request $request): bool
    {
        try {
            $phone = GhanaPhoneNumber::normalize((string) $account->phone);
        } catch (\Throwable) {
            return false;
        }

        $minutes = $this->communication->otpExpiryMinutes();
        // The name in the message is the administrator's saved restaurant name,
        // never a copy held by this service. The sender ID itself is fixed by
        // the SMS provider and cannot be changed per message.
        $message = 'Your '.$this->brandName().' password reset code is '.$code
            .'. It expires in '.$minutes.' minutes. Request reference: '.$challenge->public_id
            .'. If you did not request this, ignore this message.';
        try {
            $this->sms->send($phone, $message);
            $provider = $this->sms instanceof ConfiguredSmsOtpDelivery ? $this->sms->providerName() : 'sms';
            $reference = $this->sms instanceof ReportsProviderReference ? $this->sms->providerReference() : null;
            $this->deliveries->record('sms', $provider, 'password_recovery', $phone, 'accepted', null, $reference);
            return true;
        } catch (\Throwable) {
            $provider = $this->sms instanceof ConfiguredSmsOtpDelivery ? $this->sms->providerName() : 'sms';
            $this->deliveries->record('sms', $provider, 'password_recovery', $phone, 'failed', 'delivery_failed');
            $this->event($account, 'password_recovery_delivery_unavailable', 'sms', $request);
            return false;
        }
    }

    private function emailProviderLabel(): string
    {
        return (string) config('mail.default') === 'smtp' ? 'smtp' : 'mail';
    }

    /** The saved restaurant name, used in SMS bodies the provider cannot brand. */
    private function brandName(): string
    {
        return app(RestaurantBranding::class)->name();
    }

    private function deliverOtp(string $channel, string $recipient, string $code, string $purpose, ?string $challengeId = null): void
    {
        if ($channel === 'phone') {
            $message = 'Your '.$this->brandName().' code is '.$code.'. It expires in 10 minutes.';
            if ($challengeId !== null) $message .= ' Request reference: '.$challengeId.'.';
            $this->sms->send($recipient, $message);
            return;
        }
        $this->deliverEmail($recipient, new AccountOtpMail($code, $purpose));
    }

    private function deliverEmail(string $recipient, object $mail): void
    {
        if (! $this->mailerCanDeliver()) {
            throw new OtpDeliveryUnavailable('Email delivery is not configured for secure account messages.');
        }
        Mail::to($recipient)->send($mail);
    }

    private function mailerCanDeliver(): bool
    {
        $driver = (string) config('mail.default');

        return $driver !== 'log' && ($driver !== 'array' || app()->environment('testing'));
    }

    private function lockedChallenge(string $challengeId): AccountSecurityChallenge
    {
        return AccountSecurityChallenge::query()->where('public_id', $challengeId)->lockForUpdate()->firstOrFail();
    }

    private function assertChallenge(AccountSecurityChallenge $challenge, Customer|User $account, string $purpose, string $channel): void
    {
        $matches = $account instanceof Customer
            ? (int) $challenge->customer_id === (int) $account->id && $challenge->user_id === null
            : (int) $challenge->user_id === (int) $account->id && $challenge->customer_id === null;
        if (! $matches || $challenge->purpose !== $purpose || $challenge->channel !== $channel
            || $challenge->consumed_at !== null || $challenge->sent_at === null || $challenge->expires_at->isPast()
            || $challenge->failed_attempts >= 5) {
            throw ValidationException::withMessages(['challenge' => ['The verification request is invalid or expired.']]);
        }
        $recipient = $channel === 'phone'
            ? GhanaPhoneNumber::normalize((string) $account->phone)
            : mb_strtolower(trim((string) $account->email));
        if (! hash_equals($challenge->recipient_hash, hash('sha256', $recipient))) {
            throw ValidationException::withMessages(['challenge' => ['The verification request is invalid or expired.']]);
        }
    }

    private function failedAttempt(AccountSecurityChallenge $challenge): void
    {
        $attempts = (int) $challenge->failed_attempts + 1;
        $challenge->forceFill(['failed_attempts' => $attempts, 'consumed_at' => $attempts >= 5 ? now() : null])->save();
    }

    private function completePasswordReset(Customer|User $account, AccountSecurityChallenge $challenge, string $password, Request $request, string $channel): void
    {
        $challenge->forceFill(['consumed_at' => now()])->save();
        $account->forceFill(['password' => $password])->save();
        $account->tokens()->delete();
        // A recovered password must not leave a remembered browser trusted.
        app(\App\Services\TwoFactor\TwoFactorService::class)->revokeAllDevices($account);
        $this->event($account, 'password_recovery_completed', $channel, $request);
    }

    private function accountFromChallenge(AccountSecurityChallenge $challenge, string $accountType): Customer|User
    {
        if ($accountType === 'customer' && $challenge->customer_id !== null && $challenge->user_id === null) {
            return Customer::query()->where('is_active', true)->findOrFail($challenge->customer_id);
        }
        if ($accountType === 'staff' && $challenge->user_id !== null && $challenge->customer_id === null) {
            return User::query()->where('is_active', true)->findOrFail($challenge->user_id);
        }
        throw ValidationException::withMessages(['challenge' => ['The password reset link is invalid or expired.']]);
    }

    private function event(Customer|User $account, string $name, ?string $channel, Request $request): void
    {
        AccountSecurityEvent::query()->create([
            'customer_id' => $account instanceof Customer ? $account->id : null,
            'user_id' => $account instanceof User ? $account->id : null,
            'event' => $name, 'channel' => $channel,
            'ip_address' => $request->ip(), 'user_agent' => substr((string) $request->userAgent(), 0, 500), 'created_at' => now(),
        ]);
    }
}
