<?php

namespace App\Services\Security;

use App\Models\AccountDevice;
use App\Models\AccountLoginEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Device recognition.
 *
 * A random 32-byte identifier is stored in an HttpOnly cookie and only its
 * SHA-256 hash is persisted, so the stored record cannot be replayed as a
 * credential. The identifier is account scoped: the same browser has one device
 * record per account it signs in to. It is an additional risk signal and never
 * replaces a password, TOTP code, passkey or recovery code.
 */
class DeviceRecognitionService
{
    public function cookieName(): string
    {
        return (string) config('login-security.device_cookie', 'sd_device');
    }

    /** The recognition identifier presented by the request, when well formed. */
    public function identifier(Request $request): ?string
    {
        $value = $request->cookie($this->cookieName());

        return is_string($value) && preg_match('/^[a-f0-9]{64}$/', $value) === 1 ? $value : null;
    }

    public function hash(string $identifier): string
    {
        return hash('sha256', $identifier);
    }

    /** The device this request already belongs to, without creating anything. */
    public function find(Model $account, Request $request): ?AccountDevice
    {
        $identifier = $this->identifier($request);
        if ($identifier === null) {
            return null;
        }

        return $this->query($account)->where('device_key', $this->hash($identifier))->first();
    }

    /**
     * Resolve (or create) the device for this request.
     *
     * @return array{device:AccountDevice, identifier:string, issued:bool, is_new:bool}
     */
    public function resolveOrCreate(Model $account, Request $request): array
    {
        $identifier = $this->identifier($request);
        $issued = false;

        if ($identifier === null) {
            $identifier = bin2hex(random_bytes(32));
            $issued = true;
        }

        $descriptor = ClientDescriptor::fromRequest($request);
        $device = $this->query($account)->where('device_key', $this->hash($identifier))->first();

        if ($device !== null) {
            $isNew = ! $device->events()->where('result', AccountLoginEvent::RESULT_SUCCESS)->exists();

            $device->fill($descriptor);
            $device->last_seen_at = now();
            $device->save();

            return ['device' => $device, 'identifier' => $identifier, 'issued' => $issued, 'is_new' => $isNew];
        }

        $device = AccountDevice::create(array_merge($descriptor, [
            'authenticatable_type' => $account->getMorphClass(),
            'authenticatable_id' => $account->getKey(),
            'device_key' => $this->hash($identifier),
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]));

        return ['device' => $device, 'identifier' => $identifier, 'issued' => true, 'is_new' => true];
    }

    /** Refresh the client detail of a known device without touching its label. */
    public function touch(AccountDevice $device, Request $request): void
    {
        $device->fill(ClientDescriptor::fromRequest($request));
        $device->last_seen_at = now();
        $device->save();
    }

    public function attachCookie(Response $response, string $identifier, Request $request): Response
    {
        $days = max(1, (int) config('login-security.device_cookie_days', 365));

        return $response->withCookie(Cookie::create(
            $this->cookieName(),
            $identifier,
            now()->addDays($days),
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_LAX,
        ));
    }

    public function clearCookie(Response $response, Request $request): Response
    {
        return $response->withCookie(Cookie::create(
            $this->cookieName(),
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

    /**
     * The name shown for a device: the account holder's own label when set,
     * otherwise a factual description of the client that was seen.
     */
    public function displayName(AccountDevice $device): string
    {
        $label = trim((string) $device->label);
        if ($label !== '') {
            return $label;
        }

        $browser = ucfirst(str_replace('_', ' ', (string) $device->browser_family));
        $os = $this->operatingSystemName((string) $device->os_family);

        if ($browser !== 'Unknown' && $os !== null) {
            return $browser.' on '.$os;
        }

        if ($os !== null) {
            return $os;
        }

        return $this->categoryName((string) $device->device_category);
    }

    public function operatingSystemName(string $family): ?string
    {
        return match ($family) {
            'android' => 'Android',
            'ios' => 'iOS',
            'ipados' => 'iPadOS',
            'windows' => 'Windows',
            'macos' => 'macOS',
            'linux' => 'Linux',
            'chromeos' => 'ChromeOS',
            default => null,
        };
    }

    public function categoryName(string $category): string
    {
        return match ($category) {
            'smartphone' => 'Smartphone',
            'tablet' => 'Tablet',
            'laptop' => 'Laptop',
            'desktop' => 'Desktop or laptop',
            'other' => 'Other device',
            default => 'Unknown device',
        };
    }

    /** @return \Illuminate\Database\Eloquent\Builder<AccountDevice> */
    private function query(Model $account)
    {
        return AccountDevice::query()
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey());
    }
}
