<?php

namespace App\Services\Security;

use App\Models\AccountDevice;
use App\Models\AccountLoginEvent;
use App\Models\AccountLoginSession;
use App\Models\AccountSecurityAlert;

/**
 * Shape login-security records for the API.
 *
 * Raw IP addresses are masked for every ordinary viewer, including the account
 * holder. An authorised security administrator receives the raw address only
 * when the caller passes $sensitive = true, which the admin controllers gate on
 * the `security.login_activity.view_sensitive` permission.
 */
class SecurityPresenter
{
    public function __construct(private readonly DeviceRecognitionService $devices) {}

    public function device(
        AccountDevice $device,
        ?AccountLoginSession $latest,
        bool $isCurrent,
        bool $isBlocked,
        int $activeSessions,
        bool $sensitive = false,
    ): array {
        $status = $isBlocked ? 'blocked' : ($device->isRevoked() ? 'revoked' : 'active');

        return [
            'id' => $device->getKey(),
            'label' => $this->devices->displayName($device),
            'custom_label' => $device->label,
            'category' => $this->devices->categoryName((string) $device->device_category),
            'category_key' => $device->device_category,
            'manufacturer' => null,
            'model' => null,
            'os' => $this->devices->operatingSystemName((string) $device->os_family) ?? 'Unknown',
            'os_key' => $device->os_family,
            'os_version' => $device->os_version,
            'browser' => $device->browser_family !== 'unknown'
                ? ucfirst(str_replace('_', ' ', (string) $device->browser_family))
                : 'Unknown',
            'browser_version' => $device->browser_version,
            'browser_engine' => $device->browser_engine,
            'client_type' => $this->clientTypeLabel((string) $device->client_type),
            'client_type_key' => $device->client_type,
            'app_name' => $device->app_name,
            'app_version' => $device->app_version,
            'first_seen_at' => $device->first_seen_at?->toIso8601String(),
            'last_seen_at' => $device->last_seen_at?->toIso8601String(),
            'recognized_at' => $device->recognized_at?->toIso8601String(),
            'is_recognized' => $device->isRecognized(),
            'is_current' => $isCurrent,
            'is_blocked' => $isBlocked,
            'is_revoked' => $device->isRevoked(),
            'status' => $status,
            'risk_level' => $latest?->risk_level ?? 'low',
            'active_sessions' => $activeSessions,
            'location' => $this->locationFromSession($latest),
            'last_ip' => $this->ipFor($latest?->ip_address, $sensitive),
        ];
    }

    /** The compact device reference embedded in a session or event payload. */
    public function deviceSummary(?AccountDevice $device): ?array
    {
        if ($device === null) {
            return null;
        }

        return [
            'id' => $device->getKey(),
            'label' => $this->devices->displayName($device),
            'category' => $this->devices->categoryName((string) $device->device_category),
            'category_key' => $device->device_category,
            'os' => $this->devices->operatingSystemName((string) $device->os_family) ?? 'Unknown',
            'browser' => $device->browser_family !== 'unknown'
                ? ucfirst(str_replace('_', ' ', (string) $device->browser_family))
                : 'Unknown',
            'client_type' => $this->clientTypeLabel((string) $device->client_type),
        ];
    }

    public function session(AccountLoginSession $session, ?int $currentSessionId, bool $sensitive = false): array
    {
        $status = $session->isRevoked()
            ? 'revoked'
            : ($session->hasExpired() ? 'expired' : 'active');

        return [
            'id' => $session->getKey(),
            'public_id' => $session->public_id,
            'device' => $this->deviceSummary($session->device),
            'auth_method' => $session->auth_method,
            'auth_method_label' => $this->methodLabel($session->auth_method),
            'mfa_satisfied' => $session->mfa_satisfied,
            'remember_me' => $session->remember_me,
            'passkey_used' => $session->passkey_used,
            'authenticated_at' => $session->authenticated_at?->toIso8601String(),
            'last_activity_at' => $session->last_activity_at?->toIso8601String(),
            'expires_at' => $session->expires_at?->toIso8601String(),
            'revoked_at' => $session->revoked_at?->toIso8601String(),
            'revoke_reason' => $session->revoke_reason,
            'ip' => $this->ipFor($session->ip_address, $sensitive),
            'location' => $this->locationFromSession($session),
            'risk_level' => $session->risk_level,
            'status' => $status,
            'is_current' => $currentSessionId !== null && $session->getKey() === $currentSessionId,
        ];
    }

    public function event(AccountLoginEvent $event, bool $sensitive = false): array
    {
        return [
            'id' => $event->getKey(),
            'result' => $event->result,
            'failure_reason' => $event->failure_reason,
            'failure_label' => $this->failureLabel($event->failure_reason),
            'occurred_at' => $event->occurred_at?->toIso8601String(),
            'auth_method' => $event->auth_method,
            'auth_method_label' => $this->methodLabel($event->auth_method),
            'device' => $this->deviceSummary($event->device),
            'device_label' => $event->device
                ? $this->devices->displayName($event->device)
                : ($event->device_category ? $this->devices->categoryName((string) $event->device_category) : 'Unknown device'),
            'device_category' => $event->device_category
                ? $this->devices->categoryName((string) $event->device_category)
                : null,
            'os' => $this->devices->operatingSystemName((string) $event->os_family) ?? 'Unknown',
            'browser' => $event->browser_family !== null && $event->browser_family !== 'unknown'
                ? ucfirst(str_replace('_', ' ', (string) $event->browser_family))
                : 'Unknown',
            'client_type' => $this->clientTypeLabel((string) ($event->client_type ?? 'unknown')),
            'ip' => $this->ipFor($event->ip_address, $sensitive),
            'location' => $this->locationFromEvent($event),
            'risk_level' => $event->risk_level,
            'risk_signals' => array_map(fn (array $signal) => [
                'key' => $signal['key'] ?? null,
                'label' => $signal['label'] ?? null,
                'detail' => $signal['detail'] ?? null,
            ], $event->risk_signals ?? []),
            'is_new_device' => $event->is_new_device,
            'confirmation_status' => $event->confirmation_status,
            'confirmed_at' => $event->confirmed_at?->toIso8601String(),
            'session_status' => $event->session?->isRevoked()
                ? 'revoked'
                : ($event->session !== null ? ($event->session->hasExpired() ? 'expired' : 'active') : null),
        ];
    }

    public function alert(AccountSecurityAlert $alert): array
    {
        return [
            'id' => $alert->getKey(),
            'type' => $alert->type,
            'type_label' => $this->alertTypeLabel($alert->type),
            'risk_level' => $alert->risk_level,
            'title' => $alert->title,
            'message' => $alert->message,
            'status' => $alert->status,
            'created_at' => $alert->created_at?->toIso8601String(),
            'notified_at' => $alert->notified_at?->toIso8601String(),
            'notification_error' => $alert->notification_error,
            'reviewed_at' => $alert->reviewed_at?->toIso8601String(),
            'review_notes' => $alert->review_notes,
            'event_id' => $alert->account_login_event_id,
            'device_label' => $alert->device ? $this->devices->displayName($alert->device) : null,
            'location' => $alert->event !== null ? $this->locationFromEvent($alert->event) : null,
        ];
    }

    /** @return array<string,mixed> */
    public function locationFromSession(?AccountLoginSession $session): array
    {
        if ($session === null) {
            return $this->unavailableLocation();
        }

        return $this->locationPayload(
            $session->geo_country_code,
            $session->geo_country,
            $session->geo_region,
            $session->geo_city,
            $session->geo_latitude,
            $session->geo_longitude,
            $session->geo_confidence,
        );
    }

    /** @return array<string,mixed> */
    public function locationFromEvent(AccountLoginEvent $event): array
    {
        return $this->locationPayload(
            $event->geo_country_code,
            $event->geo_country,
            $event->geo_region,
            $event->geo_city,
            $event->geo_latitude,
            $event->geo_longitude,
            $event->geo_confidence,
        );
    }

    /** @return array<string,mixed> */
    private function locationPayload(
        ?string $countryCode,
        ?string $country,
        ?string $region,
        ?string $city,
        ?float $latitude,
        ?float $longitude,
        ?int $confidence,
    ): array {
        $parts = array_filter([$city, $region, $country]);
        $available = $parts !== [] || $countryCode !== null;

        return [
            'available' => $available,
            'city' => $city,
            'region' => $region,
            'country' => $country,
            'country_code' => $countryCode,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'confidence' => $confidence,
            'label' => $available ? implode(', ', $parts) : 'Location unavailable',
            'notice' => $available
                ? 'Approximate location derived from the network address, not the device’s exact position.'
                : 'We could not determine an approximate location for this connection.',
        ];
    }

    /** @return array<string,mixed> */
    private function unavailableLocation(): array
    {
        return $this->locationPayload(null, null, null, null, null, null, null);
    }

    public function ipFor(?string $ip, bool $sensitive): ?string
    {
        if ($ip === null || $ip === '') {
            return null;
        }

        return $sensitive ? $ip : $this->maskIp($ip);
    }

    public function maskIp(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $parts = explode('.', $ip);

            return $parts[0].'.'.$parts[1].'.•••.•••';
        }

        $groups = explode(':', $ip);

        return implode(':', array_slice($groups, 0, 2)).':••••';
    }

    public function clientTypeLabel(string $clientType): string
    {
        return match ($clientType) {
            'web' => 'Web browser',
            'android_app' => 'Android application',
            'ios_app' => 'iOS application',
            'native_app' => 'Mobile application',
            default => 'Unknown client',
        };
    }

    public function methodLabel(?string $method): string
    {
        return match ($method) {
            'password' => 'Password',
            'password_totp' => 'Password and authenticator code',
            'password_recovery_code' => 'Password and recovery code',
            'passkey' => 'Passkey',
            'passkey_totp' => 'Passkey and authenticator code',
            'trusted_device' => 'Password and trusted device',
            'registration' => 'New account',
            'blocked_device' => 'Blocked device',
            null => 'Not recorded',
            default => ucfirst(str_replace('_', ' ', $method)),
        };
    }

    public function failureLabel(?string $reason): ?string
    {
        return match ($reason) {
            'invalid_password' => 'Incorrect password',
            'unknown_account' => 'No account matched the identifier',
            'inactive_account' => 'Account deactivated',
            'invalid_second_factor' => 'Incorrect second factor',
            'blocked_device' => 'Blocked device',
            'passkey_failed' => 'Passkey verification failed',
            null => null,
            default => ucfirst(str_replace('_', ' ', $reason)),
        };
    }

    public function alertTypeLabel(string $type): string
    {
        return match ($type) {
            AccountSecurityAlert::TYPE_NEW_DEVICE => 'New device',
            AccountSecurityAlert::TYPE_SUSPICIOUS_LOGIN => 'Suspicious sign-in',
            AccountSecurityAlert::TYPE_IMPOSSIBLE_TRAVEL => 'Impossible travel',
            AccountSecurityAlert::TYPE_BLOCKED_DEVICE_ATTEMPT => 'Blocked device attempt',
            AccountSecurityAlert::TYPE_LOGIN_REPORTED => 'Reported sign-in',
            AccountSecurityAlert::TYPE_SESSION_REVOKED => 'Session revoked',
            AccountSecurityAlert::TYPE_DEVICE_BLOCKED => 'Device blocked',
            'device_unblocked' => 'Device unblocked',
            default => ucfirst(str_replace('_', ' ', $type)),
        };
    }
}
