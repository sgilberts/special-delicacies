<?php

namespace App\Mail;

use App\Services\MailBranding;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AccountOtpMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $code,
        public readonly string $purpose,
        public readonly int $expiresInMinutes = 10,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your '.app(MailBranding::class)->data()['name'].' verification code');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.account-otp',
            text: 'emails.text.account-otp',
            with: [
                'brand' => app(MailBranding::class)->data(),
                'code' => $this->code,
                'purpose' => $this->purpose,
                'expiresInMinutes' => $this->expiresInMinutes,
            ],
        );
    }
}
