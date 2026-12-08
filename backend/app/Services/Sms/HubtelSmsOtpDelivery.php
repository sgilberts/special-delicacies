<?php

namespace App\Services\Sms;

use App\Contracts\ReportsProviderReference;
use App\Contracts\SmsOtpDelivery;
use App\Exceptions\OtpDeliveryUnavailable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Hubtel Business SMS adapter.
 *
 * Official API: POST https://sms.hubtel.com/v1/messages/send with Basic auth
 * (Client ID : Client Secret) and a JSON body of From, To and Content. The
 * provider answers with a messageId and status 0 when the request is accepted;
 * acceptance is not proof of handset delivery, so the delivery log records it
 * as "accepted" and keeps the messageId for later reconciliation.
 *
 * Neither the OTP nor the credentials are ever written to the logs.
 */
class HubtelSmsOtpDelivery implements SmsOtpDelivery, ReportsProviderReference
{
    private ?string $reference = null;

    public function __construct(
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $senderId,
        private readonly string $endpoint,
        private readonly int $timeoutSeconds = 10,
        private readonly int $connectTimeoutSeconds = 5,
    ) {}

    public function send(string $phone, string $message): void
    {
        $this->reference = null;

        try {
            $response = Http::withBasicAuth($this->clientId, $this->clientSecret)
                ->acceptJson()
                ->asJson()
                ->connectTimeout($this->connectTimeoutSeconds)
                ->timeout($this->timeoutSeconds)
                ->post($this->endpoint, [
                    'From' => $this->senderId,
                    'To' => $this->recipient($phone),
                    'Content' => $message,
                ]);
        } catch (Throwable $exception) {
            Log::warning('SMS OTP delivery failed: provider request error.', [
                'provider' => 'hubtel',
                'reason' => $exception::class,
            ]);

            throw new OtpDeliveryUnavailable('SMS delivery is unavailable.');
        }

        $payload = $response->json();
        $accepted = $response->successful()
            && is_array($payload)
            && (int) ($payload['status'] ?? -1) === 0
            && filled($payload['messageId'] ?? null);

        if (! $accepted) {
            Log::warning('SMS OTP delivery failed: provider rejected the request.', [
                'provider' => 'hubtel',
                'http_status' => $response->status(),
                'provider_message' => is_array($payload)
                    ? mb_substr((string) ($payload['statusDescription'] ?? $payload['message'] ?? ''), 0, 200)
                    : null,
            ]);

            throw new OtpDeliveryUnavailable('SMS delivery is unavailable.');
        }

        $this->reference = (string) $payload['messageId'];

        Log::info('SMS OTP accepted by provider.', [
            'provider' => 'hubtel',
            'http_status' => $response->status(),
            'message_id' => $this->reference,
        ]);
    }

    public function providerReference(): ?string
    {
        return $this->reference;
    }

    /** Hubtel expects the international number without the leading plus sign. */
    private function recipient(string $phone): string
    {
        return preg_replace('/\D+/', '', trim($phone)) ?? '';
    }
}
