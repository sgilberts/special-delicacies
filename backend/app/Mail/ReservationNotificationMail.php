<?php

namespace App\Mail;

use App\Models\Reservation;
use App\Services\MailBranding;
use App\Services\ReservationAccess;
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
                'actionUrl' => $this->actionUrl($base),
            ],
        );
    }

    /**
     * The public tracking page needs the reservation's access token; without it
     * the page cannot identify the booking and shows an error instead. The
     * token is derived from the application key, so it works for every
     * lifecycle e-mail, not just the one sent at creation.
     */
    private function actionUrl(string $base): string
    {
        if ($this->audience === 'staff') {
            return $base.'/admin/reservations';
        }

        $reference = rawurlencode((string) $this->reservation->reference);
        $token = rawurlencode(app(ReservationAccess::class)->tokenFor($this->reservation));

        return $base.'/reservations/'.$reference.'?token='.$token;
    }
}
