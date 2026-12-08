<?php

namespace App\Services\Communication;

use App\Models\CommunicationDelivery;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Records email/SMS delivery attempts without ever storing the OTP or the full
 * recipient address.
 */
class CommunicationDeliveryLogger
{
    public function record(
        string $channel,
        string $provider,
        string $purpose,
        string $recipient,
        string $status,
        ?string $failureCategory = null,
        ?string $providerReference = null,
        array $meta = [],
    ): ?CommunicationDelivery {
        try {
            return CommunicationDelivery::query()->create([
                'channel' => $channel,
                'provider' => $provider,
                'purpose' => $purpose,
                'recipient_hash' => hash('sha256', mb_strtolower(trim($recipient))),
                'status' => $status,
                'failure_category' => $failureCategory,
                'provider_reference' => $providerReference,
                'meta' => $meta === [] ? null : $meta,
                'created_at' => now(),
            ]);
        } catch (Throwable) {
            // Logging a delivery must never break the recovery request itself.
            return null;
        }
    }

    /** @return Collection<int, CommunicationDelivery> */
    public function recent(int $limit = 25): Collection
    {
        try {
            return CommunicationDelivery::query()->orderByDesc('id')->limit($limit)->get();
        } catch (Throwable) {
            return collect();
        }
    }
}
