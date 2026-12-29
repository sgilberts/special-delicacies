<?php

namespace App\Services\TwoFactor;

use App\Services\RestaurantBranding;
use App\Mail\TwoFactorSecurityAlertMail;
use App\Models\AccountSecurityEvent;
use App\Models\Customer;
use App\Models\TwoFactorChallenge;
use App\Models\TwoFactorRecoveryCode;
use App\Models\TwoFactorSetting;
use App\Models\TwoFactorTrustedDevice;
use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Authenticator-app based two-factor authentication (RFC 6238 TOTP).
 *
 * The authenticator secret is encrypted at rest, recovery codes are stored as
 * hashes, pending challenges are opaque single-purpose tokens and every
 * security-sensitive transition is written to the existing audit stream.
 */
class TwoFactorService
{
    public const COOKIE_CUSTOMER = 'sd_2fa_trusted_customer';

    public const COOKIE_STAFF = 'sd_2fa_trusted_staff';

    private const RECOVERY_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private Google2FA $engine;

    public function __construct()
    {
        $this->engine = new Google2FA;
        $this->engine->setKeyRegeneration((int) config('two-factor.period', 30));
        $this->engine->setOneTimePasswordLength((int) config('two-factor.digits', 6));
        $this->engine->setWindow((int) config('two-factor.window', 1));
    }

    /** @return array{enabled:bool, required:bool, enrolled_at:?string, last_verified_at:?string, recovery_codes_remaining:int, trusted_devices:int} */
    public function status(Model $account): array
    {
        $setting = $this->setting($account);

        return [
            'enabled' => $setting !== null && $setting->isConfirmed(),
            'required' => $account->twoFactorRequired(),
            'enrolled_at' => $setting?->confirmed_at?->toIso8601String(),
            'last_verified_at' => $setting?->last_used_at?->toIso8601String(),
            'recovery_codes_remaining' => $setting
                ? $setting->recoveryCodes()->whereNull('used_at')->count()
                : 0,
            'trusted_devices' => $setting ? $this->deviceQuery($account)->count() : 0,
        ];
    }

    public function isEnabled(Model $account): bool
    {
        return $this->setting($account)?->isConfirmed() ?? false;
    }

    /**
     * Create (or replace) a pending enrollment secret. Nothing is active until
     * a valid authenticator code confirms the secret.
     *
     * @return array{secret:string, otpauth_url:string, qr_svg:string}
     */
    public function beginEnrollment(Model $account, Request $request): array
    {
        if ($this->isEnabled($account)) {
            throw ValidationException::withMessages(['two_factor' => ['Two-factor authentication is already enabled for this account.']]);
        }

        $setting = $this->setting($account);

        // A pending enrollment is reused: the panel can be mounted again while
        // the account holder is already scanning the QR code, and replacing the
        // secret there would silently invalidate the code their app shows.
        if ($setting !== null && ! $setting->isConfirmed() && $setting->secret !== null) {
            $secret = $setting->secret;
        } else {
            $secret = $this->engine->generateSecretKey(32);

            $setting = $setting ?? new TwoFactorSetting([
                'authenticatable_type' => $account->getMorphClass(),
                'authenticatable_id' => $account->getKey(),
            ]);
            $setting->forceFill([
                'secret' => $secret,
                'confirmed_at' => null,
                'last_used_at' => null,
                'last_used_counter' => null,
            ])->save();

            $this->record($account, 'two_factor_enrollment_started', $request);
        }

        $holder = $this->accountLabel($account);
        $url = $this->engine->getQRCodeUrl(
            (string) (config('two-factor.issuer') ?: app(RestaurantBranding::class)->name()),
            $holder,
            $secret,
        );

        return [
            'secret' => $secret,
            'otpauth_url' => $url,
            'qr_svg' => $this->qrDataUri($url),
        ];
    }

    /**
     * Activate a pending enrollment after verifying a live authenticator code.
     *
     * @return list<string> the one-time plaintext recovery codes
     */
    public function confirmEnrollment(Model $account, string $code, Request $request): array
    {
        $setting = $this->setting($account);

        if ($setting === null || $setting->isConfirmed()) {
            throw ValidationException::withMessages(['two_factor' => ['There is no pending two-factor enrollment for this account.']]);
        }

        $counter = $this->engine->verifyKey($setting->secret, $this->normalizeCode($code));
        if ($counter === false) {
            $this->record($account, 'two_factor_enrollment_failed', $request);
            throw ValidationException::withMessages(['code' => ['That authenticator code is not valid. Check your app and try again.']]);
        }

        $codes = DB::transaction(function () use ($account, $setting, $counter): array {
            $setting->forceFill([
                'confirmed_at' => now(),
                'last_used_at' => now(),
                'last_used_counter' => $counter,
            ])->save();

            return $this->replaceRecoveryCodes($setting);
        }, 3);

        $this->record($account, 'two_factor_enrollment_completed', $request);
        $this->notify($account, 'two_factor_enabled');

        return $codes;
    }

    /** Verify a live authenticator code, rejecting replayed time steps. */
    public function verifyTotp(Model $account, string $code, Request $request): bool
    {
        $code = $this->normalizeCode($code);
        if (strlen($code) !== (int) config('two-factor.digits', 6)) {
            $this->record($account, 'two_factor_login_failed', $request, metadata: ['reason' => 'invalid_format']);

            return false;
        }

        $verified = DB::transaction(function () use ($account, $code): bool {
            $setting = TwoFactorSetting::query()
                ->where('authenticatable_type', $account->getMorphClass())
                ->where('authenticatable_id', $account->getKey())
                ->lockForUpdate()
                ->first();

            if ($setting === null || ! $setting->isConfirmed()) {
                return false;
            }

            $counter = $this->engine->verifyKeyNewer(
                $setting->secret,
                $code,
                $setting->last_used_counter ?: null,
                (int) config('two-factor.window', 1),
            );

            if ($counter === false) {
                return false;
            }

            $setting->forceFill(['last_used_counter' => $counter, 'last_used_at' => now()])->save();

            return true;
        }, 3);

        if (! $verified) {
            $this->record($account, 'two_factor_login_failed', $request);

            return false;
        }

        $this->record($account, 'two_factor_login_succeeded', $request);

        return true;
    }

    /** Redeem a single-use recovery code, invalidating it immediately. */
    public function useRecoveryCode(Model $account, string $code, Request $request): bool
    {
        $normalized = $this->normalizeRecoveryCode($code);
        if ($normalized === '') {
            return false;
        }

        $hash = hash('sha256', $normalized);
        $setting = $this->setting($account);
        if ($setting === null || ! $setting->isConfirmed()) {
            return false;
        }

        $used = DB::transaction(function () use ($setting, $hash): bool {
            $candidates = TwoFactorRecoveryCode::query()
                ->where('two_factor_setting_id', $setting->id)
                ->whereNull('used_at')
                ->lockForUpdate()
                ->get();

            foreach ($candidates as $candidate) {
                if (hash_equals($candidate->code_hash, $hash)) {
                    $candidate->forceFill(['used_at' => now()])->save();
                    $setting->forceFill(['last_used_at' => now()])->save();

                    return true;
                }
            }

            return false;
        }, 3);

        if (! $used) {
            $this->record($account, 'two_factor_login_failed', $request, metadata: ['reason' => 'invalid_recovery_code']);

            return false;
        }

        $this->record($account, 'two_factor_recovery_code_used', $request);

        return true;
    }

    /** @return list<string> */
    public function regenerateRecoveryCodes(Model $account, Request $request): array
    {
        $setting = $this->setting($account);
        if ($setting === null || ! $setting->isConfirmed()) {
            throw ValidationException::withMessages(['two_factor' => ['Two-factor authentication is not enabled for this account.']]);
        }

        $codes = DB::transaction(fn (): array => $this->replaceRecoveryCodes($setting), 3);

        $this->record($account, 'two_factor_recovery_codes_regenerated', $request);
        $this->notify($account, 'recovery_codes_regenerated');

        return $codes;
    }

    public function disable(Model $account, Request $request): void
    {
        $setting = $this->setting($account);
        if ($setting === null || ! $setting->isConfirmed()) {
            throw ValidationException::withMessages(['two_factor' => ['Two-factor authentication is not enabled for this account.']]);
        }

        DB::transaction(function () use ($setting): void {
            $setting->recoveryCodes()->delete();
            $this->deviceQueryForSetting($setting)->delete();
            $setting->delete();
        }, 3);

        $this->record($account, 'two_factor_disabled', $request);
        $this->notify($account, 'two_factor_disabled');
    }

    /**
     * Administrative reset: removes the enrollment, recovery codes and trusted
     * devices and revokes the account's sessions. Used only by an authorized
     * security administrator through an audited procedure.
     */
    public function resetEnrollment(Model $account, Request $request, User $actor, string $reason): void
    {
        $setting = $this->setting($account);

        DB::transaction(function () use ($account, $setting): void {
            if ($setting !== null) {
                $setting->recoveryCodes()->delete();
                $setting->delete();
            }
            $this->deviceQuery($account)->delete();
            $account->tokens()->delete();
        }, 3);

        $this->record($account, 'two_factor_admin_recovery', $request, $actor, $reason);
        $this->notify($account, 'administrative_recovery');
    }

    /**
     * Create a single-purpose, short-lived challenge for a login or a mandatory
     * staff enrollment. Only the token hash is stored.
     *
     * @return array{challenge_id:string, token:string, expires_at:string}
     */
    public function createChallenge(Model $account, string $purpose, Request $request): array
    {
        $minutes = $purpose === TwoFactorChallenge::PURPOSE_ENROLLMENT
            ? (int) config('two-factor.enrollment_challenge_minutes', 15)
            : (int) config('two-factor.login_challenge_minutes', 5);

        $token = Str::random(64);

        // A new challenge supersedes any earlier pending challenge for the same
        // account and purpose.
        TwoFactorChallenge::query()
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->where('purpose', $purpose)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        $challenge = TwoFactorChallenge::query()->create([
            'public_id' => Str::random(40),
            'token_hash' => hash('sha256', $token),
            'authenticatable_type' => $account->getMorphClass(),
            'authenticatable_id' => $account->getKey(),
            'purpose' => $purpose,
            'expires_at' => now()->addMinutes($minutes),
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 255),
        ]);

        $this->record($account, $purpose === TwoFactorChallenge::PURPOSE_ENROLLMENT
            ? 'two_factor_enrollment_challenge_started'
            : 'two_factor_login_challenge_started', $request);

        return [
            'challenge_id' => $challenge->public_id,
            'token' => $token,
            'expires_at' => $challenge->expires_at->toIso8601String(),
        ];
    }

    public function resolveChallenge(string $publicId, string $token, string $purpose): TwoFactorChallenge
    {
        $challenge = TwoFactorChallenge::query()->where('public_id', $publicId)->first();

        if ($challenge === null
            || ! hash_equals($challenge->token_hash, hash('sha256', $token))
            || $challenge->purpose !== $purpose
            || ! $challenge->isUsable()) {
            throw ValidationException::withMessages(['challenge' => ['The verification challenge is invalid or expired. Start again.']]);
        }

        return $challenge;
    }

    public function failChallenge(TwoFactorChallenge $challenge): void
    {
        $attempts = (int) $challenge->failed_attempts + 1;
        $challenge->forceFill([
            'failed_attempts' => $attempts,
            'consumed_at' => $attempts >= (int) config('two-factor.max_attempts', 5) ? now() : null,
        ])->save();
    }

    public function consumeChallenge(TwoFactorChallenge $challenge): void
    {
        $challenge->forceFill(['consumed_at' => now()])->save();
    }

    /** @return Customer|User */
    public function challengeAccount(TwoFactorChallenge $challenge): Model
    {
        $account = $challenge->authenticatable_type === Customer::class
            ? Customer::query()->where('is_active', true)->find($challenge->authenticatable_id)
            : User::query()->where('is_active', true)->find($challenge->authenticatable_id);

        if ($account === null) {
            throw ValidationException::withMessages(['challenge' => ['The verification challenge is invalid or expired. Start again.']]);
        }

        return $account;
    }

    /** A trusted-device cookie that matches this account, if any. */
    public function matchingTrustedDevice(Model $account, Request $request): ?TwoFactorTrustedDevice
    {
        $raw = $request->cookie($this->cookieName($account));
        if (! is_string($raw) || ! str_contains($raw, '.')) {
            return null;
        }

        [$selector, $validator] = explode('.', $raw, 2);
        $device = $this->deviceQuery($account)->where('selector', $selector)->first();

        if ($device === null
            || ! hash_equals($device->token_hash, hash('sha256', $validator))
            || ! $device->isUsable()) {
            return null;
        }

        $device->forceFill(['last_used_at' => now()])->save();
        $this->record($account, 'two_factor_trusted_device_used', $request);

        return $device;
    }

    /**
     * Register the current browser as trusted after a successful second factor.
     *
     * @return array{cookie:Cookie, device:TwoFactorTrustedDevice}
     */
    public function rememberDevice(Model $account, Request $request): array
    {
        $days = max(1, (int) config('two-factor.trusted_device_days', 30));
        $selector = Str::random(32);
        $validator = Str::random(64);

        $device = TwoFactorTrustedDevice::query()->create([
            'authenticatable_type' => $account->getMorphClass(),
            'authenticatable_id' => $account->getKey(),
            'selector' => $selector,
            'token_hash' => hash('sha256', $validator),
            'label' => $this->deviceLabel($request),
            'user_agent' => substr((string) $request->userAgent(), 0, 255),
            'ip_address' => $request->ip(),
            'last_used_at' => now(),
            'expires_at' => now()->addDays($days),
        ]);

        $cookie = Cookie::create(
            $this->cookieName($account),
            $selector.'.'.$validator,
            now()->addDays($days),
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_LAX,
        );

        $this->record($account, 'two_factor_trusted_device_added', $request);
        $this->notify($account, 'trusted_device_added', ['device' => $device->label]);

        return ['cookie' => $cookie, 'device' => $device];
    }

    public function clearDeviceCookie($response, Model $account, Request $request)
    {
        return $response->withCookie(Cookie::create(
            $this->cookieName($account),
            '',
            now()->subYear(),
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_LAX,
        ));
    }

    /** @return list<array{id:int, label:?string, last_used_at:?string, expires_at:string}> */
    public function listDevices(Model $account): array
    {
        return $this->deviceQuery($account)
            ->orderByDesc('last_used_at')
            ->get()
            ->map(fn (TwoFactorTrustedDevice $device): array => [
                'id' => $device->id,
                'label' => $device->label,
                'last_used_at' => $device->last_used_at?->toIso8601String(),
                'expires_at' => $device->expires_at->toIso8601String(),
            ])->all();
    }

    public function revokeDevice(Model $account, int $deviceId, Request $request): void
    {
        $device = $this->deviceQuery($account)->whereKey($deviceId)->first();
        if ($device === null) {
            throw ValidationException::withMessages(['device' => ['That trusted device was not found.']]);
        }

        $device->delete();
        $this->record($account, 'two_factor_trusted_device_revoked', $request);
        $this->notify($account, 'trusted_device_revoked', ['device' => $device->label]);
    }

    public function revokeAllDevices(Model $account): void
    {
        $this->deviceQuery($account)->delete();
    }

    /** @return list<array{event:string, occurred_at:string, ip_address:?string, metadata:?array}> */
    public function recentEvents(Model $account, int $limit = 25): array
    {
        return AccountSecurityEvent::query()
            ->when($account instanceof Customer, fn ($query) => $query->where('customer_id', $account->id))
            ->when($account instanceof User, fn ($query) => $query->where('user_id', $account->id))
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

    public function record(
        Model $account,
        string $event,
        Request $request,
        ?User $actor = null,
        ?string $reason = null,
        ?array $metadata = null,
    ): AccountSecurityEvent {
        return AccountSecurityEvent::query()->create([
            'customer_id' => $account instanceof Customer ? $account->id : null,
            'user_id' => $account instanceof User ? $account->id : null,
            'event' => $event,
            'reason' => $reason,
            'metadata' => $metadata,
            'actor_user_id' => $actor?->id,
            'channel' => 'authenticator',
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 500),
            'created_at' => now(),
        ]);
    }

    /** Send a security notification through the existing mail infrastructure. */
    public function notify(Model $account, string $event, array $context = []): void
    {
        $email = trim((string) ($account->email ?? ''));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        try {
            Mail::to($email)->send(new TwoFactorSecurityAlertMail($event, $context));
        } catch (\Throwable $exception) {
            // Notification delivery must never block a security transition, and
            // the failure is logged without any authentication material.
            Log::warning('Two-factor security notification could not be delivered.', [
                'event' => $event,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    public function setting(Model $account): ?TwoFactorSetting
    {
        return TwoFactorSetting::query()
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->first();
    }

    private function cookieName(Model $account): string
    {
        return $account instanceof Customer ? self::COOKIE_CUSTOMER : self::COOKIE_STAFF;
    }

    private function deviceQuery(Model $account)
    {
        return TwoFactorTrustedDevice::query()
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey());
    }

    private function deviceQueryForSetting(TwoFactorSetting $setting)
    {
        return TwoFactorTrustedDevice::query()
            ->where('authenticatable_type', $setting->authenticatable_type)
            ->where('authenticatable_id', $setting->authenticatable_id);
    }

    /** @return list<string> */
    private function replaceRecoveryCodes(TwoFactorSetting $setting): array
    {
        $setting->recoveryCodes()->delete();

        $codes = [];
        $count = max(1, (int) config('two-factor.recovery_code_count', 10));

        for ($index = 0; $index < $count; $index++) {
            $code = $this->randomRecoveryCode();
            $codes[] = $code;
            TwoFactorRecoveryCode::query()->create([
                'two_factor_setting_id' => $setting->id,
                'code_hash' => hash('sha256', $this->normalizeRecoveryCode($code)),
            ]);
        }

        return $codes;
    }

    private function randomRecoveryCode(): string
    {
        $groups = [];
        for ($group = 0; $group < 2; $group++) {
            $chunk = '';
            for ($char = 0; $char < 4; $char++) {
                $chunk .= self::RECOVERY_ALPHABET[random_int(0, strlen(self::RECOVERY_ALPHABET) - 1)];
            }
            $groups[] = $chunk;
        }

        return implode('-', $groups);
    }

    private function normalizeRecoveryCode(string $code): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($code))) ?? '';
    }

    private function normalizeCode(string $code): string
    {
        return preg_replace('/\D/', '', $code) ?? '';
    }

    private function accountLabel(Model $account): string
    {
        $identity = trim((string) ($account->email ?? ''));

        return $identity !== '' ? $identity : ($account instanceof Customer ? 'customer-'.$account->id : 'staff-'.$account->id);
    }

    private function deviceLabel(Request $request): string
    {
        $agent = (string) $request->userAgent();

        return match (true) {
            stripos($agent, 'iphone') !== false || stripos($agent, 'ipad') !== false => 'Safari on iOS',
            stripos($agent, 'android') !== false => 'Browser on Android',
            stripos($agent, 'edg/') !== false => 'Microsoft Edge',
            stripos($agent, 'chrome') !== false => 'Google Chrome',
            stripos($agent, 'firefox') !== false => 'Mozilla Firefox',
            stripos($agent, 'safari') !== false => 'Safari',
            default => 'Web browser',
        };
    }

    private function qrDataUri(string $url): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(220, 1), new SvgImageBackEnd));

        return 'data:image/svg+xml;base64,'.base64_encode($writer->writeString($url));
    }
}
