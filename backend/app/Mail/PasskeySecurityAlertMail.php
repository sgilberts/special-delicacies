<?php

namespace App\Mail;

use App\Services\MailBranding;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Security notification for passkey events. It carries the event and the device
 * label only — never a credential ID, a public key, a challenge or a code.
 */
class PasskeySecurityAlertMail extends Mailable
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
            view: 'emails.passkey-alert',
            text: 'emails.text.passkey-alert',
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
            'passkey_registered' => 'New passkey added',
            'passkey_revoked' => 'Passkey removed',
            'passkeys_revoked_all' => 'All passkeys removed',
            default => 'Security notice',
        };
    }

    private function heading(): string
    {
        return match ($this->event) {
            'passkey_registered' => 'A new passkey can now sign in to your account',
            'passkey_revoked' => 'A passkey was removed from your account',
            'passkeys_revoked_all' => 'Every passkey was removed from your account',
            default => 'Security notice',
        };
    }

    private function summary(): string
    {
        return match ($this->event) {
            'passkey_registered' => 'A passkey was registered. From now on the device that holds it can sign in to your account with its fingerprint, face or device screen lock. Your biometric data never leaves the device.',
            'passkey_revoked' => 'A passkey was removed and can no longer sign in to your account.',
            'passkeys_revoked_all' => 'All passkeys were removed. Passkey sign-in is no longer available until a new passkey is registered.',
            default => 'A security change was made to your account.',
        };
    }
}
