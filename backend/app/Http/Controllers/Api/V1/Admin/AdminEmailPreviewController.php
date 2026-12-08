<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\CustomerNotification;
use App\Models\Reservation;
use App\Services\MailBranding;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * Renders the shared branded e-mail templates with representative sample data
 * so an administrator can inspect them before a real message is sent.
 *
 * Nothing is delivered and nothing is persisted: the preview only renders the
 * Blade views the mail classes use.
 */
class AdminEmailPreviewController extends Controller
{
    private const TEMPLATES = ['otp', 'password-recovery', 'notification', 'reservation'];

    public function show(string $template): Response
    {
        abort_unless(in_array($template, self::TEMPLATES, true), 404);

        $brand = app(MailBranding::class)->data();

        [$view, $data] = match ($template) {
            'otp' => ['emails.account-otp', [
                'code' => '482913',
                'purpose' => 'verify your email address',
                'expiresInMinutes' => 10,
            ]],
            'password-recovery' => ['emails.password-recovery', [
                'resetUrl' => rtrim((string) $brand['website'], '/').'/account/password/reset?challenge=sample-challenge&token=sample-token',
                'code' => '731905',
                'expiresInMinutes' => 10,
                'reference' => 'sample-reference',
            ]],
            'notification' => ['emails.notifications.customer', [
                'notification' => (new CustomerNotification([
                    'category' => CustomerNotification::CATEGORY_ORDER,
                    'title' => 'Your order is confirmed',
                    'body' => 'Our kitchen in East Legon is preparing your order. You can follow every step from your account.',
                    'subject_reference' => 'SD-4098',
                    'action_path' => '/account',
                    'recipient_type' => CustomerNotification::RECIPIENT_CUSTOMER,
                ]))->forceFill(['created_at' => Carbon::now()]),
                'categoryLabel' => 'Order',
                'greetingName' => 'Kwame',
                'actionUrl' => rtrim((string) $brand['website'], '/').'/account',
                'actionLabel' => 'View in your account',
            ]],
            'reservation' => ['emails.notifications.reservation', [
                'reservation' => new Reservation([
                    'reference' => 'RSV-2048',
                    'contact_name' => 'Ama Mensah',
                    'party_size' => 4,
                    'starts_at' => Carbon::now()->addDays(2)->setTime(19, 0),
                    'ends_at' => Carbon::now()->addDays(2)->setTime(21, 0),
                    'status' => Reservation::STATUS_CONFIRMED,
                ]),
                'eventLabel' => 'Reservation confirmed',
                'detail' => 'Your table is held for 15 minutes past the booking time.',
                'audience' => 'customer',
                'actionUrl' => rtrim((string) $brand['website'], '/').'/reservations/RSV-2048',
            ]],
        };

        return response()->view($view, array_merge($data, ['brand' => $brand]));
    }
}
