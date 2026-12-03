<?php

namespace App\Services\Sms;

use App\Contracts\ReportsProviderReference;
use App\Contracts\SmsOtpDelivery;
use App\Services\Communication\CommunicationSettings;
use App\Services\UnavailableSmsOtpDelivery;

/**
 * Resolves the SMS adapter at send time so an administrator can change the
 * provider or credentials without restarting the application.
 *
 * Administrator settings (restaurant_settings, group "communication") take
 * precedence. Deployments that only configure SMS through environment
 * variables keep working until an administrator saves settings.
 */
class ConfiguredSmsOtpDelivery implements SmsOtpDelivery, ReportsProviderReference
{
    private ?string $reference = null;

    private string $providerName = 'none';

    public function __construct(private readonly CommunicationSettings $settings) {}

    public function send(string $phone, string $message): void
    {
        $this->reference = null;

        $adapter = $this->settings->hasStoredSettings()
            ? $this->settings->smsAdapter()
            : $this->environmentAdapter();

        $this->providerName = match (true) {
            $adapter instanceof ArkeselSmsOtpDelivery => 'arkesel',
            $adapter instanceof HubtelSmsOtpDelivery => 'hubtel',
            default => 'none',
        };

        try {
            $adapter->send($phone, $message);
        } finally {
            if ($adapter instanceof ReportsProviderReference) {
                $this->reference = $adapter->providerReference();
            }
        }
    }

    public function providerReference(): ?string
    {
        return $this->reference;
    }

    public function providerName(): string
    {
        return $this->providerName;
    }

    private function environmentAdapter(): SmsOtpDelivery
    {
        $provider = strtolower(trim((string) config('services.sms.provider', '')));

        if ($provider === 'arkesel') {
            $apiKey = trim((string) config('services.sms.arkesel.api_key', ''));
            $senderId = trim((string) config('services.sms.arkesel.sender_id', ''));
            if ($apiKey !== '' && $senderId !== '') {
                return new ArkeselSmsOtpDelivery(
                    $apiKey,
                    $senderId,
                    (string) config('services.sms.endpoint'),
                    (bool) config('services.sms.arkesel.sandbox', false),
                    (int) config('services.sms.timeout', 10),
                    (int) config('services.sms.connect_timeout', 5),
                );
            }
        }

        if ($provider === 'hubtel') {
            $clientId = trim((string) config('services.sms.hubtel.client_id', ''));
            $clientSecret = trim((string) config('services.sms.hubtel.client_secret', ''));
            $senderId = trim((string) config('services.sms.hubtel.sender_id', ''));
            if ($clientId !== '' && $clientSecret !== '' && $senderId !== '') {
                return new HubtelSmsOtpDelivery(
                    $clientId,
                    $clientSecret,
                    $senderId,
                    (string) config('services.sms.hubtel.endpoint', 'https://sms.hubtel.com/v1/messages/send'),
                    (int) config('services.sms.timeout', 10),
                    (int) config('services.sms.connect_timeout', 5),
                );
            }
        }

        return new UnavailableSmsOtpDelivery();
    }
}
