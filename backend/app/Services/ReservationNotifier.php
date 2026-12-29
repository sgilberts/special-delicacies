<?php

namespace App\Services;

use App\Mail\ReservationNotificationMail;
use App\Models\Reservation;
use App\Models\RestaurantSetting;
use Illuminate\Support\Facades\DB;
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
        'late_payment' => 'Payment received after the booking closed — under review',
        'completed' => 'Reservation completed',
        'reminder' => 'Upcoming reservation reminder',
    ];

    public function customer(Reservation $reservation, string $event, ?string $detail = null, bool $notifyStaff = false): void
    {
        // Phase 18: every reservation milestone also lands in the customer's
        // notification centre. The e-mail below is still the single e-mail.
        app(LifecycleNotifier::class)->reservationEvent($reservation, $event, $detail, $notifyStaff);

        $email = $reservation->contact_email;
        if (! $email) {
            return;
        }

        $this->send($email, $reservation, $event, $detail, 'customer');
    }

    public function staff(Reservation $reservation, string $event, ?string $detail = null): void
    {
        $email = RestaurantSetting::getValue('restaurant_email');
        if (! $email) {
            return;
        }

        $this->send($email, $reservation, $event, $detail, 'staff');
    }

    /**
     * Send only once the money or booking change is saved. A transaction that is
     * rolled back or retried after a deadlock must not have told anyone yet.
     *
     * @param  callable(self): void  $send
     */
    public function afterCommit(callable $send): void
    {
        DB::afterCommit(fn () => rescue(fn () => $send($this)));
    }

    public function label(string $event): string
    {
        return self::LABELS[$event] ?? ucfirst(str_replace('_', ' ', $event));
    }

    private function send(string $email, Reservation $reservation, string $event, ?string $detail, string $audience = 'customer'): void
    {
        try {
            // Shared branded template: the restaurant's configured logo and
            // accent colour are read at send time, never baked into the view.
            Mail::to($email)->send(new ReservationNotificationMail($reservation, $this->label($event), $detail, $audience));
        } catch (Throwable $exception) {
            Log::warning('Reservation notification could not be sent.', [
                'reservation' => $reservation->reference,
                'event' => $event,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
