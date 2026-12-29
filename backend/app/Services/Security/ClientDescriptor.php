<?php

namespace App\Services\Security;

use App\Services\RestaurantBranding;
use Illuminate\Http\Request;

/**
 * Describe the client that made a request from the information it presents.
 *
 * This is deliberately conservative. It reads the User-Agent the browser or
 * application sent and, for a native application, an approved client identifier
 * from the server's own configuration. It never fingerprints the browser, never
 * reads installed fonts, canvas, audio, keystrokes or hardware identifiers, and
 * it never claims precision the User-Agent does not support: an unrecognised or
 * reduced User-Agent is reported as unknown.
 */
class ClientDescriptor
{
    /**
     * @return array{
     *     device_category:string, os_family:string, os_version:?string,
     *     browser_family:string, browser_version:?string, browser_engine:?string,
     *     client_type:string, app_name:?string, app_version:?string, user_agent:?string
     * }
     */
    public static function fromRequest(Request $request): array
    {
        $userAgent = trim((string) $request->userAgent());
        $native = self::nativeClient($request);
        $os = self::detectOperatingSystem($userAgent);
        $browser = self::detectBrowser($userAgent);

        $clientType = $native['type'] ?? 'web';
        $category = $native['device_category'] ?? self::detectCategory($userAgent, $os['family'], $clientType);

        return [
            'device_category' => $category,
            'os_family' => $os['family'],
            'os_version' => $os['version'],
            'browser_family' => $browser['family'],
            'browser_version' => $browser['version'],
            'browser_engine' => $browser['engine'],
            'client_type' => $clientType,
            'app_name' => $native['name'] ?? null,
            'app_version' => $native['version'] ?? null,
            'user_agent' => $userAgent === '' ? null : mb_substr($userAgent, 0, 1000),
        ];
    }

    /**
     * A native client is identified only by an approved identifier presented in
     * a header and matched against server-side configuration. A User-Agent that
     * merely mentions Android or iOS is never treated as an application.
     *
     * @return array{type:string, name:string, version:?string, device_category:string}|null
     */
    private static function nativeClient(Request $request): ?array
    {
        $clientId = trim((string) $request->header('X-Client-Id', ''));
        if ($clientId === '') {
            return null;
        }

        $approved = (array) config('login-security.native_clients', []);
        $client = $approved[$clientId] ?? null;
        if (! is_array($client)) {
            return null;
        }

        $type = (string) ($client['type'] ?? 'native_app');
        if (! in_array($type, ['android_app', 'ios_app', 'native_app'], true)) {
            return null;
        }

        $version = trim((string) $request->header('X-Client-Version', ''));

        return [
            'type' => $type,
            'name' => (string) ($client['name'] ?? app(RestaurantBranding::class)->name().' App'),
            'version' => $version === '' ? null : mb_substr($version, 0, 40),
            'device_category' => (string) ($client['device_category'] ?? 'smartphone'),
        ];
    }

    /** @return array{family:string, version:?string} */
    private static function detectOperatingSystem(string $ua): array
    {
        if ($ua === '') {
            return ['family' => 'unknown', 'version' => null];
        }

        // iPad must be tested before the generic Macintosh branch: iPadOS
        // reports "Macintosh" in its desktop-class User-Agent.
        if (preg_match('/iPad/i', $ua) === 1) {
            $version = preg_match('/OS (\d+[._]\d+(?:[._]\d+)?)/', $ua, $m) === 1
                ? str_replace('_', '.', $m[1]) : null;

            return ['family' => 'ipados', 'version' => $version];
        }

        if (preg_match('/Android/i', $ua) === 1) {
            $version = preg_match('/Android (\d+(?:\.\d+)*)/', $ua, $m) === 1 ? $m[1] : null;

            return ['family' => 'android', 'version' => $version];
        }

        if (preg_match('/iPhone|iPod/i', $ua) === 1) {
            $version = preg_match('/OS (\d+[._]\d+(?:[._]\d+)?)/', $ua, $m) === 1
                ? str_replace('_', '.', $m[1]) : null;

            return ['family' => 'ios', 'version' => $version];
        }

        if (preg_match('/CrOS/i', $ua) === 1) {
            return ['family' => 'chromeos', 'version' => null];
        }

        if (preg_match('/Windows Phone/i', $ua) === 1) {
            return ['family' => 'windows', 'version' => 'Phone'];
        }

        if (preg_match('/Windows NT ([\d.]+)/', $ua, $m) === 1) {
            $versions = [
                '10.0' => '10/11',
                '6.3' => '8.1',
                '6.2' => '8',
                '6.1' => '7',
                '6.0' => 'Vista',
                '5.1' => 'XP',
            ];

            return ['family' => 'windows', 'version' => $versions[$m[1]] ?? $m[1]];
        }

        if (preg_match('/Mac OS X ([\d_.]+)/', $ua, $m) === 1) {
            return ['family' => 'macos', 'version' => str_replace('_', '.', $m[1])];
        }

        if (preg_match('/Linux/i', $ua) === 1) {
            return ['family' => 'linux', 'version' => null];
        }

        return ['family' => 'unknown', 'version' => null];
    }

    /** @return array{family:string, version:?string, engine:?string} */
    private static function detectBrowser(string $ua): array
    {
        if ($ua === '') {
            return ['family' => 'unknown', 'version' => null, 'engine' => null];
        }

        // Order matters: a Chrome-based browser also names Chrome and Safari.
        $rules = [
            ['edge', '/Edg(?:A|iOS)?\/([\d.]+)/', 'edge'],
            ['samsung_internet', '/SamsungBrowser\/([\d.]+)/', 'blink'],
            ['opera', '/(?:OPR|Opera)\/([\d.]+)/', 'blink'],
            ['chrome', '/(?:Chrome|CriOS)\/([\d.]+)/', 'blink'],
            ['firefox', '/(?:Firefox|FxiOS)\/([\d.]+)/', 'gecko'],
            ['internet_explorer', '/(?:MSIE |rv:)([\d.]+).*Trident/', 'trident'],
            ['safari', '/Version\/([\d.]+).*Safari\//', 'webkit'],
        ];

        foreach ($rules as [$family, $pattern, $engine]) {
            if (preg_match($pattern, $ua, $m) === 1) {
                // iOS browsers all run on WebKit regardless of their brand.
                if (preg_match('/iPhone|iPad|iPod/i', $ua) === 1) {
                    $engine = 'webkit';
                }

                return ['family' => $family, 'version' => $m[1], 'engine' => $engine];
            }
        }

        return ['family' => 'unknown', 'version' => null, 'engine' => null];
    }

    private static function detectCategory(string $ua, string $osFamily, string $clientType): string
    {
        if ($clientType !== 'web') {
            return 'unknown';
        }

        if (preg_match('/iPad/i', $ua) === 1) {
            return 'tablet';
        }

        if (preg_match('/Android/i', $ua) === 1) {
            return preg_match('/Mobile/i', $ua) === 1 ? 'smartphone' : 'tablet';
        }

        if (preg_match('/iPhone|iPod|Windows Phone|BlackBerry|IEMobile|Opera Mini/i', $ua) === 1) {
            return 'smartphone';
        }

        if (in_array($osFamily, ['windows', 'macos', 'linux', 'chromeos'], true)) {
            // A User-Agent cannot distinguish a laptop from a desktop computer,
            // so the category is reported as desktop and the interface says so.
            return 'desktop';
        }

        return $ua === '' ? 'unknown' : 'other';
    }
}
