<?php

namespace App\Services\Security;

use App\Mail\AccountSecurityMail;
use App\Models\AccountBlockedDevice;
use App\Models\AccountDevice;
use App\Models\AccountLoginEvent;
use App\Models\AccountLoginSession;
use App\Models\AccountSecurityAlert;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Start, list and revoke account login sessions, and record the login events
 * that accompany them.
 *
 * Instrumentation is deliberately isolated from the authentication decision: a
 * failure while recording a device, a location or an alert is reported and never
 * turns a valid sign-in into an error. Revocation, on the other hand, is
 * authoritative: the Sanctum token is deleted, so the backend rejects the next
 * request with that session regardless of what the browser still holds.
 */
class AccountSessionService
{
    public function __construct(
        private readonly DeviceRecognitionService $devices,
        private readonly GeolocationService $geolocation,
        private readonly LoginRiskAssessmentService $risk,
        private readonly SecurityAlertService $alerts,
        private readonly SecurityBroadcaster $broadcaster,
        private readonly SecurityNotificationService $notifications,
        private readonly SecurityConfirmationService $confirmations,
    ) {}

    /**
     * Refuse a sign-in from a device the account has blocked.
     *
     * The credentials have already been verified at this point, so the response
     * reveals nothing to an anonymous visitor. The attempt is recorded and the
     * account owner is notified.
     */
    public function blockedDeviceResponse(Model $account, Request $request): ?JsonResponse
    {
        $device = $this->devices->find($account, $request);
        if ($device === null) {
            return null;
        }

        $blocked = AccountBlockedDevice::query()
            ->where('account_device_id', $device->getKey())
            ->whereNull('unblocked_at')
            ->exists();

        if (! $blocked) {
            return null;
        }

        $this->recordFailure($account, $request, 'blocked_device', (string) $account->getAttribute('email'), 'blocked_device', $device);

        $alert = $this->alerts->raise(
            $account,
            AccountSecurityAlert::TYPE_BLOCKED_DEVICE_ATTEMPT,
            'high',
            'A blocked device tried to sign in',
            'A sign-in attempt came from a device blocked on this account. The attempt was refused.',
            null,
            $device,
        );

        $this->alerts->notify($alert, $account, AccountSecurityMail::SUSPICIOUS_LOGIN, [
            'account_name' => (string) $account->getAttribute('name'),
            'occurred_at' => now()->timezone(config('app.timezone'))->format('j F Y, g:i A T'),
            'device_label' => $this->devices->displayName($device),
            'device_category' => $this->devices->categoryName((string) $device->device_category),
            'risk_level' => 'high',
            'risk_reasons' => 'A sign-in was attempted from a device blocked on this account',
            'location' => 'Location unavailable',
            'location_unavailable' => true,
            'actions' => [
                ['label' => 'Review my login devices', 'url' => $this->notifications->securityUrl($account)],
            ],
        ], $this->notifications);

        return response()->json([
            'success' => false,
            'code' => 'device_blocked',
            'message' => 'This device has been blocked from this account. Lift the block from your login devices page, or sign in on a different device.',
        ], Response::HTTP_FORBIDDEN);
    }

    /**
     * Record a completed sign-in: the device, the session, the login event, the
     * risk classification, the account's alerts and the security email.
     *
     * @param  array{method?:string, remember?:bool, minutes?:?int, mfa_satisfied?:bool, passkey_used?:bool}  $options
     * @return array{session:AccountLoginSession, event:AccountLoginEvent, device:AccountDevice, identifier:string, issued:bool, risk:array}
     */
    public function start(Model $account, Request $request, ?int $tokenId, array $options = []): array
    {
        $descriptor = ClientDescriptor::fromRequest($request);
        $location = $this->geolocation->locate($request->ip());
        $resolved = $this->devices->resolveOrCreate($account, $request);
        $device = $resolved['device'];

        $method = (string) ($options['method'] ?? 'password');
        $risk = $this->risk->assess($account, $descriptor, $location, $resolved['is_new'], $method);

        $minutes = isset($options['minutes']) ? (int) $options['minutes'] : null;
        $expiresAt = $minutes !== null ? now()->addMinutes($minutes) : null;

        $session = AccountLoginSession::create([
            'public_id' => (string) Str::uuid(),
            'authenticatable_type' => $account->getMorphClass(),
            'authenticatable_id' => $account->getKey(),
            'account_device_id' => $device->getKey(),
            'personal_access_token_id' => $tokenId,
            'auth_method' => $method,
            'mfa_satisfied' => (bool) ($options['mfa_satisfied'] ?? false),
            'remember_me' => (bool) ($options['remember'] ?? false),
            'passkey_used' => (bool) ($options['passkey_used'] ?? str_contains($method, 'passkey')),
            'authenticated_at' => now(),
            'last_activity_at' => now(),
            'expires_at' => $expiresAt,
            'ip_address' => $request->ip(),
            'geo_country_code' => $location['country_code'] ?? null,
            'geo_country' => $location['country'] ?? null,
            'geo_region' => $location['region'] ?? null,
            'geo_city' => $location['city'] ?? null,
            'geo_latitude' => $location['latitude'] ?? null,
            'geo_longitude' => $location['longitude'] ?? null,
            'geo_confidence' => $location['accuracy'] ?? null,
            'geo_provider' => $location['provider'] ?? null,
            'risk_level' => $risk['level'],
            'risk_signals' => $risk['signals'],
        ]);

        $event = AccountLoginEvent::create([
            'authenticatable_type' => $account->getMorphClass(),
            'authenticatable_id' => $account->getKey(),
            'account_device_id' => $device->getKey(),
            'account_login_session_id' => $session->getKey(),
            'attempted_identifier' => mb_substr((string) ($account->getAttribute('email') ?: $account->getAttribute('phone')), 0, 190),
            'result' => AccountLoginEvent::RESULT_SUCCESS,
            'auth_method' => $method,
            'device_category' => $descriptor['device_category'],
            'os_family' => $descriptor['os_family'],
            'browser_family' => $descriptor['browser_family'],
            'client_type' => $descriptor['client_type'],
            'ip_address' => $request->ip(),
            'geo_country_code' => $location['country_code'] ?? null,
            'geo_country' => $location['country'] ?? null,
            'geo_region' => $location['region'] ?? null,
            'geo_city' => $location['city'] ?? null,
            'geo_latitude' => $location['latitude'] ?? null,
            'geo_longitude' => $location['longitude'] ?? null,
            'geo_confidence' => $location['accuracy'] ?? null,
            'geo_provider' => $location['provider'] ?? null,
            'is_new_device' => $resolved['is_new'],
            'risk_level' => $risk['level'],
            'risk_signals' => $risk['signals'],
            'occurred_at' => now(),
        ]);

        // A device becomes recognised once it has been used successfully before.
        if (! $resolved['is_new'] && $device->recognized_at === null) {
            $device->forceFill(['recognized_at' => now()])->save();
        }

        $this->raiseAlerts($account, $event, $device, $risk, $location, $request);

        $this->broadcaster->updated($account, SecurityBroadcaster::SESSIONS, (int) $session->getKey());
        $this->broadcaster->updated($account, SecurityBroadcaster::LOGIN_EVENTS, (int) $event->getKey());
        $this->broadcaster->updated($account, SecurityBroadcaster::DEVICES, (int) $device->getKey());

        return [
            'session' => $session,
            'event' => $event,
            'device' => $device,
            'identifier' => $resolved['identifier'],
            'issued' => $resolved['issued'],
            'risk' => $risk,
        ];
    }

    /** Record a failed attempt without creating a device or a session. */
    public function recordFailure(
        Model $account,
        Request $request,
        string $reason,
        ?string $identifier = null,
        ?string $method = null,
        ?AccountDevice $device = null,
    ): void {
        try {
            $descriptor = ClientDescriptor::fromRequest($request);
            $location = $this->geolocation->locate($request->ip());
            $device ??= $this->devices->find($account, $request);

            AccountLoginEvent::create([
                'authenticatable_type' => $account->getMorphClass(),
                'authenticatable_id' => $account->getKey(),
                'account_device_id' => $device?->getKey(),
                'attempted_identifier' => $identifier !== null ? mb_substr($identifier, 0, 190) : null,
                'result' => AccountLoginEvent::RESULT_FAILURE,
                'failure_reason' => $reason,
                'auth_method' => $method,
                'device_category' => $descriptor['device_category'],
                'os_family' => $descriptor['os_family'],
                'browser_family' => $descriptor['browser_family'],
                'client_type' => $descriptor['client_type'],
                'ip_address' => $request->ip(),
                'geo_country_code' => $location['country_code'] ?? null,
                'geo_country' => $location['country'] ?? null,
                'geo_region' => $location['region'] ?? null,
                'geo_city' => $location['city'] ?? null,
                'geo_confidence' => $location['accuracy'] ?? null,
                'geo_provider' => $location['provider'] ?? null,
                'risk_level' => 'low',
                'occurred_at' => now(),
            ]);

            $this->broadcaster->updated($account, SecurityBroadcaster::LOGIN_EVENTS, null);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** Record an attempt for an identifier that matches no account. */
    public function recordUnidentifiedFailure(Request $request, string $identifier, string $reason): void
    {
        try {
            $descriptor = ClientDescriptor::fromRequest($request);

            AccountLoginEvent::create([
                'attempted_identifier' => mb_substr($identifier, 0, 190),
                'result' => AccountLoginEvent::RESULT_FAILURE,
                'failure_reason' => $reason,
                'device_category' => $descriptor['device_category'],
                'os_family' => $descriptor['os_family'],
                'browser_family' => $descriptor['browser_family'],
                'client_type' => $descriptor['client_type'],
                'ip_address' => $request->ip(),
                'risk_level' => 'low',
                'occurred_at' => now(),
            ]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** @return \Illuminate\Support\Collection<int, AccountLoginSession> */
    public function activeSessions(Model $account)
    {
        $sessions = AccountLoginSession::query()
            ->with('device')
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->whereNull('revoked_at')
            ->orderByDesc('authenticated_at')
            ->get();

        $tokenIds = $sessions->pluck('personal_access_token_id')->filter()->values()->all();
        $live = $tokenIds === []
            ? []
            : PersonalAccessToken::query()->whereIn('id', $tokenIds)->pluck('id')->all();

        return $sessions
            ->filter(fn (AccountLoginSession $session) => $session->personal_access_token_id !== null
                && in_array($session->personal_access_token_id, $live, true)
                && ! $session->hasExpired())
            ->values();
    }

    /**
     * The id of the Sanctum token that made this request.
     *
     * A test or first-party "transient" token has no database row, so it maps to
     * no tracked session and is reported as null rather than treated as an error.
     */
    public function currentTokenId(Request $request): ?int
    {
        $token = $request->user()?->currentAccessToken();

        return $token instanceof PersonalAccessToken ? (int) $token->getKey() : null;
    }

    public function currentSession(Model $account, Request $request): ?AccountLoginSession
    {
        $tokenId = $this->currentTokenId($request);

        if ($tokenId === null) {
            return null;
        }

        return AccountLoginSession::query()
            ->where('personal_access_token_id', $tokenId)
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->first();
    }

    /** Update last activity at most once every five minutes per session. */
    public function touchActivity(Request $request): void
    {
        $tokenId = $this->currentTokenId($request);

        if ($tokenId === null) {
            return;
        }

        AccountLoginSession::query()
            ->where('personal_access_token_id', $tokenId)
            ->whereNull('revoked_at')
            ->where(function ($query): void {
                $query->whereNull('last_activity_at')
                    ->orWhere('last_activity_at', '<', now()->subMinutes(5));
            })
            ->update(['last_activity_at' => now()]);
    }

    /**
     * Revoke one session: the Sanctum token is deleted first, so the session can
     * no longer authenticate even before the history row is updated.
     */
    public function revoke(
        AccountLoginSession $session,
        Model $account,
        ?User $actor,
        string $reason,
        Request $request,
        bool $notify = true,
    ): void {
        DB::transaction(function () use ($session, $actor, $reason): void {
            if ($session->personal_access_token_id !== null) {
                PersonalAccessToken::query()->whereKey($session->personal_access_token_id)->delete();
            }

            $session->forceFill([
                'revoked_at' => now(),
                'revoke_reason' => $reason,
                'revoked_by_user_id' => $actor?->getKey(),
            ])->save();
        });

        $this->broadcaster->updated($account, SecurityBroadcaster::SESSIONS, (int) $session->getKey());

        if ($notify) {
            $device = $session->device;

            $this->notifications->send(AccountSecurityMail::SESSION_REVOKED, $account, [
                'account_name' => (string) $account->getAttribute('name'),
                'details' => [
                    ['Device', $device ? $this->devices->displayName($device) : 'Unknown device'],
                    ['When', now()->timezone(config('app.timezone'))->format('j F Y, g:i A T')],
                    ['Reason', $this->revokeReasonLabel($reason)],
                ],
                'actions' => [
                    ['label' => 'Review my login devices', 'url' => $this->notifications->securityUrl($account)],
                ],
            ]);
        }
    }

    /** Revoke every active session on one device (used when blocking it). */
    public function revokeDeviceSessions(AccountDevice $device, Model $account, ?User $actor, string $reason, Request $request): int
    {
        $sessions = AccountLoginSession::query()
            ->where('account_device_id', $device->getKey())
            ->whereNull('revoked_at')
            ->get();

        foreach ($sessions as $session) {
            $this->revoke($session, $account, $actor, $reason, $request, false);
        }

        return $sessions->count();
    }

    /**
     * Revoke every other session (or every session when $keepTokenId is null).
     * Legacy tokens that predate session tracking are revoked as well.
     */
    public function revokeOthers(Model $account, ?int $keepTokenId, ?User $actor, Request $request, bool $notify = true): int
    {
        $query = PersonalAccessToken::query()
            ->where('tokenable_type', $account->getMorphClass())
            ->where('tokenable_id', $account->getKey());

        if ($keepTokenId !== null) {
            $query->where('id', '!=', $keepTokenId);
        }

        $tokenIds = $query->pluck('id')->all();

        if ($tokenIds === []) {
            return 0;
        }

        DB::transaction(function () use ($tokenIds, $account, $actor): void {
            PersonalAccessToken::query()->whereIn('id', $tokenIds)->delete();

            AccountLoginSession::query()
                ->where('authenticatable_type', $account->getMorphClass())
                ->where('authenticatable_id', $account->getKey())
                ->whereNull('revoked_at')
                ->whereIn('personal_access_token_id', $tokenIds)
                ->update([
                    'revoked_at' => now(),
                    'revoke_reason' => 'signed_out_all_devices',
                    'revoked_by_user_id' => $actor?->getKey(),
                ]);
        });

        $this->broadcaster->updated($account, SecurityBroadcaster::SESSIONS, null);

        if ($notify) {
            $event = $keepTokenId === null
                ? AccountSecurityMail::SESSION_REVOKED
                : AccountSecurityMail::OTHER_DEVICES_SIGNED_OUT;

            $this->notifications->send($event, $account, [
                'account_name' => (string) $account->getAttribute('name'),
                'details' => [
                    ['Sessions ended', (string) count($tokenIds)],
                    ['When', now()->timezone(config('app.timezone'))->format('j F Y, g:i A T')],
                ],
                'actions' => [
                    ['label' => 'Review my login devices', 'url' => $this->notifications->securityUrl($account)],
                ],
            ]);
        }

        return count($tokenIds);
    }

    public function revokeReasonLabel(string $reason): string
    {
        return match ($reason) {
            'signed_out_by_account' => 'Signed out by the account holder',
            'signed_out_all_devices' => 'Signed out with every other device',
            'device_blocked' => 'The device was blocked',
            'reported_not_recognised' => 'Reported as a sign-in that was not recognised',
            'administrative_review' => 'Revoked by the security team',
            'password_changed' => 'Revoked after a password change',
            default => 'Session ended',
        };
    }

    /**
     * Raise the account's alerts and send at most one email per login event.
     *
     * @param  array<string,mixed>  $risk
     * @param  array<string,mixed>|null  $location
     */
    private function raiseAlerts(
        Model $account,
        AccountLoginEvent $event,
        AccountDevice $device,
        array $risk,
        ?array $location,
        Request $request,
    ): void {
        $threshold = (string) config('login-security.risk.alert_level', 'medium');
        $isNew = (bool) $event->is_new_device;
        $suspicious = $risk['signals'] !== [] && $this->risk->atLeast($risk['level'], $threshold);
        $impossible = collect($risk['signals'])->contains(fn (array $signal) => $signal['key'] === 'impossible_travel');

        $reasons = implode('; ', array_map(
            fn (array $signal) => $signal['label'].($signal['detail'] ? ' ('.$signal['detail'].')' : ''),
            $risk['signals'],
        ));

        $newDeviceAlert = null;
        if ($isNew) {
            $newDeviceAlert = $this->alerts->raise(
                $account,
                AccountSecurityAlert::TYPE_NEW_DEVICE,
                $risk['level'],
                'New device signed in',
                $this->devices->displayName($device).' signed in to this account for the first time.',
                $event,
                $device,
            );
        }

        $suspiciousAlert = null;
        if ($suspicious) {
            $suspiciousAlert = $this->alerts->raise(
                $account,
                $impossible ? AccountSecurityAlert::TYPE_IMPOSSIBLE_TRAVEL : AccountSecurityAlert::TYPE_SUSPICIOUS_LOGIN,
                $risk['level'],
                $impossible ? 'Impossible-travel indication' : 'Unusual sign-in detected',
                $reasons !== '' ? $reasons : null,
                $event,
                $device,
            );
        }

        $mailEvent = $suspicious
            ? AccountSecurityMail::SUSPICIOUS_LOGIN
            : ($isNew ? AccountSecurityMail::NEW_DEVICE : null);

        if ($mailEvent === null) {
            return;
        }

        $context = $this->mailContext($account, $event, $device, $location, $risk, $reasons);

        if ($isNew || $suspicious) {
            $confirmation = $this->confirmations->issue($account, $event, $request);
            $confirmUrl = $this->notifications->confirmationUrl($confirmation['public_id'], $confirmation['token']);

            $context['actions'] = [
                ['label' => 'Yes, this was me', 'url' => $confirmUrl.'&action=confirm'],
                ['label' => 'No, I do not recognise this login', 'url' => $confirmUrl.'&action=report'],
            ];
        }

        $target = $suspiciousAlert ?? $newDeviceAlert;
        if ($target === null) {
            return;
        }

        $result = $this->alerts->notify($target, $account, $mailEvent, $context, $this->notifications);

        // One email covers the whole login event, so the companion alert is
        // marked notified as well and never sends a second, duplicate message.
        $companion = $target === $suspiciousAlert ? $newDeviceAlert : $suspiciousAlert;
        if ($companion !== null && $result['sent']) {
            $companion->forceFill(['notified_at' => now()])->save();
        }

        $event->forceFill([
            'confirmation_status' => $result['sent'] ? AccountLoginEvent::CONFIRMATION_PENDING : null,
        ])->save();
    }

    /**
     * @param  array<string,mixed>  $risk
     * @param  array<string,mixed>|null  $location
     * @return array<string,mixed>
     */
    private function mailContext(
        Model $account,
        AccountLoginEvent $event,
        AccountDevice $device,
        ?array $location,
        array $risk,
        string $reasons,
    ): array {
        $travel = $this->risk->travelSummary($account, $location);

        return [
            'account_name' => (string) $account->getAttribute('name'),
            'occurred_at' => $event->occurred_at->copy()->timezone(config('app.timezone'))->format('j F Y, g:i A T'),
            'device_label' => $this->devices->displayName($device),
            'device_category' => $this->devices->categoryName((string) $device->device_category),
            'os' => trim(implode(' ', array_filter([
                $this->devices->operatingSystemName((string) $device->os_family),
                $device->os_version,
            ]))) ?: 'Unknown',
            'browser' => trim(implode(' ', array_filter([
                $device->browser_family !== 'unknown' ? ucfirst(str_replace('_', ' ', (string) $device->browser_family)) : null,
                $device->browser_version,
            ]))) ?: 'Unknown',
            'application' => $device->client_type === 'web'
                ? 'Web browser'
                : ($device->app_name ?? 'Mobile application'),
            'location' => $this->locationLabel($location),
            'location_unavailable' => $location === null,
            'risk_level' => $risk['level'],
            'risk_reasons' => $reasons,
            'previous_location' => $travel['previous_location'] ?? null,
            'distance' => $travel['distance'] ?? null,
            'time_between' => $travel['time_between'] ?? null,
        ];
    }

    /** @param array<string,mixed>|null $location */
    public function locationLabel(?array $location): string
    {
        if ($location === null) {
            return 'Location unavailable';
        }

        $parts = array_filter([
            $location['city'] ?? null,
            $location['region'] ?? null,
            $location['country'] ?? null,
        ]);

        return $parts === [] ? 'Location unavailable' : implode(', ', $parts);
    }
}
