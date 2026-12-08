<?php

namespace App\Mail;

use App\Models\CustomerNotification;
use App\Services\LifecycleNotifier;
use App\Services\MailBranding;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The shared branded e-mail for every recorded customer lifecycle
 * notification (order, payment, document, catering, reservation, …).
 *
 * It renders the same authoritative branding the application uses and never
 * recalculates or invents business values: the title, body, reference and
 * action path are the ones already recorded by the business service.
 */
class CustomerNotificationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly CustomerNotification $notification) {}

    public function envelope(): Envelope
    {
        $brand = app(MailBranding::class)->data();
        $reference = $this->notification->subject_reference;

        return new Envelope(
            subject: $brand['name'].' — '.$this->notification->title.($reference ? ' ('.$reference.')' : ''),
        );
    }

    public function content(): Content
    {
        $brand = app(MailBranding::class)->data();
        $category = (string) $this->notification->category;

        return new Content(
            view: 'emails.notifications.customer',
            text: 'emails.text.customer-notification',
            with: [
                'brand' => $brand,
                'notification' => $this->notification,
                'categoryLabel' => ucfirst($category),
                'greetingName' => $this->notification->customer?->name,
                'actionUrl' => $this->actionUrl($brand),
                'actionLabel' => $this->actionLabel(),
            ],
        );
    }

    /**
     * The action link is labelled by destination, so a guest knows the link
     * opens the public catering tracking page and a signed-in customer knows it
     * opens their account.
     */
    private function actionLabel(): string
    {
        $path = (string) $this->notification->action_path;

        if ($this->notification->category === CustomerNotification::CATEGORY_CATERING) {
            return str_starts_with($path, LifecycleNotifier::CATERING_TRACKING_PATH)
                ? 'Track Catering Enquiry'
                : 'View your catering request';
        }

        return 'View in your account';
    }

    private function actionUrl(array $brand): ?string
    {
        $path = $this->notification->action_path;

        return $path ? rtrim((string) ($brand['website'] ?? ''), '/').$path : null;
    }
}
