<?php

namespace App\Services\Deployment;

use App\Models\DeploymentAccessCredential;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Cookie;

final class DeploymentAccessService
{
    public const COOKIE = 'deployment_access_session';

    public const SESSION_MINUTES = 480;

    public const PAIRING_MINUTES = 60;

    public function issue(string $label): array
    {
        $pairingCode = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $credential = DeploymentAccessCredential::create([
            'label' => mb_substr(trim($label) ?: 'Deployment manager', 0, 120),
            'pairing_hash' => hash('sha256', $pairingCode),
            'pairing_expires_at' => now()->addMinutes(self::PAIRING_MINUTES),
        ]);
        Log::notice('Independent deployment access pairing created.', [
            'credential_id' => $credential->id,
            'label' => $credential->label,
        ]);

        return [$credential, $pairingCode];
    }

    public function pair(string $pairingCode): ?array
    {
        $hash = hash('sha256', trim($pairingCode));

        return DB::transaction(function () use ($hash): ?array {
            $credential = DeploymentAccessCredential::query()
                ->where('pairing_hash', $hash)
                ->whereNull('revoked_at')
                ->where('pairing_expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if ($credential === null) {
                return null;
            }

            $session = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $expiresAt = now()->addMinutes(self::SESSION_MINUTES);
            $credential->forceFill([
                'pairing_hash' => null,
                'pairing_expires_at' => null,
                'session_hash' => hash('sha256', $session),
                'session_expires_at' => $expiresAt,
                'last_used_at' => now(),
            ])->save();

            return [$credential, $session, $expiresAt];
        });
    }

    public function credentialFor(Request $request): ?DeploymentAccessCredential
    {
        $session = (string) $request->cookie(self::COOKIE, '');
        if ($session === '') {
            return null;
        }

        return DeploymentAccessCredential::query()
            ->where('session_hash', hash('sha256', $session))
            ->whereNull('revoked_at')
            ->where('session_expires_at', '>', now())
            ->first();
    }

    public function revokeSession(Request $request): void
    {
        $credential = $this->credentialFor($request);
        $credential?->forceFill(['session_hash' => null, 'session_expires_at' => null])->save();
    }

    public function revoke(int $id): bool
    {
        $credential = DeploymentAccessCredential::query()->find($id);
        if ($credential === null || $credential->revoked_at !== null) {
            return false;
        }
        $credential->forceFill([
            'revoked_at' => now(),
            'pairing_hash' => null,
            'session_hash' => null,
            'pairing_expires_at' => null,
            'session_expires_at' => null,
        ])->save();
        Log::notice('Independent deployment access credential revoked.', [
            'credential_id' => $credential->id,
            'label' => $credential->label,
        ]);

        return true;
    }

    public function authorized(Request $request): bool
    {
        $user = $request->user();
        if ($user instanceof User && $user->hasRole('super-admin')) {
            return $user->hasEnabledTwoFactor();
        }

        return $this->credentialFor($request) !== null;
    }

    public function assertAuthorized(Request $request, string $message): void
    {
        abort_unless($this->authorized($request), 403, $message);
    }

    public function protectCookie(Request $request, string $session, \DateTimeInterface $expiresAt): Cookie
    {
        return cookie(
            self::COOKIE,
            $session,
            max(0, now()->diffInMinutes($expiresAt)),
            '/',
            null,
            $request->isSecure() || app()->environment('production'),
            true,
            false,
            'strict',
        );
    }

    public function clearCookie(Request $request): Cookie
    {
        return cookie(self::COOKIE, '', -1, '/', null, $request->isSecure() || app()->environment('production'), true, false, 'strict');
    }

    public function originAllowed(Request $request): bool
    {
        $origin = (string) $request->headers->get('Origin', '');
        if ($origin === '') {
            return false;
        }

        $allowed = [rtrim($request->getSchemeAndHttpHost(), '/')];
        foreach ((array) config('cors.allowed_origins', []) as $configured) {
            if (is_string($configured) && $configured !== '*' && preg_match('#^https?://#i', $configured) === 1) {
                $allowed[] = rtrim($configured, '/');
            }
        }
        $frontend = trim((string) config('app.frontend_url', ''));
        if ($frontend !== '') {
            $allowed[] = rtrim($frontend, '/');
        }

        return in_array(rtrim($origin, '/'), array_unique($allowed), true);
    }
}
