<?php

namespace App\Services\Communication;

use App\Contracts\SmsOtpDelivery;
use App\Models\Customer;
use App\Models\RestaurantSetting;
use App\Models\User;
use App\Services\RestaurantBranding;
use App\Services\Sms\ArkeselSmsOtpDelivery;
use App\Services\Sms\HubtelSmsOtpDelivery;
use App\Services\UnavailableSmsOtpDelivery;
use Throwable;

/**
 * Administrator-controlled email/SMS delivery settings.
 *
 * Values live in the existing restaurant_settings table (group
 * "communication"), so the application keeps a single settings system.
 * Credentials are encrypted at rest by RestaurantSetting and are never
 * returned to the browser.
 */
class CommunicationSettings
{
    public const GROUP = 'communication';

    public const MODES = ['email', 'sms', 'both', 'auto'];

    public const SMS_PROVIDERS = ['arkesel', 'hubtel'];

    public const DEFAULTS = [
        'recovery_mode' => 'email',
        'sms_provider' => 'arkesel',
        'recovery_otp_expiry_minutes' => '15',
        'email_enabled' => 'false',
        'smtp_host' => '',
        'smtp_port' => '587',
        'smtp_encryption' => 'tls',
        'smtp_username' => '',
        'mail_from_address' => '',
        // Blank by design: the From name then follows `restaurant_name`, so a
        // renamed restaurant also renames its sender without a second setting.
        'mail_from_name' => '',
        'arkesel_enabled' => 'false',
        'arkesel_sender_id' => '',
        'arkesel_sandbox' => 'false',
        'hubtel_enabled' => 'false',
        'hubtel_sender_id' => '',
    ];

    /** @var array<string, string|null>|null */
    private ?array $values = null;

    private ?bool $stored = null;

    /** Whether an administrator has saved any communication settings yet. */
    public function hasStoredSettings(): bool
    {
        if ($this->stored !== null) {
            return $this->stored;
        }

        try {
            return $this->stored = RestaurantSetting::query()->where('group', self::GROUP)->exists();
        } catch (Throwable) {
            return $this->stored = false;
        }
    }

    /** @return array<string, string|null> */
    public function all(): array
    {
        if ($this->values !== null) {
            return $this->values;
        }

        $values = self::DEFAULTS;
        try {
            $rows = RestaurantSetting::query()->where('group', self::GROUP)->get();
            foreach ($rows as $row) {
                $values[$row->key] = RestaurantSetting::isSecret($row->key)
                    ? RestaurantSetting::getValue($row->key)
                    : $row->value;
            }
        } catch (Throwable) {
            // Settings are unavailable before the table exists; defaults apply.
        }

        return $this->values = $values;
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $value = $this->all()[$key] ?? null;

        return $value !== null && $value !== '' ? $value : ($default ?? self::DEFAULTS[$key] ?? null);
    }

    public function bool(string $key): bool
    {
        return filter_var($this->get($key, 'false'), FILTER_VALIDATE_BOOLEAN);
    }

    public function mode(): string
    {
        $mode = strtolower((string) $this->get('recovery_mode', 'email'));

        return in_array($mode, self::MODES, true) ? $mode : 'email';
    }

    public function otpExpiryMinutes(): int
    {
        $minutes = (int) $this->get('recovery_otp_expiry_minutes', '15');

        return max(1, min(60, $minutes));
    }

    public function emailEnabled(): bool
    {
        return $this->bool('email_enabled');
    }

    public function smsEnabled(): bool
    {
        return $this->bool('arkesel_enabled') || $this->bool('hubtel_enabled');
    }

    public function smtpConfigured(): bool
    {
        return $this->emailEnabled() && filled($this->get('smtp_host'));
    }

    public function providerConfigured(string $provider): bool
    {
        return match ($provider) {
            'arkesel' => $this->bool('arkesel_enabled')
                && filled($this->get('arkesel_api_key'))
                && filled($this->get('arkesel_sender_id')),
            'hubtel' => $this->bool('hubtel_enabled')
                && filled($this->get('hubtel_client_id'))
                && filled($this->get('hubtel_client_secret'))
                && filled($this->get('hubtel_sender_id')),
            default => false,
        };
    }

    /** The administrator's preferred provider, when it is enabled and complete. */
    public function preferredSmsProvider(): ?string
    {
        $provider = strtolower((string) $this->get('sms_provider', 'arkesel'));
        if (in_array($provider, self::SMS_PROVIDERS, true) && $this->providerConfigured($provider)) {
            return $provider;
        }

        foreach (self::SMS_PROVIDERS as $candidate) {
            if ($this->providerConfigured($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Which delivery channels a recovery request should use for one account.
     *
     * Until an administrator saves communication settings the legacy behaviour
     * is preserved: only the channel the customer used to request recovery is
     * attempted. Once settings exist, the configured mode decides.
     *
     * @return array{email: bool, sms: bool, mode: string, reason: ?string}
     */
    public function recoveryChannels(Customer|User $account, ?string $requestedChannel = null): array
    {
        $email = mb_strtolower(trim((string) $account->email));
        $phone = trim((string) $account->phone);
        $emailUsable = filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
        $phoneUsable = $phone !== '';

        if (! $this->hasStoredSettings()) {
            $channel = $requestedChannel === 'phone' ? 'sms' : 'email';

            return [
                'email' => $channel === 'email' && $emailUsable,
                'sms' => $channel === 'sms' && $phoneUsable,
                'mode' => 'legacy',
                'reason' => null,
            ];
        }

        $mode = $this->mode();
        $emailVerified = $account->email_verified_at !== null;
        $phoneVerified = $account->phone_verified_at !== null;

        $wantsEmail = in_array($mode, ['email', 'both'], true);
        $wantsSms = in_array($mode, ['sms', 'both'], true);

        if ($mode === 'auto') {
            $wantsEmail = $emailUsable && $emailVerified;
            $wantsSms = ! $wantsEmail && $phoneUsable && $phoneVerified;
        }

        $sendEmail = $wantsEmail && $emailUsable && $this->emailEnabled();
        $sendSms = $wantsSms && $phoneUsable && $this->smsEnabled();

        $reason = null;
        if (! $sendEmail && ! $sendSms) {
            $reason = $mode === 'auto' ? 'no_verified_channel' : 'channel_not_configured';
        }

        return ['email' => $sendEmail, 'sms' => $sendSms, 'mode' => $mode, 'reason' => $reason];
    }

    public function put(string $key, ?string $value): void
    {
        RestaurantSetting::setValue($key, $value, self::GROUP);
        $this->values = null;
        $this->stored = true;
    }

    /**
     * Apply the administrator's SMTP configuration to Laravel's mail config.
     * Called at the start of API requests so no restart is needed after a save.
     */
    public function applyMailConfiguration(): void
    {
        // The sender display name is branded even when SMTP is not configured
        // here and the mailer comes from the environment: otherwise the From
        // header would say "Laravel" while every template says the restaurant.
        $this->applyBrandedFromName();

        if (! $this->smtpConfigured()) {
            return;
        }

        $this->applyMailConfigurationFrom([]);
    }

    /**
     * The From display name follows the restaurant's saved name unless an
     * administrator deliberately typed a different sender name.
     */
    public function applyBrandedFromName(): void
    {
        $configured = trim((string) $this->get('mail_from_name', ''));

        if ($configured !== '') {
            config(['mail.from.name' => $configured]);

            return;
        }

        try {
            $name = app(RestaurantBranding::class)->name();
        } catch (Throwable) {
            return;
        }

        config(['mail.from.name' => $name]);
    }

    /**
     * Apply SMTP mail settings from saved values merged with optional overrides
     * (used for live settings and pre-save test delivery).
     *
     * @param  array<string, mixed>  $overrides
     */
    public function applyMailConfigurationFrom(array $overrides): bool
    {
        $host = trim((string) ($overrides['smtp_host'] ?? $this->get('smtp_host', '')));
        if ($host === '') {
            return false;
        }

        $encryption = strtolower(trim((string) ($overrides['smtp_encryption'] ?? $this->get('smtp_encryption', 'tls'))));
        if (! in_array($encryption, ['tls', 'ssl', 'none'], true)) {
            $encryption = 'tls';
        }

        $port = (int) ($overrides['smtp_port'] ?? $this->get('smtp_port', '587'));
        if ($port < 1 || $port > 65535) {
            $port = 587;
        }

        // Port 465 always expects implicit TLS (smtps); treating "tls" on 465 as
        // smtps prevents connection timeouts from STARTTLS vs implicit TLS confusion.
        $scheme = ($encryption === 'ssl' || ($port === 465 && $encryption !== 'none')) ? 'smtps' : 'smtp';

        $username = array_key_exists('smtp_username', $overrides)
            ? trim((string) ($overrides['smtp_username'] ?? ''))
            : (string) $this->get('smtp_username', '');
        $password = filled($overrides['smtp_password'] ?? null)
            ? (string) $overrides['smtp_password']
            : (string) $this->get('smtp_password', '');

        $fromAddress = array_key_exists('mail_from_address', $overrides)
            ? trim((string) ($overrides['mail_from_address'] ?? ''))
            : (string) $this->get('mail_from_address', '');
        if ($fromAddress === '' && filter_var($username, FILTER_VALIDATE_EMAIL)) {
            $fromAddress = $username;
        }

        $fromName = array_key_exists('mail_from_name', $overrides)
            ? trim((string) ($overrides['mail_from_name'] ?? ''))
            : (string) $this->get('mail_from_name', '');

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => $host,
            'mail.mailers.smtp.port' => $port,
            'mail.mailers.smtp.username' => $username !== '' ? $username : null,
            'mail.mailers.smtp.password' => $password !== '' ? $password : null,
            'mail.mailers.smtp.scheme' => $scheme,
            'mail.mailers.smtp.auto_tls' => $encryption !== 'none',
            'mail.mailers.smtp.require_tls' => $encryption === 'tls' && $port !== 465,
            'mail.mailers.smtp.timeout' => 15,
            'mail.from.address' => $fromAddress !== '' ? $fromAddress : config('mail.from.address'),
            'mail.from.name' => $fromName !== '' ? $fromName : app(RestaurantBranding::class)->name(),
        ]);

        if (app()->resolved('mail.manager')) {
            $manager = app('mail.manager');
            if (method_exists($manager, 'purge')) {
                $manager->purge('smtp');
            }
        }

        return true;
    }

    /**
     * Build the adapter for the administrator's preferred provider. Returns an
     * UnavailableSmsOtpDelivery (which refuses to send) when nothing is
     * configured — delivery is never faked.
     */
    public function smsAdapter(?string $provider = null): SmsOtpDelivery
    {
        $provider = $provider ?? $this->preferredSmsProvider();

        if ($provider === 'arkesel' && $this->providerConfigured('arkesel')) {
            return $this->makeArkeselAdapter(
                (string) $this->get('arkesel_api_key'),
                (string) $this->get('arkesel_sender_id'),
                $this->bool('arkesel_sandbox'),
            );
        }

        if ($provider === 'hubtel' && $this->providerConfigured('hubtel')) {
            return $this->makeHubtelAdapter(
                (string) $this->get('hubtel_client_id'),
                (string) $this->get('hubtel_client_secret'),
                (string) $this->get('hubtel_sender_id'),
            );
        }

        return new UnavailableSmsOtpDelivery();
    }

    /**
     * Build an SMS adapter from saved settings merged with optional overrides
     * (used by admin test delivery before or after saving).
     *
     * @param  array<string, mixed>  $overrides
     */
    public function smsAdapterFromValues(string $provider, array $overrides = []): SmsOtpDelivery
    {
        if ($provider === 'arkesel') {
            $apiKey = filled($overrides['arkesel_api_key'] ?? null)
                ? trim((string) $overrides['arkesel_api_key'])
                : trim((string) $this->get('arkesel_api_key', ''));
            $senderId = array_key_exists('arkesel_sender_id', $overrides)
                ? trim((string) ($overrides['arkesel_sender_id'] ?? ''))
                : trim((string) $this->get('arkesel_sender_id', ''));
            $sandbox = array_key_exists('arkesel_sandbox', $overrides)
                ? filter_var($overrides['arkesel_sandbox'], FILTER_VALIDATE_BOOLEAN)
                : $this->bool('arkesel_sandbox');

            if ($apiKey !== '' && $senderId !== '') {
                return $this->makeArkeselAdapter($apiKey, $senderId, $sandbox);
            }
        }

        if ($provider === 'hubtel') {
            $clientId = filled($overrides['hubtel_client_id'] ?? null)
                ? trim((string) $overrides['hubtel_client_id'])
                : trim((string) $this->get('hubtel_client_id', ''));
            $clientSecret = filled($overrides['hubtel_client_secret'] ?? null)
                ? trim((string) $overrides['hubtel_client_secret'])
                : trim((string) $this->get('hubtel_client_secret', ''));
            $senderId = array_key_exists('hubtel_sender_id', $overrides)
                ? trim((string) ($overrides['hubtel_sender_id'] ?? ''))
                : trim((string) $this->get('hubtel_sender_id', ''));

            if ($clientId !== '' && $clientSecret !== '' && $senderId !== '') {
                return $this->makeHubtelAdapter($clientId, $clientSecret, $senderId);
            }
        }

        return new UnavailableSmsOtpDelivery();
    }

    private function makeArkeselAdapter(string $apiKey, string $senderId, bool $sandbox): ArkeselSmsOtpDelivery
    {
        return new ArkeselSmsOtpDelivery(
            $apiKey,
            $senderId,
            (string) config('services.sms.endpoint'),
            $sandbox,
            (int) config('services.sms.timeout', 10),
            (int) config('services.sms.connect_timeout', 5),
        );
    }

    private function makeHubtelAdapter(string $clientId, string $clientSecret, string $senderId): HubtelSmsOtpDelivery
    {
        return new HubtelSmsOtpDelivery(
            $clientId,
            $clientSecret,
            $senderId,
            (string) config('services.sms.hubtel.endpoint', 'https://sms.hubtel.com/v1/messages/send'),
            (int) config('services.sms.timeout', 10),
            (int) config('services.sms.connect_timeout', 5),
        );
    }

    /**
     * Safe, masked view for the administration page. Secret values are never
     * included — only whether each one is configured.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $values = $this->all();

        return [
            'recovery_mode' => $this->mode(),
            'sms_provider' => strtolower((string) $this->get('sms_provider', 'arkesel')),
            'recovery_otp_expiry_minutes' => $this->otpExpiryMinutes(),
            'email_enabled' => $this->bool('email_enabled'),
            'smtp_host' => $values['smtp_host'] ?? '',
            'smtp_port' => (int) ($values['smtp_port'] ?? 587),
            'smtp_encryption' => $values['smtp_encryption'] ?? 'tls',
            'smtp_username' => $values['smtp_username'] ?? '',
            'smtp_password_configured' => filled($this->get('smtp_password')),
            'mail_from_address' => $values['mail_from_address'] ?? '',
            'mail_from_name' => $values['mail_from_name'] ?? 'Special Delicacies',
            'arkesel_enabled' => $this->bool('arkesel_enabled'),
            'arkesel_api_key_configured' => filled($this->get('arkesel_api_key')),
            'arkesel_sender_id' => $values['arkesel_sender_id'] ?? '',
            'arkesel_sandbox' => $this->bool('arkesel_sandbox'),
            'hubtel_enabled' => $this->bool('hubtel_enabled'),
            'hubtel_client_id_configured' => filled($this->get('hubtel_client_id')),
            'hubtel_client_secret_configured' => filled($this->get('hubtel_client_secret')),
            'hubtel_sender_id' => $values['hubtel_sender_id'] ?? '',
            'smtp_configured' => $this->smtpConfigured(),
            'arkesel_configured' => $this->providerConfigured('arkesel'),
            'hubtel_configured' => $this->providerConfigured('hubtel'),
        ];
    }
}
