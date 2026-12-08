<?php

namespace App\Services;

use App\Contracts\SmsOtpDelivery;
use App\Exceptions\OtpDeliveryUnavailable;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\NotificationDelivery;
use App\Models\NotificationPreference;
use App\Models\OrganisationMembership;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Phase 18 — the single place that records and delivers a lifecycle
 * notification.
 *
 * The tracking/notification layer is presentation only: this service never
 * mutates an order, document, payment, reservation, production or delivery
 * record. Every message is derived from a change that already happened in the
 * authoritative business service, and is recorded once per recipient through a
 * dedupe key so a retried request cannot double-notify a customer.
 */
class NotificationService
{
    public function __construct(private readonly SmsOtpDelivery $sms) {}

    /**
     * @param  array{
     *     category: string,
     *     event: string,
     *     title: string,
     *     body?: ?string,
     *     subject?: ?Model,
     *     reference?: ?string,
     *     action_path?: ?string,
     *     customer_id?: ?int,
     *     customer_ids?: array<int, int>,
     *     organisation_id?: ?int,
     *     notify_organisation?: bool,
     *     email?: ?string,
     *     phone?: ?string,
     *     dedupe_key: string,
     *     deliver_email?: bool,
     *     deliver_sms?: bool,
     * }  $message
     * @return array<int, CustomerNotification>
     */
    public function dispatch(array $message): array
    {
        $created = [];

        foreach ($this->recipients($message) as $recipient) {
            $key = $message['dedupe_key'].':'.$recipient['key'];
            if (CustomerNotification::query()->where('dedupe_key', $key)->exists()) {
                continue;
            }

            $notification = CustomerNotification::create([
                'customer_id' => $recipient['customer_id'],
                'organisation_id' => $message['organisation_id'] ?? null,
                'recipient_type' => $recipient['customer_id']
                    ? CustomerNotification::RECIPIENT_CUSTOMER
                    : CustomerNotification::RECIPIENT_GUEST,
                'recipient_email' => $recipient['email'],
                'recipient_phone' => $recipient['phone'],
                'category' => $message['category'],
                'event' => $message['event'],
                'title' => $message['title'],
                'body' => $message['body'] ?? null,
                'subject_type' => isset($message['subject']) ? $message['subject']::class : null,
                'subject_id' => isset($message['subject']) ? $message['subject']->getKey() : null,
                'subject_reference' => $message['reference'] ?? null,
                'action_path' => $message['action_path'] ?? null,
                'dedupe_key' => $key,
            ]);

            $this->deliver($notification, $message);

            $created[] = $notification;
        }

        return $created;
    }

    /**
     * Resolve every recipient of one lifecycle message.
     *
     * @return array<int, array{key: string, customer_id: int|null, email: string|null, phone: string|null}>
     */
    private function recipients(array $message): array
    {
        $recipients = [];

        $customerIds = array_filter(array_merge(
            isset($message['customer_id']) ? [(int) $message['customer_id']] : [],
            array_map('intval', $message['customer_ids'] ?? []),
        ));

        if ($customerIds !== []) {
            $customers = Customer::query()->whereIn('id', array_values(array_unique($customerIds)))->get();
            foreach ($customers as $customer) {
                $recipients['c'.$customer->id] = [
                    'key' => 'c'.$customer->id,
                    'customer_id' => $customer->id,
                    'email' => $customer->email,
                    'phone' => $customer->phone,
                ];
            }
        }

        if (! empty($message['organisation_id']) && ($message['notify_organisation'] ?? false)) {
            $members = OrganisationMembership::query()
                ->with('customer')
                ->where('organisation_id', $message['organisation_id'])
                ->where('status', OrganisationMembership::STATUS_ACTIVE)
                ->get();

            foreach ($members as $member) {
                $customer = $member->customer;
                if (! $customer || ! $customer->is_active) {
                    continue;
                }
                $recipients['c'.$customer->id] = [
                    'key' => 'c'.$customer->id,
                    'customer_id' => $customer->id,
                    'email' => $customer->email,
                    'phone' => $customer->phone,
                ];
            }
        }

        if ($recipients === [] && (! empty($message['email']) || ! empty($message['phone']))) {
            $recipients['guest'] = [
                'key' => 'guest',
                'customer_id' => null,
                'email' => $message['email'] ?? null,
                'phone' => $message['phone'] ?? null,
            ];
        }

        return array_values($recipients);
    }

    /** Deliver the recorded notification on the channels that are configured and enabled. */
    private function deliver(CustomerNotification $notification, array $message): void
    {
        $channels = ['in_app' => NotificationDelivery::STATUS_SENT];
        $this->recordDelivery($notification, NotificationDelivery::CHANNEL_IN_APP, NotificationDelivery::STATUS_SENT,
            'Recorded in the customer notification centre.');

        $preferences = $notification->customer_id
            ? NotificationPreference::forCustomer($notification->customer_id)
            : null;

        // Reservation and commercial-document notifiers already delivered their
        // e-mail; the record then only keeps the in-app copy.
        if (($message['deliver_email'] ?? true) && $notification->recipient_email) {
            $channels['email'] = $preferences && ! $preferences->email_enabled
                ? NotificationDelivery::STATUS_SKIPPED
                : $this->sendEmail($notification);
        }

        if (($message['deliver_sms'] ?? true) && $notification->recipient_phone) {
            $channels['sms'] = $preferences && ! $preferences->sms_enabled
                ? NotificationDelivery::STATUS_SKIPPED
                : $this->sendSms($notification);
        }

        $notification->forceFill(['channels' => $channels])->save();
    }

    private function sendEmail(CustomerNotification $notification): string
    {
        $subject = 'Special Delicacies — '.$notification->title;
        $link = $notification->action_path
            ? rtrim((string) config('app.frontend_url', config('app.url')), '/').$notification->action_path
            : null;
        $lines = array_filter([
            $notification->title.'.',
            $notification->body,
            $notification->subject_reference ? 'Reference: '.$notification->subject_reference : null,
            $link ? $this->linkLabel($notification, (string) $notification->action_path).': '.$link : null,
            '',
            'Special Delicacies',
        ]);

        try {
            Mail::raw(implode("\n", $lines), function ($message) use ($notification, $subject): void {
                $message->to($notification->recipient_email)->subject($subject);
            });
            $this->recordDelivery($notification, NotificationDelivery::CHANNEL_EMAIL, NotificationDelivery::STATUS_SENT, null);

            return NotificationDelivery::STATUS_SENT;
        } catch (Throwable $exception) {
            $this->recordDelivery($notification, NotificationDelivery::CHANNEL_EMAIL, NotificationDelivery::STATUS_FAILED,
                $exception->getMessage());

            return NotificationDelivery::STATUS_FAILED;
        }
    }

    /**
     * The e-mail action link is labelled by destination, so a guest knows the
     * link opens the public catering tracking page and a signed-in customer
     * knows it opens their account.
     */
    private function linkLabel(CustomerNotification $notification, string $actionPath): string
    {
        if ($notification->category === CustomerNotification::CATEGORY_CATERING) {
            return str_starts_with($actionPath, LifecycleNotifier::CATERING_TRACKING_PATH)
                ? 'Track Catering Enquiry'
                : 'View your catering request';
        }

        return 'View';
    }

    /**
     * SMS reuses the existing Arkesel adapter through the SmsOtpDelivery
     * contract. When the provider is not configured the adapter refuses to send
     * and the delivery is recorded as skipped — never as delivered.
     */
    private function sendSms(CustomerNotification $notification): string
    {
        try {
            $this->sms->send($notification->recipient_phone, mb_substr(
                $notification->title.($notification->subject_reference ? ' ('.$notification->subject_reference.')' : ''),
                0,
                300,
            ));
            $this->recordDelivery($notification, NotificationDelivery::CHANNEL_SMS, NotificationDelivery::STATUS_SENT, null);

            return NotificationDelivery::STATUS_SENT;
        } catch (OtpDeliveryUnavailable $exception) {
            $this->recordDelivery($notification, NotificationDelivery::CHANNEL_SMS, NotificationDelivery::STATUS_SKIPPED,
                $exception->getMessage());

            return NotificationDelivery::STATUS_SKIPPED;
        } catch (Throwable $exception) {
            $this->recordDelivery($notification, NotificationDelivery::CHANNEL_SMS, NotificationDelivery::STATUS_FAILED,
                $exception->getMessage());

            return NotificationDelivery::STATUS_FAILED;
        }
    }

    private function recordDelivery(CustomerNotification $notification, string $channel, string $status, ?string $detail): void
    {
        $notification->deliveries()->create([
            'channel' => $channel,
            'status' => $status,
            'detail' => $detail ? mb_substr($detail, 0, 500) : null,
            'created_at' => now(),
        ]);
    }
}
