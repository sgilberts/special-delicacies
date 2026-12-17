<?php

namespace App\Services\Security;

use App\Models\AccountLoginEvent;
use App\Models\WebAuthnCredential;
use Illuminate\Database\Eloquent\Model;

/**
 * Classify a sign-in attempt from the signals that are actually known.
 *
 * A new device, a new country, a significant location change or an impossible
 * travel indication each contribute to a score; the score is mapped to a
 * classification through configurable thresholds. Nothing here rejects a
 * sign-in on its own: the approved authentication policy still decides, and a
 * mobile network that changes its IP location within one country is not treated
 * as a compromise.
 */
class LoginRiskAssessmentService
{
    private const LEVELS = ['low' => 0, 'medium' => 1, 'high' => 2, 'critical' => 3];

    /**
     * @param  array<string,mixed>  $descriptor
     * @param  array<string,mixed>|null  $location
     * @return array{score:int, level:string, signals:list<array{key:string,label:string,weight:int,detail:?string}>}
     */
    public function assess(Model $account, array $descriptor, ?array $location, bool $isNewDevice, string $method): array
    {
        $weights = (array) config('login-security.risk.weights', []);
        $signals = [];

        $history = $this->successfulHistory($account);
        $previous = $history->last();

        if ($isNewDevice) {
            $signals[] = $this->signal('new_device', 'First sign-in from this device', (int) ($weights['new_device'] ?? 0));
        }

        if ($history->isNotEmpty()) {
            $browsers = $history->pluck('browser_family')->filter()->unique();
            $systems = $history->pluck('os_family')->filter()->unique();

            if ($descriptor['browser_family'] !== 'unknown' && $browsers->isNotEmpty() && ! $browsers->contains($descriptor['browser_family'])) {
                $signals[] = $this->signal('new_browser', 'A browser this account has not used before', (int) ($weights['new_browser'] ?? 0));
            }

            if ($descriptor['os_family'] !== 'unknown' && $systems->isNotEmpty() && ! $systems->contains($descriptor['os_family'])) {
                $signals[] = $this->signal('new_os', 'An operating system this account has not used before', (int) ($weights['new_os'] ?? 0));
            }
        }

        if ($location !== null && $location['country_code'] !== null && $previous !== null
            && $previous->geo_country_code !== null
            && strtoupper((string) $previous->geo_country_code) !== $location['country_code']) {
            $signals[] = $this->signal(
                'new_country',
                'A country this account has not signed in from recently',
                (int) ($weights['new_country'] ?? 0),
                $previous->geo_country.' → '.$location['country']
            );
        }

        $travel = $this->travelSignal($location, $previous, $weights);
        if ($travel !== null) {
            $signals[] = $travel;
        }

        if ($location !== null && ($location['is_vpn'] ?? false)) {
            $signals[] = $this->signal('vpn_proxy', 'The address is reported as a VPN or proxy', (int) ($weights['vpn_proxy'] ?? 0));
        }

        $failed = $this->recentFailures($account);
        if ($failed >= (int) config('login-security.risk.failed_attempt_threshold', 5)) {
            $signals[] = $this->signal(
                'recent_failed_attempts',
                'Several failed sign-in attempts preceded this one',
                (int) ($weights['recent_failed_attempts'] ?? 0),
                $failed.' failed attempts'
            );
        }

        if (str_contains($method, 'passkey') && $this->passkeyIsNew($account)) {
            $signals[] = $this->signal('new_passkey', 'Sign-in used a recently registered passkey', (int) ($weights['new_passkey'] ?? 0));
        }

        $score = min(100, array_sum(array_column($signals, 'weight')));

        return [
            'score' => $score,
            'level' => $this->levelFor($score),
            'signals' => $signals,
        ];
    }

    /** @return list<array{key:string,label:string,weight:int,detail:?string}> */
    public function describe(array $risk): array
    {
        return $risk['signals'] ?? [];
    }

    public function atLeast(string $level, string $threshold): bool
    {
        return (self::LEVELS[$level] ?? 0) >= (self::LEVELS[$threshold] ?? 0);
    }

    /**
     * The previous successful sign-in's approximate location and the distance and
     * elapsed time to this one, for the security email. Null when either location
     * is missing, because a distance is never invented.
     *
     * @param  array<string,mixed>|null  $location
     * @return array{previous_location:string, distance:string, time_between:string}|null
     */
    public function travelSummary(Model $account, ?array $location): ?array
    {
        if ($location === null || $location['latitude'] === null || $location['longitude'] === null) {
            return null;
        }

        $previous = AccountLoginEvent::query()
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->where('result', AccountLoginEvent::RESULT_SUCCESS)
            ->whereNotNull('geo_latitude')
            ->whereNotNull('geo_longitude')
            ->orderByDesc('occurred_at')
            ->first();

        if ($previous === null) {
            return null;
        }

        $distance = GeolocationService::distanceKm(
            (float) $previous->geo_latitude,
            (float) $previous->geo_longitude,
            (float) $location['latitude'],
            (float) $location['longitude'],
        );

        $minutes = max(1, (int) $previous->occurred_at?->diffInMinutes(now(), true));

        return [
            'previous_location' => implode(', ', array_filter([
                $previous->geo_city, $previous->geo_region, $previous->geo_country,
            ])) ?: 'Unknown',
            'distance' => number_format($distance, 0).' km (approximate)',
            'time_between' => $minutes.' minute(s)',
        ];
    }

    public function levelFor(int $score): string
    {
        $thresholds = (array) config('login-security.risk.thresholds', []);
        $level = 'low';

        foreach (['medium', 'high', 'critical'] as $candidate) {
            if ($score >= (int) ($thresholds[$candidate] ?? PHP_INT_MAX)) {
                $level = $candidate;
            }
        }

        return $level;
    }

    /**
     * @param  array<string,mixed>  $weights
     * @return array{key:string,label:string,weight:int,detail:?string}|null
     */
    private function travelSignal(?array $location, ?AccountLoginEvent $previous, array $weights): ?array
    {
        if ($location === null || $previous === null) {
            return null;
        }

        if ($location['latitude'] === null || $location['longitude'] === null
            || $previous->geo_latitude === null || $previous->geo_longitude === null) {
            return null;
        }

        // A low-confidence or missing location is never used to accuse a login.
        if ($location['accuracy'] !== null && $location['accuracy'] < 30) {
            return null;
        }

        $distance = GeolocationService::distanceKm(
            (float) $previous->geo_latitude,
            (float) $previous->geo_longitude,
            (float) $location['latitude'],
            (float) $location['longitude'],
        );

        $minutes = max(
            (int) config('login-security.risk.min_travel_minutes', 1),
            (int) $previous->occurred_at?->diffInMinutes(now(), true)
        );

        $speed = $distance / ($minutes / 60);
        $detail = number_format($distance, 0).' km in '.$minutes.' minute(s)';

        if ($speed > (float) config('login-security.risk.impossible_travel_kmh', 900)) {
            return $this->signal(
                'impossible_travel',
                'Two sign-ins are further apart than normal travel allows',
                (int) ($weights['impossible_travel'] ?? 0),
                $detail
            );
        }

        if ($distance >= (float) config('login-security.risk.significant_distance_km', 500)) {
            return $this->signal(
                'significant_distance',
                'A significant distance from the previous sign-in location',
                (int) ($weights['significant_distance'] ?? 0),
                $detail
            );
        }

        return null;
    }

    /** @return \Illuminate\Support\Collection<int, AccountLoginEvent> */
    private function successfulHistory(Model $account)
    {
        return AccountLoginEvent::query()
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->where('result', AccountLoginEvent::RESULT_SUCCESS)
            ->orderByDesc('occurred_at')
            ->limit(10)
            ->get();
    }

    private function recentFailures(Model $account): int
    {
        $window = (int) config('login-security.risk.failed_attempt_window_minutes', 15);

        return AccountLoginEvent::query()
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->where('result', AccountLoginEvent::RESULT_FAILURE)
            ->where('occurred_at', '>=', now()->subMinutes($window))
            ->count();
    }

    private function passkeyIsNew(Model $account): bool
    {
        $minutes = (int) config('login-security.risk.new_passkey_minutes', 1440);

        return WebAuthnCredential::query()
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->whereNull('revoked_at')
            ->where('created_at', '>=', now()->subMinutes($minutes))
            ->exists();
    }

    /** @return array{key:string,label:string,weight:int,detail:?string} */
    private function signal(string $key, string $label, int $weight, ?string $detail = null): array
    {
        return compact('key', 'label', 'weight', 'detail');
    }
}
