<?php

namespace App\Services\Sms;

use App\Contracts\ReportsProviderReference;
use App\Contracts\SmsOtpDelivery;
use App\Exceptions\OtpDeliveryUnavailable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * DEC-08 — Arkesel SMS adapter.
 *
 * Arkesel is the selected provider (Ghana coverage, registered sender IDs,
 * API-key authentication, transparent GHS pricing and a sandbox mode). The
 * adapter is deliberately isolated behind the SmsOtpDelivery contract so the
 * provider can be replaced without touching customer identity logic.
 *
 * Provider failures always raise OtpDeliveryUnavailable: a failed or rejected
 * send can never be treated as a delivered verification code, and neither the
 * OTP nor the API key is ever written to the logs.
 */
class ArkeselSmsOtpDelivery implements SmsOtpDelivery, ReportsProviderReference
{
    private ?string $reference = null;

    public function __construct(
        private readonly string $apiKey,
        private readonly string $senderId,
        private readonly string $endpoint,
        private readonly bool $sandbox = false,
        private readonly int $timeoutSeconds = 10,
        private readonly int $connectTimeoutSeconds = 5,
    ) {}

    public function send(string $phone, string $message): void
    {
        $this->reference = null;
        $recipient = $this->recipient($phone);

        try {
            $response = Http::withHeaders(['api-key' => $this->apiKey])
                ->acceptJson()
                ->connectTimeout($this->connectTimeoutSeconds)
                ->timeout($this->timeoutSeconds)
                ->post($this->endpoint, array_filter([
                    'sender' => $this->senderId,
                    'message' => $message,
                    'recipients' => [$recipient],
                    'sandbox' => $this->sandbox ? true : null,
                ], static fn ($value) => $value !== null));
        } catch (Throwable $exception) {
            Log::warning('SMS OTP delivery failed: provider request error.', [
                'provider' => 'arkesel',
                'reason' => $exception::class,
            ]);

            throw new OtpDeliveryUnavailable('SMS delivery is unavailable.');
        }

        $payload = $response->json();
        $accepted = $response->successful()
            && is_array($payload)
            && strtolower((string) ($payload['status'] ?? '')) === 'success';

        if (! $accepted) {
            Log::warning('SMS OTP delivery failed: provider rejected the request.', [
                'provider' => 'arkesel',
                'http_status' => $response->status(),
                'provider_message' => is_array($payload)
                    ? mb_substr((string) ($payload['message'] ?? ''), 0, 200)
                    : null,
            ]);

            throw new OtpDeliveryUnavailable('SMS delivery is unavailable.');
        }

        $reference = data_get($payload, 'data.0.id');
        $this->reference = filled($reference) ? (string) $reference : null;

        Log::info('SMS OTP accepted by provider.', [
            'provider' => 'arkesel',
            'http_status' => $response->status(),
            'message_id' => $this->reference,
            'sandbox' => $this->sandbox,
        ]);
    }

    public function providerReference(): ?string
    {
        return $this->reference;
    }

    /**
     * Arkesel expects an international number without the leading plus sign
     * (for example 233241234567). The stored contact is already normalised by
     * GhanaPhoneNumber, but a defensive conversion keeps the adapter usable.
     */
    private function recipient(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', trim($phone)) ?? '';
        if (str_starts_with($digits, '0') && strlen($digits) === 10) {
            $digits = '233'.substr($digits, 1);
        }

        return $digits;
    }
}
