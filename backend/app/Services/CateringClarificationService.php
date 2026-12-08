<?php

namespace App\Services;

use App\Models\CateringClarificationMessage;
use App\Models\CateringRequest;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The clarification conversation on a catering request.
 *
 * A request already carries the single clarification message the restaurant
 * asked for; this service keeps the exchange that follows it: the customer's
 * reply, further staff questions and the staff answer. Nothing overwrites the
 * original clarification, and every message is tied to the request so both
 * sides read the same thread.
 */
class CateringClarificationService
{
    public function __construct(
        private readonly CateringRequestService $requests,
        private readonly NotificationService $notifications,
    ) {}

    /** Record a staff question or answer and tell the customer about it. */
    public function postStaffMessage(User $actor, CateringRequest $catering, string $body, Request $request): CateringClarificationMessage
    {
        return DB::transaction(function () use ($actor, $catering, $body, $request): CateringClarificationMessage {
            $message = $this->store($catering, CateringClarificationMessage::AUTHOR_STAFF, $actor->id, $actor->name, $body);

            $this->requests->recordEvent(
                $catering,
                'staff',
                $actor,
                'clarification_message',
                $catering->status,
                $catering->status,
                $request,
                ['message_id' => $message->id],
            );

            $this->notifications->dispatch([
                'category' => CustomerNotification::CATEGORY_CATERING,
                'event' => 'catering.clarification_message',
                'title' => 'New message about your catering request — '.$catering->reference,
                'body' => $body,
                'subject' => $catering,
                'reference' => $catering->reference,
                'action_path' => '/account/catering/'.urlencode((string) $catering->reference),
                'customer_id' => $catering->customer_id,
                'email' => $catering->contact_email,
                'phone' => $catering->contact_phone,
                'dedupe_key' => 'catering.clarification.'.$message->id,
            ]);

            $this->broadcast($catering);

            return $message;
        });
    }

    /**
     * Record the customer's reply. When the request is waiting on that reply it
     * moves back to review, which is the same transition staff would otherwise
     * perform by hand.
     */
    public function postCustomerReply(Customer $customer, CateringRequest $catering, string $body, Request $request): CateringClarificationMessage
    {
        return DB::transaction(function () use ($customer, $catering, $body, $request): CateringClarificationMessage {
            $locked = CateringRequest::query()->lockForUpdate()->findOrFail($catering->id);

            $message = $this->store($locked, CateringClarificationMessage::AUTHOR_CUSTOMER, $customer->id, $customer->name, $body);

            $from = $locked->status;
            $to = $from;
            if ($from === CateringRequest::STATUS_AWAITING_CLARIFICATION) {
                $locked->forceFill(['status' => CateringRequest::STATUS_UNDER_REVIEW])->save();
                $to = CateringRequest::STATUS_UNDER_REVIEW;
            }

            $this->requests->recordEvent(
                $locked,
                'customer',
                $customer,
                'clarification_replied',
                $from,
                $to,
                $request,
                ['message_id' => $message->id],
            );

            // The reply is inbound work for the catering desk.
            $this->notifications->dispatch([
                'category' => CustomerNotification::CATEGORY_CATERING,
                'event' => 'catering.clarification_reply',
                'title' => 'Customer replied — '.$locked->reference,
                'body' => $body,
                'subject' => $locked,
                'reference' => $locked->reference,
                'dedupe_key' => 'catering.clarification.'.$message->id,
                'staff' => [
                    'permission' => 'catering.requests.view',
                    'event' => 'catering.clarification_reply',
                    'title' => 'Customer replied to '.$locked->reference,
                    'action_path' => '/admin/catering?request='.$locked->id,
                    'label' => 'Open Catering Request',
                ],
            ]);

            $this->broadcast($locked);

            return $message;
        });
    }

    /** @return array<int, array<string, mixed>> */
    public function thread(CateringRequest $catering): array
    {
        return $catering->clarifications()->get()->map(fn (CateringClarificationMessage $message) => [
            'id' => $message->id,
            'author_type' => $message->author_type,
            'author_name' => $message->author_name,
            'body' => $message->body,
            'created_at' => $message->created_at,
        ])->values()->all();
    }

    private function store(CateringRequest $catering, string $authorType, ?int $authorId, ?string $authorName, string $body): CateringClarificationMessage
    {
        return CateringClarificationMessage::create([
            'catering_request_id' => $catering->id,
            'author_type' => $authorType,
            'author_id' => $authorId,
            'author_name' => $authorName,
            'body' => trim($body),
        ]);
    }

    private function broadcast(CateringRequest $catering): void
    {
        if ($catering->customer_id === null) {
            return;
        }

        app(CustomerAccountBroadcaster::class)->updated(
            (int) $catering->customer_id,
            CustomerAccountBroadcaster::CATERING,
            (int) $catering->id,
        );
    }
}
