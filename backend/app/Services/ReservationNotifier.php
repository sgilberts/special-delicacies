<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\RestaurantSetting;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Phase 15 — reservation notifications through the application's existing mail
 * configuration. No new provider is introduced; when mail is not configured the
 * message is logged and the booking flow is never blocked by a delivery error.
 */
class ReservationNotifier
{
    private const LABELS = [
        'submitted' => 'Reservation request received',
        'awaiting_payment' => 'Deposit payment required',
        'approved' => 'Reservation approved',
        'declined' => 'Reservation declined',
        'confirmed' => 'Reservation confirmed',
        'modified' => 'Reservation updated',
        'cancelled' => 'Reservation cancelled',
        'hold_expired' => 'Reservation hold expired',
        'deposit_verified' => 'Deposit received',
        'late_payment' => 'Payment received after expiry — staff review required',
        'completed' => 'Reservation completed',
        'reminder' => 'Upcoming reservation reminder',
    ];

    public function customer(Reservation $reservation, string $event, ?string $detail = null): void
    {
        // Phase 18: every reservation milestone also lands in the customer's
        // notification centre. The e-mail below is still the single e-mail.
        app(LifecycleNotifier::class)->reservationEvent($reservation, $event, $detail);

        $email = $reservation->contact_email;
        if (! $email) {
            return;
        }

        $this->send($email, $reservation, $event, $detail);
    }

    public function staff(Reservation $reservation, string $event, ?string $detail = null): void
    {
        $email = RestaurantSetting::getValue('restaurant_email');
        if (! $email) {
            return;
        }

        $this->send($email, $reservation, $event, $detail);
    }

    public function label(string $event): string
    {
        return self::LABELS[$event] ?? ucfirst(str_replace('_', ' ', $event));
    }

    private function send(string $email, Reservation $reservation, string $event, ?string $detail): void
    {
        $subject = 'Special Delicacies — '.$this->label($event).' ('.$reservation->reference.')';
        $body = implode("\n", array_filter([
            'Hello '.$reservation->contact_name.',',
            '',
            $this->label($event).'.',
            'Reference: '.$reservation->reference,
            'Date: '.$reservation->starts_at?->format('D, d M Y H:i').' – '.$reservation->ends_at?->format('D, d M Y H:i'),
            'Party size: '.$reservation->party_size,
            'Status: '.str_replace('_', ' ', (string) $reservation->status),
            $detail,
            '',
            'Special Delicacies',
        ]));

        try {
            Mail::raw($body, function ($message) use ($email, $subject): void {
                $message->to($email)->subject($subject);
            });
        } catch (Throwable $exception) {
            Log::warning('Reservation notification could not be sent.', [
                'reservation' => $reservation->reference,
                'event' => $event,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
