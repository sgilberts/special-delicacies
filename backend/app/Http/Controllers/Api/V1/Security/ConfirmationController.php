<?php

namespace App\Http\Controllers\Api\V1\Security;

use App\Http\Controllers\Controller;
use App\Mail\AccountSecurityMail;
use App\Models\AccountLoginEvent;
use App\Models\AccountSecurityAlert;
use App\Models\AccountSecurityConfirmation;
use App\Models\StaffNotification;
use App\Services\Security\AccountSessionService;
use App\Services\Security\SecurityAuditService;
use App\Services\Security\SecurityBroadcaster;
use App\Services\Security\SecurityConfirmationService;
use App\Services\Security\SecurityNotificationService;
use App\Services\Security\SecurityPresenter;
use App\Services\StaffNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The public "was this you?" page.
 *
 * The token proves the visitor received the security email. It is validated on
 * the backend, is single use, expires quickly and is bound to one account and
 * one login event. Redeeming it never creates an authenticated session and
 * never exposes a password, token or secret.
 */
class ConfirmationController extends Controller
{
    public function __construct(private readonly SecurityConfirmationService $confirmations) {}

    public function show(Request $request, string $publicId): JsonResponse
    {
        $confirmation = $this->resolve($request, $publicId);

        return response()->json([
            'success' => true,
            'data' => $this->summary($confirmation),
        ]);
    }

    public function act(Request $request, string $publicId): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:128'],
            'action' => ['required', 'string', 'in:confirm,report'],
        ]);

        $confirmation = $this->resolve($request, $publicId);
        $event = $confirmation->event()->with(['device', 'session'])->first();

        if ($event === null) {
            throw ValidationException::withMessages(['token' => ['This confirmation link is no longer valid.']]);
        }

        $account = $event->account;
        $action = $validated['action'];

        if ($action === 'confirm') {
            $event->forceFill([
                'confirmation_status' => AccountLoginEvent::CONFIRMATION_CONFIRMED,
                'confirmed_at' => now(),
                'confirmation_method' => 'email_link',
            ])->save();

            $this->confirmations->consume($confirmation, AccountSecurityConfirmation::ACTION_CONFIRMED, $request);

            if ($account !== null) {
                app(SecurityAuditService::class)->record($account, 'login_confirmed_by_account', $request, null, null, [
                    'event_id' => $event->getKey(),
                ]);

                app(SecurityNotificationService::class)->send(AccountSecurityMail::LOGIN_CONFIRMED, $account, [
                    'account_name' => (string) $account->getAttribute('name'),
                    'occurred_at' => $event->occurred_at?->timezone(config('app.timezone'))->format('j F Y, g:i A T'),
                    'device_label' => $event->device?->label ?: 'Your device',
                    'device_category' => $event->device_category,
                    'risk_level' => $event->risk_level,
                    'location' => $this->locationLabel($event),
                    'actions' => [
                        ['label' => 'Review my login devices', 'url' => app(SecurityNotificationService::class)->securityUrl($account)],
                    ],
                ]);

                app(SecurityBroadcaster::class)->updated($account, SecurityBroadcaster::LOGIN_EVENTS, (int) $event->getKey());
            }

            return response()->json([
                'success' => true,
                'message' => 'Thank you — that sign-in is recorded as yours.',
                'data' => ['status' => 'confirmed'],
            ]);
        }

        // Reported as not recognised: revoke the exact session, mark the device
        // suspicious, keep every record for the security team and notify both
        // the account owner and the authorised security administrators.
        $event->forceFill([
            'confirmation_status' => AccountLoginEvent::CONFIRMATION_REPORTED,
            'confirmed_at' => now(),
            'confirmation_method' => 'email_link',
        ])->save();

        $this->confirmations->consume($confirmation, AccountSecurityConfirmation::ACTION_REPORTED, $request);

        $revoked = false;
        if ($account !== null) {
            if ($event->session !== null && ! $event->session->isRevoked()) {
                app(AccountSessionService::class)->revoke(
                    $event->session,
                    $account,
                    null,
                    'reported_not_recognised',
                    $request,
                    false,
                );
                $revoked = true;
            }

            $event->device?->forceFill([
                'revoked_at' => now(),
                'revoke_reason' => 'reported_suspicious',
            ])->save();

            $alert = AccountSecurityAlert::firstOrCreate(
                ['account_login_event_id' => $event->getKey(), 'type' => AccountSecurityAlert::TYPE_LOGIN_REPORTED],
                [
                    'authenticatable_type' => $account->getMorphClass(),
                    'authenticatable_id' => $account->getKey(),
                    'account_device_id' => $event->account_device_id,
                    'risk_level' => 'critical',
                    'title' => 'Sign-in reported as not recognised',
                    'message' => 'The account holder reported that this sign-in was not theirs.',
                    'status' => AccountSecurityAlert::STATUS_OPEN,
                ],
            );

            app(SecurityAuditService::class)->record($account, 'login_reported_not_recognised', $request, null, null, [
                'event_id' => $event->getKey(),
                'session_revoked' => $revoked,
            ]);

            $notifications = app(SecurityNotificationService::class);
            $securityUrl = $notifications->securityUrl($account);

            $alert->forceFill(['notified_at' => now()])->save();

            $notifications->send(AccountSecurityMail::LOGIN_REPORTED, $account, [
                'account_name' => (string) $account->getAttribute('name'),
                'occurred_at' => $event->occurred_at?->timezone(config('app.timezone'))->format('j F Y, g:i A T'),
                'device_label' => $event->device?->label ?: 'Unknown device',
                'device_category' => $event->device_category,
                'risk_level' => $event->risk_level,
                'location' => $this->locationLabel($event),
                'details' => [['Session', $revoked ? 'Revoked' : 'Already ended']],
                'actions' => [['label' => 'Secure my account', 'url' => $securityUrl]],
            ]);

            // The security team's own notification centre, restricted to the
            // permission that guards security monitoring.
            try {
                app(StaffNotificationService::class)->dispatch([
                    'category' => StaffNotification::CATEGORY_SUPPORT,
                    'event' => 'security.login_reported',
                    'title' => 'Sign-in reported as not recognised',
                    'body' => 'An account holder reported an unrecognised sign-in. The session was '.($revoked ? 'revoked' : 'already ended').'.',
                    'subject' => $event,
                    'reference' => (string) $account->getAttribute('email'),
                    'action_path' => '/admin/security?tab=alerts',
                    'action_label' => 'Open security monitoring',
                    'customer_id' => $account instanceof \App\Models\Customer ? $account->getKey() : null,
                    'permission' => (string) config('login-security.sensitive_ip_permission', 'security.login_activity.view_sensitive'),
                    'dedupe_key' => 'security.report.'.$event->getKey(),
                ]);
            } catch (\Throwable $exception) {
                report($exception);
            }

            app(SecurityBroadcaster::class)->updated($account, SecurityBroadcaster::ALERTS, (int) $alert->getKey());
        }

        return response()->json([
            'success' => true,
            'message' => 'That sign-in has been reported. The session was revoked and our security team was alerted.',
            'data' => ['status' => 'reported', 'session_revoked' => $revoked],
        ]);
    }

    private function resolve(Request $request, string $publicId): AccountSecurityConfirmation
    {
        $token = (string) $request->query('token', $request->input('token', ''));
        $confirmation = $this->confirmations->resolve($publicId, $token);

        if ($confirmation === null) {
            throw ValidationException::withMessages([
                'token' => ['This confirmation link is invalid, already used or has expired. Open your login devices to review the sign-in instead.'],
            ]);
        }

        return $confirmation;
    }

    /** @return array<string,mixed> */
    private function summary(AccountSecurityConfirmation $confirmation): array
    {
        $event = $confirmation->event()->with(['device', 'session'])->first();
        $account = $event?->account;

        return [
            'account' => [
                'name' => (string) ($account?->getAttribute('name') ?? 'your account'),
                'email' => $this->maskEmail((string) ($account?->getAttribute('email') ?? '')),
            ],
            'event' => $event === null ? null : [
                'occurred_at' => $event->occurred_at?->toIso8601String(),
                'device_label' => $event->device?->label ?: ($event->device_category ?? 'Unknown device'),
                'device_category' => $event->device_category,
                'os' => $event->os_family,
                'browser' => $event->browser_family,
                'location' => $this->locationLabel($event),
                'risk_level' => $event->risk_level,
                'confirmation_status' => $event->confirmation_status,
                'session_status' => $event->session?->isRevoked() ? 'revoked' : ($event->session ? 'active' : null),
            ],
            'expires_at' => $confirmation->expires_at->toIso8601String(),
            'action' => $confirmation->action,
            'used' => $confirmation->used_at !== null,
            'notice' => 'Approximate location is derived from the network address, not the device’s exact position.',
        ];
    }

    private function locationLabel(AccountLoginEvent $event): string
    {
        $parts = array_filter([$event->geo_city, $event->geo_region, $event->geo_country]);

        return $parts === [] ? 'Location unavailable' : implode(', ', $parts);
    }

    private function maskEmail(string $email): string
    {
        if (! str_contains($email, '@')) {
            return '';
        }

        [$name, $domain] = explode('@', $email, 2);

        return mb_substr($name, 0, 1).str_repeat('•', max(2, mb_strlen($name) - 1)).'@'.$domain;
    }
}
