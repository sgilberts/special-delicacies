<?php

namespace App\Mail;

use App\Models\Reservation;
use App\Services\MailBranding;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The shared branded e-mail for every reservation lifecycle event.
 *
 * The label, status and reference are the ones the reservation service already
 * recorded; the template only presents them in the shared design.
 */
class ReservationNotificationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Reservation $reservation,
        public readonly string $eventLabel,
        public readonly ?string $detail = null,
        public readonly string $audience = 'customer',
    ) {}

    public function envelope(): Envelope
    {
        $brand = app(MailBranding::class)->data();

        return new Envelope(subject: $brand['name'].' — '.$this->eventLabel.' ('.$this->reservation->reference.')');
    }

    public function content(): Content
    {
        $brand = app(MailBranding::class)->data();
        $base = rtrim((string) ($brand['website'] ?? ''), '/');

        return new Content(
            view: 'emails.notifications.reservation',
            text: 'emails.text.reservation-notification',
            with: [
                'brand' => $brand,
                'reservation' => $this->reservation,
                'eventLabel' => $this->eventLabel,
                'detail' => $this->detail,
                'audience' => $this->audience,
                'actionUrl' => $this->audience === 'staff'
                    ? $base.'/admin/reservations'
                    : $base.'/reservations/'.$this->reservation->reference,
            ],
        );
    }
}
