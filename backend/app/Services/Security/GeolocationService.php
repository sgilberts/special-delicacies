<?php

namespace App\Services\Security;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Approximate IP geolocation.
 *
 * No provider is enabled by default: with `provider = none` no third party ever
 * receives a visitor's IP address and the interface honestly reports that the
 * location is unavailable. A project owner may enable a self-hosted dataset
 * (`local`), an endpoint they control (`http`) or, in tests, a fixture map.
 *
 * Every failure path returns null. A geolocation outage never blocks a sign-in.
 * Results are cached per address so a repeated login does not repeat a lookup.
 */
class GeolocationService
{
    private const UNAVAILABLE = ['unavailable' => true];

    /**
     * @return array{country_code:?string,country:?string,region:?string,city:?string,latitude:?float,longitude:?float,accuracy:?int,isp:?string,is_vpn:bool,provider:string}|null
     */
    public function locate(?string $ip): ?array
    {
        if (! $this->isPublicAddress($ip)) {
            return null;
        }

        $provider = (string) config('login-security.geolocation.provider', 'none');
        if (! in_array($provider, ['local', 'http', 'fixture'], true)) {
            return null;
        }

        $cacheKey = 'login-security:geo:'.sha1((string) $ip);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return ($cached['unavailable'] ?? false) ? null : $cached;
        }

        $result = match ($provider) {
            'fixture' => $this->fromFixture((string) $ip),
            'local' => $this->fromLocalDataset((string) $ip),
            'http' => $this->fromEndpoint((string) $ip),
            default => null,
        };

        $minutes = max(1, (int) config('login-security.geolocation.cache_minutes', 1440));
        Cache::put($cacheKey, $result ?? self::UNAVAILABLE, now()->addMinutes($minutes));

        return $result;
    }

    /** Private, loopback and reserved addresses are never looked up. */
    public function isPublicAddress(?string $ip): bool
    {
        if (! is_string($ip) || $ip === '') {
            return false;
        }

        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }

    /** @return array<string,mixed>|null */
    private function fromFixture(string $ip): ?array
    {
        $fixtures = (array) config('login-security.geolocation.fixture', []);
        $entry = $fixtures[$ip] ?? null;

        return is_array($entry) ? $this->normalise($entry, 'fixture') : null;
    }

    /**
     * A self-hosted dataset: a JSON object of CIDR ranges (or exact addresses)
     * to location records. Only the ranges in the file are ever known.
     *
     * @return array<string,mixed>|null
     */
    private function fromLocalDataset(string $ip): ?array
    {
        $path = (string) config('login-security.geolocation.local_file', '');
        if ($path === '' || ! is_readable($path)) {
            return null;
        }

        try {
            $dataset = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        if (! is_array($dataset)) {
            return null;
        }

        foreach ($dataset as $range => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            if ($range === $ip || (str_contains((string) $range, '/') && $this->inCidr($ip, (string) $range))) {
                return $this->normalise($entry, 'local');
            }
        }

        return null;
    }

    /**
     * An endpoint the owner has configured. The response must use the documented
     * JSON contract; anything else is treated as unavailable.
     *
     * @return array<string,mixed>|null
     */
    private function fromEndpoint(string $ip): ?array
    {
        $endpoint = trim((string) config('login-security.geolocation.endpoint', ''));
        if ($endpoint === '') {
            return null;
        }

        $url = str_contains($endpoint, '{ip}') ? str_replace('{ip}', rawurlencode($ip), $endpoint) : $endpoint;

        try {
            $request = Http::timeout(max(1, (int) config('login-security.geolocation.timeout_seconds', 2)))
                ->acceptJson();

            $apiKey = (string) config('login-security.geolocation.api_key', '');
            if ($apiKey !== '') {
                $request = $request->withHeaders(['X-Api-Key' => $apiKey]);
            }

            $response = $request->get($url);
            if (! $response->successful()) {
                return null;
            }

            $payload = $response->json();

            return is_array($payload) ? $this->normalise($payload, 'http') : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @param array<string,mixed> $entry */
    private function normalise(array $entry, string $provider): ?array
    {
        $countryCode = isset($entry['country_code']) ? strtoupper(substr((string) $entry['country_code'], 0, 2)) : null;
        $city = $this->stringOrNull($entry['city'] ?? null);

        if ($countryCode === null && $city === null) {
            return null;
        }

        $accuracy = isset($entry['accuracy']) && is_numeric($entry['accuracy'])
            ? max(0, min(100, (int) $entry['accuracy']))
            : null;

        return [
            'country_code' => $countryCode,
            'country' => $this->stringOrNull($entry['country'] ?? null),
            'region' => $this->stringOrNull($entry['region'] ?? null),
            'city' => $city,
            'latitude' => isset($entry['latitude']) && is_numeric($entry['latitude']) ? (float) $entry['latitude'] : null,
            'longitude' => isset($entry['longitude']) && is_numeric($entry['longitude']) ? (float) $entry['longitude'] : null,
            'accuracy' => $accuracy,
            'isp' => $this->stringOrNull($entry['isp'] ?? null),
            'is_vpn' => (bool) ($entry['is_vpn'] ?? false),
            'provider' => $provider,
        ];
    }

    private function stringOrNull(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : mb_substr($value, 0, 120);
    }

    private function inCidr(string $ip, string $cidr): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }

        [$subnet, $bits] = array_pad(explode('/', $cidr, 2), 2, '32');
        if (filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }

        $bits = (int) $bits;
        if ($bits < 0 || $bits > 32) {
            return false;
        }

        $mask = $bits === 0 ? 0 : (-1 << (32 - $bits));

        return (ip2long($ip) & $mask) === (ip2long($subnet) & $mask);
    }

    /**
     * Great-circle distance in kilometres between two coordinates.
     */
    public static function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earth = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return round($earth * 2 * atan2(sqrt($a), sqrt(1 - $a)), 1);
    }
}
