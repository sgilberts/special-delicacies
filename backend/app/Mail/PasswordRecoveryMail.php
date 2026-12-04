<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PasswordRecoveryMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly ?string $resetUrl,
        public readonly string $code,
        public readonly int $expiresInMinutes,
        public readonly string $reference,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Reset your Special Delicacies password');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.password-recovery', with: [
            'resetUrl' => $this->resetUrl,
            'code' => $this->code,
            'expiresInMinutes' => $this->expiresInMinutes,
            'reference' => $this->reference,
        ]);
    }
}
