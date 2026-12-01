<?php

namespace App\Services\Marketing;

use App\Models\Customer;
use App\Models\MarketingConsentEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Marketing consent (decision M1 — unresolved; the restrictive default is applied).
 *
 * Consent is explicit, per channel, and append-only: current consent is the
 * latest event for that customer and channel, and no event means no consent.
 *
 * It is deliberately separate from `notification_preferences`. Receiving an order
 * confirmation, a delivery update or a receipt is a transactional message and is
 * never treated as marketing consent; withdrawing marketing consent never turns
 * transactional email or SMS off.
 */
class MarketingConsentService
{
    /** @return list<string> */
    public function channels(): array
    {
        return array_values(config('marketing.consent.channels', ['email']));
    }

    public function current(Customer $customer, string $channel): ?MarketingConsentEvent
    {
        return MarketingConsentEvent::query()
            ->where('customer_id', $customer->id)
            ->where('channel', $channel)
            ->orderByDesc('id')
            ->first();
    }

    public function hasConsent(Customer $customer, string $channel): bool
    {
        return $this->current($customer, $channel)?->state === MarketingConsentEvent::STATE_GRANTED;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function summary(Customer $customer): array
    {
        $summary = [];

        foreach ($this->channels() as $channel) {
            $event = $this->current($customer, $channel);
            $summary[$channel] = [
                'consented' => $event?->state === MarketingConsentEvent::STATE_GRANTED,
                'state' => $event?->state,
                'source' => $event?->source,
                'recorded_at' => $event?->recorded_at,
                'channel_available' => $this->channelAvailable($customer, $channel),
            ];
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function record(Customer $customer, array $input, string $source = 'staff', ?User $actor = null, ?Request $request = null): MarketingConsentEvent
    {
        $channel = (string) ($input['channel'] ?? '');
        $state = (string) ($input['state'] ?? '');

        if (! in_array($channel, $this->channels(), true)) {
            throw ValidationException::withMessages(['channel' => ['That marketing channel is not available.']]);
        }

        if (! in_array($state, [MarketingConsentEvent::STATE_GRANTED, MarketingConsentEvent::STATE_WITHDRAWN], true)) {
            throw ValidationException::withMessages(['state' => ['Consent must be granted or withdrawn.']]);
        }

        if (! in_array($source, config('marketing.consent.sources', ['portal']), true)) {
            throw ValidationException::withMessages(['source' => ['Unknown consent source.']]);
        }

        $current = $this->current($customer, $channel);
        if ($current?->state === $state) {
            // Idempotent: recording the same state again is not a new event.
            return $current;
        }

        return DB::transaction(fn (): MarketingConsentEvent => MarketingConsentEvent::create([
            'customer_id' => $customer->id,
            'channel' => $channel,
            'state' => $state,
            'source' => $source,
            'lawful_basis_note' => isset($input['lawful_basis_note']) ? substr(trim((string) $input['lawful_basis_note']), 0, 255) : null,
            'recorded_by' => $actor?->id,
            'recorded_at' => now(),
            'ip_address' => $request?->ip(),
        ]));
    }

    /**
     * The customer's own preference update from the portal.
     *
     * @param  array<string, mixed>  $preferences
     * @return array<string, array<string, mixed>>
     */
    public function updateFromPortal(Customer $customer, array $preferences, ?Request $request = null): array
    {
        foreach ($this->channels() as $channel) {
            if (! array_key_exists($channel, $preferences)) {
                continue;
            }

            $this->record($customer, [
                'channel' => $channel,
                'state' => (bool) $preferences[$channel] ? MarketingConsentEvent::STATE_GRANTED : MarketingConsentEvent::STATE_WITHDRAWN,
            ], 'portal', null, $request);
        }

        return $this->summary($customer);
    }

    /**
     * Customers who may receive marketing on a channel: the latest consent event
     * is `granted` *and* the channel is verified (M6 default).
     */
    public function consentedQuery(string $channel)
    {
        $query = Customer::query()
            ->whereNull('archived_at')
            ->where('is_active', true)
            ->whereExists(function ($exists) use ($channel): void {
                $exists->select(DB::raw(1))
                    ->from('marketing_consent_events as mce')
                    ->whereColumn('mce.customer_id', 'customers.id')
                    ->where('mce.channel', $channel)
                    ->where('mce.state', MarketingConsentEvent::STATE_GRANTED)
                    ->whereRaw(
                        'mce.id = (select max(m2.id) from marketing_consent_events m2 where m2.customer_id = customers.id and m2.channel = mce.channel)',
                    );
            });

        if (config('marketing.consent.require_verified_channel', true)) {
            if ($channel === MarketingConsentEvent::CHANNEL_EMAIL) {
                $query->whereNotNull('email_verified_at')->whereNotNull('email');
            }

            if ($channel === MarketingConsentEvent::CHANNEL_SMS) {
                $query->whereNotNull('phone_verified_at')->whereNotNull('phone');
            }
        }

        return $query;
    }

    private function channelAvailable(Customer $customer, string $channel): bool
    {
        return match ($channel) {
            MarketingConsentEvent::CHANNEL_EMAIL => $customer->email !== null && $customer->email_verified_at !== null,
            MarketingConsentEvent::CHANNEL_SMS => $customer->phone_verified_at !== null,
            default => false,
        };
    }
}
