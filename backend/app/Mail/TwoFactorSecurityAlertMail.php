<?php

namespace App\Mail;

use App\Services\MailBranding;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Security notification for two-factor authentication events. It never carries
 * an authenticator secret, a verification code, a recovery code or a device
 * token — only the event itself.
 */
class TwoFactorSecurityAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $event,
        public readonly array $context = [],
    ) {}

    public function envelope(): Envelope
    {
        $name = app(MailBranding::class)->data()['name'];

        return new Envelope(subject: $this->subjectLine().' · '.$name);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.two-factor-alert',
            text: 'emails.text.two-factor-alert',
            with: [
                'brand' => app(MailBranding::class)->data(),
                'heading' => $this->heading(),
                'summary' => $this->summary(),
                'device' => $this->context['device'] ?? null,
                'occurredAt' => now()->toDayDateTimeString(),
            ],
        );
    }

    private function subjectLine(): string
    {
        return match ($this->event) {
            'two_factor_enabled' => 'Two-factor authentication enabled',
            'two_factor_disabled' => 'Two-factor authentication disabled',
            'recovery_codes_regenerated' => 'New two-factor recovery codes generated',
            'trusted_device_added' => 'New trusted device added',
            'trusted_device_revoked' => 'Trusted device removed',
            'administrative_recovery' => 'Two-factor reset by an administrator',
            'repeated_failures' => 'Repeated two-factor verification failures',
            default => 'Security notice',
        };
    }

    private function heading(): string
    {
        return match ($this->event) {
            'two_factor_enabled' => 'Two-factor authentication is now protecting your account',
            'two_factor_disabled' => 'Two-factor authentication was turned off',
            'recovery_codes_regenerated' => 'Your recovery codes were replaced',
            'trusted_device_added' => 'A browser was trusted for two-factor sign-in',
            'trusted_device_revoked' => 'A trusted browser was removed',
            'administrative_recovery' => 'An administrator reset your two-factor authentication',
            'repeated_failures' => 'Several two-factor attempts failed',
            default => 'Security notice',
        };
    }

    private function summary(): string
    {
        return match ($this->event) {
            'two_factor_enabled' => 'Your account now requires an authenticator code at sign-in. Keep your recovery codes somewhere safe.',
            'two_factor_disabled' => 'Your account no longer requires an authenticator code at sign-in. If you did not make this change, contact us immediately.',
            'recovery_codes_regenerated' => 'A new set of recovery codes was issued and all earlier codes no longer work.',
            'trusted_device_added' => 'This browser can now sign in without a new authenticator code until the trust expires or is revoked.',
            'trusted_device_revoked' => 'A browser that was trusted for sign-in has been removed.',
            'administrative_recovery' => 'An authorized security administrator reset the two-factor enrollment for your account. You will be asked to enroll again at your next sign-in.',
            'repeated_failures' => 'Several verification attempts failed on your account. If this was not you, change your password and contact us.',
            default => 'A security-sensitive change was made to your account.',
        };
    }
}
