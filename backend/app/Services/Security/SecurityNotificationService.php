<?php

namespace App\Services\Security;

use App\Mail\AccountSecurityMail;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Deliver account security email.
 *
 * Only a verified address on the account itself is used: a security notice is
 * never sent to an unverified or unrelated address. Delivery is queued where
 * the application is configured to queue, and a mail outage is reported and
 * recorded on the alert rather than allowed to fail the sign-in.
 */
class SecurityNotificationService
{
    /**
     * @return array{sent:bool, error:?string}
     */
    public function send(string $event, Model $account, array $context = []): array
    {
        $email = trim((string) $account->getAttribute('email'));

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['sent' => false, 'error' => 'The account has no usable email address.'];
        }

        if ($account->getAttribute('email_verified_at') === null) {
            return ['sent' => false, 'error' => 'The account email address is not verified.'];
        }

        try {
            $mail = new AccountSecurityMail($event, $context);

            if ((bool) config('login-security.notifications.queue', true)) {
                Mail::to($email)->queue($mail);
            } else {
                Mail::to($email)->send($mail);
            }

            return ['sent' => true, 'error' => null];
        } catch (Throwable $exception) {
            report($exception);

            return ['sent' => false, 'error' => mb_substr($exception->getMessage(), 0, 250)];
        }
    }

    /** The account's own security page, used as the safe review link. */
    public function securityUrl(Model $account): string
    {
        $base = rtrim((string) config('app.frontend_url', config('app.url')), '/');
        $path = $account instanceof Customer ? '/account/security' : '/admin/profile/security';

        return $base.$path;
    }

    /** The public confirmation page, carrying a single-use action token. */
    public function confirmationUrl(string $publicId, string $token): string
    {
        $base = rtrim((string) config('app.frontend_url', config('app.url')), '/');

        return $base.'/security/login-confirmation/'.rawurlencode($publicId).'?token='.rawurlencode($token);
    }
}
