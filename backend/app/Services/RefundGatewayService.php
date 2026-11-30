<?php

namespace App\Services;

use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\RefundRequest;
use DomainException;

/**
 * Provider webhook parsing and verification for canonical RefundRequest records.
 *
 * It deliberately does not mutate refund status directly: RefundService owns the
 * lifecycle and only accepts verified provider evidence. Supports Paystack and
 * Kora refund webhooks; Hubtel remains manual-only.
 */
class RefundGatewayService
{
    public function __construct(private readonly GatewayPaymentService $payments) {}

    /**
     * Parse an authenticated Paystack refund callback against canonical RefundRequest records.
     *
     * Returns null when the payload is not a refund event (with valid or invalid signature),
     * so the existing charge/deposit webhook continues handling payment events unchanged.
     */
    public function parsePaystackRefundWebhook(string $payload, string $legacySignature, string $signatureHeader): ?array
    {
        $body = json_decode($payload, true);
        if (! is_array($body)) {
            $authenticatedGateway = $this->matchingPaystackGateway($payload, $legacySignature, $signatureHeader);
            if ($authenticatedGateway !== null) {
                return ['valid' => true, 'supported' => true, 'malformed' => true, 'reason' => 'malformed_json'];
            }

            return null;
        }

        $event = strtolower((string) ($body['event'] ?? ''));
        if (! str_starts_with($event, 'refund.')) {
            return null;
        }

        if ($this->matchingPaystackGateway($payload, $legacySignature, $signatureHeader) === null) {
            return ['valid' => false, 'reason' => 'invalid_signature'];
        }

        if (! in_array($event, ['refund.processed', 'refund.failed', 'refund.pending'], true)) {
            return ['valid' => true, 'supported' => false, 'event' => $event, 'reason' => 'unsupported_event'];
        }

        $data = $body['data'] ?? null;
        if (! is_array($data)) {
            return ['valid' => true, 'supported' => true, 'malformed' => true, 'event' => $event, 'reason' => 'malformed_data'];
        }

        $providerRefundReference = $this->scalarString(data_get($data, 'id')) ?? $this->scalarString(data_get($data, 'refund_reference'));
        $merchantRefundReference = $this->scalarString(data_get($data, 'reference'));
        $providerTransactionRef = $this->extractTransactionReference($data);

        $rawAmount = data_get($data, 'amount');
        $amountMinor = is_int($rawAmount)
            ? $rawAmount
            : (is_string($rawAmount) && ctype_digit($rawAmount) ? (int) $rawAmount : null);
        $currency = is_string(data_get($data, 'currency')) ? strtoupper(trim((string) data_get($data, 'currency'))) : null;

        if ($amountMinor === null || $amountMinor <= 0 || ! filled($currency)) {
            return ['valid' => true, 'supported' => true, 'malformed' => true, 'event' => $event, 'reason' => 'invalid_amount_or_currency'];
        }

        [$refund, $resolutionError] = $this->resolveRefundRequest($providerRefundReference, $merchantRefundReference);
        if (! $refund) {
            return [
                'valid' => true,
                'supported' => true,
                'resolved' => false,
                'event' => $event,
                'reason' => $resolutionError,
            ];
        }

        $status = $event === 'refund.processed' ? 'processed' : ($event === 'refund.failed' ? 'failed' : 'pending');

        return [
            'valid' => true,
            'supported' => true,
            'resolved' => true,
            'event' => $event,
            'refund' => $refund,
            'status' => $status,
            'gateway_reference' => $providerRefundReference,
            'merchant_reference' => $merchantRefundReference,
            'transaction_reference' => $providerTransactionRef,
            'message' => is_string(data_get($data, 'status')) ? (string) data_get($data, 'status') : null,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
        ];
    }

    private function matchingPaystackGateway(string $payload, string $legacySignature, string $signatureHeader): ?PaymentGateway
    {
        $gateways = PaymentGateway::query()
            ->where('provider', 'paystack')
            ->whereNotNull('secret_key')
            ->orderByDesc('is_default')
            ->get();

        foreach ($gateways as $gateway) {
            if ($this->payments->validPaystackWebhookSignature($gateway, $payload, $legacySignature, $signatureHeader)) {
                return $gateway;
            }
        }

        return null;
    }

    /** @return array{0: ?RefundRequest, 1: ?string} */
    private function resolveRefundRequest(?string $providerRefundReference, ?string $merchantRefundReference): array
    {
        if ($providerRefundReference === null && $merchantRefundReference === null) {
            return [null, 'missing_refund_identifier'];
        }

        $matchedById = collect();
        if ($providerRefundReference !== null) {
            $matchedById = RefundRequest::query()
                ->with('payment')
                ->where('provider_refund_reference', $providerRefundReference)
                ->get();
            if ($matchedById->count() > 1) {
                return [null, 'ambiguous_refund_match'];
            }
        }

        $matchedByReference = collect();
        if ($merchantRefundReference !== null) {
            $matchedByReference = RefundRequest::query()
                ->with('payment')
                ->where(function ($query): void {
                    $query->where('provider', 'paystack')
                        ->orWhereHas('payment', fn ($payment) => $payment->where('provider', 'paystack'));
                })
                ->get()
                ->filter(function (RefundRequest $candidate) use ($merchantRefundReference): bool {
                    $storedKey = $candidate->metadata['provider_idempotency_key'] ?? null;
                    $derivedKey = RefundService::deterministicProviderIdempotencyKey($candidate->refund_reference);

                    return (is_string($storedKey) && hash_equals($storedKey, $merchantRefundReference))
                        || hash_equals($derivedKey, $merchantRefundReference);
                })
                ->values();
            if ($matchedByReference->count() > 1) {
                return [null, 'ambiguous_refund_match'];
            }
        }

        $byId = $matchedById->first();
        $byRef = $matchedByReference->first();
        if ($byId && $byRef && (int) $byId->id !== (int) $byRef->id) {
            return [null, 'ambiguous_refund_match'];
        }

        $resolved = $byId ?: $byRef;

        return $resolved ? [$resolved, null] : [null, 'refund_not_found'];
    }

    /**
     * Parse an authenticated Kora refund webhook (`refund.success`, `refund.failed`)
     * against canonical RefundRequest records.
     *
     * Returns null when the payload is not a refund event so the existing charge
     * webhook path continues handling `charge.*` events unchanged.
     */
    public function parseKoraRefundWebhook(string $payload, string $signature): ?array
    {
        $body = json_decode($payload, true);
        if (! is_array($body)) {
            return null;
        }

        $rawEvent = is_array($body['event'] ?? null) ? ($body['event']['type'] ?? '') : ($body['event'] ?? '');
        $event = strtolower(trim((string) $rawEvent));
        if (! str_starts_with($event, 'refund.')) {
            return null;
        }

        $data = $body['data'] ?? null;
        if (! is_array($data)) {
            return ['valid' => false, 'reason' => 'invalid_signature'];
        }

        if ($this->matchingKoraGateway($data, $signature) === null) {
            return ['valid' => false, 'reason' => 'invalid_signature'];
        }

        if (! in_array($event, ['refund.success', 'refund.failed'], true)) {
            return ['valid' => true, 'supported' => false, 'event' => $event, 'reason' => 'unsupported_event'];
        }

        $reference = $this->scalarString(data_get($data, 'reference')) ?? $this->scalarString(data_get($data, 'refund_reference'));
        $paymentReference = $this->scalarString(data_get($data, 'payment_reference'));

        $rawAmount = data_get($data, 'amount');
        $amountMinor = null;
        if (is_int($rawAmount) || is_float($rawAmount) || (is_string($rawAmount) && is_numeric($rawAmount))) {
            $normalized = number_format((float) $rawAmount, 2, '.', '');
            if ((float) $normalized > 0) {
                $amountMinor = PaymentAllocationService::toMinorUnits($normalized);
            }
        }
        $currency = is_string(data_get($data, 'currency')) ? strtoupper(trim((string) data_get($data, 'currency'))) : null;

        if ($amountMinor === null || $amountMinor <= 0 || ! filled($currency)) {
            return ['valid' => true, 'supported' => true, 'malformed' => true, 'event' => $event, 'reason' => 'invalid_amount_or_currency'];
        }

        [$refund, $resolutionError] = $this->resolveKoraRefundRequest($reference);
        if (! $refund) {
            return [
                'valid' => true,
                'supported' => true,
                'resolved' => false,
                'event' => $event,
                'reason' => $resolutionError,
            ];
        }

        $status = $event === 'refund.success' ? 'processed' : 'failed';

        return [
            'valid' => true,
            'supported' => true,
            'resolved' => true,
            'event' => $event,
            'refund' => $refund,
            'status' => $status,
            'gateway_reference' => $reference,
            'merchant_reference' => $reference,
            'transaction_reference' => $paymentReference,
            'message' => is_string(data_get($data, 'status')) ? (string) data_get($data, 'status') : null,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
        ];
    }

    private function matchingKoraGateway(array $data, string $signature): ?PaymentGateway
    {
        if ($signature === '') {
            return null;
        }
        $canonicalData = json_encode($data);
        if (! is_string($canonicalData)) {
            return null;
        }

        $gateways = PaymentGateway::query()
            ->where('provider', 'korapay')
            ->whereNotNull('secret_key')
            ->orderByDesc('is_default')
            ->get();

        foreach ($gateways as $gateway) {
            $expected = hash_hmac('sha256', $canonicalData, $gateway->secret_key);
            if (hash_equals($expected, strtolower($signature)) || hash_equals($expected, $signature)) {
                return $gateway;
            }
        }

        return null;
    }

    /** @return array{0: ?RefundRequest, 1: ?string} */
    private function resolveKoraRefundRequest(?string $reference): array
    {
        if ($reference === null) {
            return [null, 'missing_refund_identifier'];
        }

        $matches = RefundRequest::query()
            ->with('payment')
            ->where(function ($query): void {
                $query->where('provider', 'korapay')
                    ->orWhereHas('payment', fn ($payment) => $payment->where('provider', 'korapay'));
            })
            ->get()
            ->filter(function (RefundRequest $candidate) use ($reference): bool {
                if (filled($candidate->provider_refund_reference) && hash_equals((string) $candidate->provider_refund_reference, $reference)) {
                    return true;
                }
                $storedKey = $candidate->metadata['provider_idempotency_key'] ?? null;
                $derivedKey = RefundService::deterministicProviderIdempotencyKey($candidate->refund_reference);

                return (is_string($storedKey) && hash_equals($storedKey, $reference))
                    || hash_equals($derivedKey, $reference);
            })
            ->values();

        if ($matches->count() > 1) {
            return [null, 'ambiguous_refund_match'];
        }

        $resolved = $matches->first();

        return $resolved ? [$resolved, null] : [null, 'refund_not_found'];
    }

    private function extractTransactionReference(array $data): ?string
    {
        $direct = $this->scalarString(data_get($data, 'transaction_reference'));
        if ($direct !== null) {
            return $direct;
        }

        $transaction = data_get($data, 'transaction');
        if (is_array($transaction)) {
            return $this->scalarString(data_get($transaction, 'reference')) ?? $this->scalarString(data_get($transaction, 'id'));
        }

        return $this->scalarString($transaction);
    }

    private function scalarString(mixed $value): ?string
    {
        if (! is_scalar($value) || is_bool($value)) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
