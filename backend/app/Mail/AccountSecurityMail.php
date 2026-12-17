<?php

namespace App\Mail;

use App\Services\MailBranding;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A security notification about a sign-in, session or device.
 *
 * One branded, responsive layout serves the nine required notifications; each
 * variant supplies its own subject, heading and wording. The message carries
 * device and approximate-location detail and, when relevant, single-use action
 * links. It never carries a password, a TOTP secret, a recovery code, a session
 * token or a passkey private key.
 */
class AccountSecurityMail extends Mailable
{
    use Queueable, SerializesModels;

    public const NEW_DEVICE = 'new_device';

    public const SUSPICIOUS_LOGIN = 'suspicious_login';

    public const LOGIN_CONFIRMED = 'login_confirmed';

    public const LOGIN_REPORTED = 'login_reported';

    public const SESSION_REVOKED = 'session_revoked';

    public const OTHER_DEVICES_SIGNED_OUT = 'other_devices_signed_out';

    public const DEVICE_BLOCKED = 'device_blocked';

    public const DEVICE_UNBLOCKED = 'device_unblocked';

    public const ACCOUNT_ACTION_REQUIRED = 'account_action_required';

    public function __construct(
        public readonly string $event,
        public readonly array $context = [],
    ) {}

    public function envelope(): Envelope
    {
        $brand = app(MailBranding::class)->data();

        return new Envelope(subject: $this->subjectLine().' · '.$brand['name']);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.security.'.$this->viewName(),
            text: 'emails.security.text.account-security',
            with: [
                'brand' => app(MailBranding::class)->data(),
                'event' => $this->event,
                'heading' => $this->heading(),
                'summary' => $this->summary(),
                'recipientName' => $this->context['account_name'] ?? null,
                'details' => $this->detailRows(),
                'actions' => array_values(array_filter((array) ($this->context['actions'] ?? []))),
                'notice' => $this->context['notice'] ?? null,
                'riskLevel' => $this->context['risk_level'] ?? null,
                'locationUnavailable' => (bool) ($this->context['location_unavailable'] ?? false),
            ],
        );
    }

    private function viewName(): string
    {
        return match ($this->event) {
            self::SUSPICIOUS_LOGIN => 'suspicious-login',
            self::LOGIN_CONFIRMED => 'login-confirmed',
            self::LOGIN_REPORTED => 'login-reported',
            self::SESSION_REVOKED => 'session-revoked',
            self::OTHER_DEVICES_SIGNED_OUT => 'other-devices-signed-out',
            self::DEVICE_BLOCKED => 'device-blocked',
            self::DEVICE_UNBLOCKED => 'device-unblocked',
            self::ACCOUNT_ACTION_REQUIRED => 'account-action-required',
            default => 'new-device',
        };
    }

    private function subjectLine(): string
    {
        return match ($this->event) {
            self::SUSPICIOUS_LOGIN => 'Security alert — unusual sign-in detected',
            self::LOGIN_CONFIRMED => 'You confirmed a sign-in',
            self::LOGIN_REPORTED => 'Sign-in reported as unrecognised',
            self::SESSION_REVOKED => 'A device was signed out',
            self::OTHER_DEVICES_SIGNED_OUT => 'All other devices were signed out',
            self::DEVICE_BLOCKED => 'A device was blocked',
            self::DEVICE_UNBLOCKED => 'A device was unblocked',
            self::ACCOUNT_ACTION_REQUIRED => 'Action needed: secure your account',
            default => 'New sign-in to your account',
        };
    }

    private function heading(): string
    {
        return match ($this->event) {
            self::SUSPICIOUS_LOGIN => 'We noticed an unusual sign-in',
            self::LOGIN_CONFIRMED => 'Thanks for confirming that sign-in',
            self::LOGIN_REPORTED => 'That sign-in has been reported and revoked',
            self::SESSION_REVOKED => 'A device was signed out of your account',
            self::OTHER_DEVICES_SIGNED_OUT => 'Every other device was signed out',
            self::DEVICE_BLOCKED => 'A device was blocked from your account',
            self::DEVICE_UNBLOCKED => 'A device block was lifted',
            self::ACCOUNT_ACTION_REQUIRED => 'Please secure your account',
            default => 'A new device signed in to your account',
        };
    }

    private function summary(): string
    {
        return match ($this->event) {
            self::SUSPICIOUS_LOGIN => 'A sign-in to your account was classified as unusual. If it was you, you can confirm it. If it was not, report it and the session will be revoked immediately.',
            self::LOGIN_CONFIRMED => 'You confirmed that a recent sign-in was yours. We kept the device in your login history and did not grant it any extra trust.',
            self::LOGIN_REPORTED => 'You reported a sign-in as unrecognised. The session was revoked, the device was marked suspicious and our security team was alerted.',
            self::SESSION_REVOKED => 'One signed-in device was signed out. It can no longer make authenticated requests with the old session.',
            self::OTHER_DEVICES_SIGNED_OUT => 'Every other device signed in to your account was signed out. Your current device stayed signed in.',
            self::DEVICE_BLOCKED => 'A device was blocked from your account and its active sessions were ended.',
            self::DEVICE_UNBLOCKED => 'A device block was lifted. The device will be asked for your full sign-in details again.',
            self::ACCOUNT_ACTION_REQUIRED => 'A sign-in you reported has been revoked. Please change your password and review your two-factor and passkey settings.',
            default => 'Your account was signed in to from a device we have not seen before. If this was you, no action is needed.',
        };
    }

    /** @return list<array{0:string,1:?string}> */
    private function detailRows(): array
    {
        $c = $this->context;
        $rows = [];

        if (in_array($this->event, [
            self::NEW_DEVICE, self::SUSPICIOUS_LOGIN, self::LOGIN_CONFIRMED,
            self::LOGIN_REPORTED, self::ACCOUNT_ACTION_REQUIRED,
        ], true)) {
            $rows[] = ['When', $c['occurred_at'] ?? null];
            $rows[] = ['Device', $c['device_label'] ?? null];
            $rows[] = ['Device type', $c['device_category'] ?? null];
            $rows[] = ['Operating system', $c['os'] ?? null];
            $rows[] = ['Browser', $c['browser'] ?? null];
            $rows[] = ['Application', $c['application'] ?? null];
            $rows[] = ['Approximate location', $c['location'] ?? 'Location unavailable'];
        }

        if (in_array($this->event, [self::SUSPICIOUS_LOGIN, self::ACCOUNT_ACTION_REQUIRED], true)) {
            $rows[] = ['Risk', isset($c['risk_level']) ? ucfirst((string) $c['risk_level']) : null];
            $rows[] = ['Why it was flagged', $c['risk_reasons'] ?? null];
            $rows[] = ['Previous sign-in', $c['previous_location'] ?? null];
            $rows[] = ['Approximate distance', $c['distance'] ?? null];
            $rows[] = ['Time between sign-ins', $c['time_between'] ?? null];
        }

        foreach ((array) ($c['details'] ?? []) as $row) {
            $rows[] = $row;
        }

        return $rows;
    }
}
