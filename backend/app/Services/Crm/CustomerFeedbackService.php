<?php

namespace App\Services\Crm;

use App\Models\Customer;
use App\Models\CustomerAuditLog;
use App\Models\CustomerFeedback;
use App\Models\Order;
use App\Models\User;
use App\Services\AuditService;
use DomainException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Internal customer feedback (decision C2 — owner approved).
 *
 * Only an authenticated customer may submit feedback, and the customer is taken
 * from the session — never from a customer id supplied by the request. Nothing
 * here publishes feedback: `config('crm.feedback.public_publication')` is false
 * and no public route reads this table.
 */
class CustomerFeedbackService
{
    /** An identical submission inside this window is a duplicate, not new feedback. */
    public const DUPLICATE_WINDOW_MINUTES = 30;

    public function __construct(private readonly AuditService $audit) {}

    /** @param  array<string, mixed>  $input */
    public function submit(Customer $customer, array $input, ?Request $request = null): CustomerFeedback
    {
        if (! config('crm.feedback.require_authenticated_customer', true)) {
            throw new DomainException('Feedback submission is not enabled.');
        }

        $rating = $input['rating'] ?? null;
        $comment = trim((string) ($input['comment'] ?? ''));

        if ($rating === null && $comment === '') {
            throw ValidationException::withMessages(['comment' => ['Please add a comment or a rating before submitting feedback.']]);
        }

        $order = null;
        if (! empty($input['order_number'])) {
            $order = Order::query()
                ->where('order_number', (string) $input['order_number'])
                ->where('customer_id', $customer->id)
                ->first();

            if (! $order) {
                // Ownership is verified against the customer's own orders: a
                // reference that belongs to someone else is simply unknown here.
                throw ValidationException::withMessages(['order_number' => ['No order with that reference belongs to your account.']]);
            }
        }

        return DB::transaction(function () use ($customer, $rating, $comment, $order, $request): CustomerFeedback {
            // The same words and rating sent again straight away is a double
            // submission, not a second opinion: it would only duplicate the
            // queue entry the team has already received.
            $duplicate = CustomerFeedback::query()
                ->where('customer_id', $customer->id)
                ->where('submitted_at', '>=', now()->subMinutes(self::DUPLICATE_WINDOW_MINUTES))
                ->when($rating === null, fn ($query) => $query->whereNull('rating'), fn ($query) => $query->where('rating', $rating))
                ->when($comment === '', fn ($query) => $query->whereNull('comment'), fn ($query) => $query->where('comment', $comment))
                ->exists();

            if ($duplicate) {
                throw ValidationException::withMessages([
                    'comment' => ['You have already sent this feedback. Change your message before submitting it again.'],
                ]);
            }

            $feedback = CustomerFeedback::create([
                'customer_id' => $customer->id,
                'organisation_id' => $order?->organisation_id,
                'order_id' => $order?->id,
                'rating' => $rating,
                'comment' => $comment === '' ? null : $comment,
                'status' => CustomerFeedback::STATUS_PENDING,
                'source' => CustomerFeedback::SOURCE_PORTAL,
                'submitted_at' => now(),
            ]);

            CustomerAuditLog::create([
                'customer_id' => $customer->id,
                'action' => 'customer.feedback.submitted',
                'entity_type' => CustomerFeedback::class,
                'entity_id' => (string) $feedback->id,
                'changed_fields' => ['rating', 'comment'],
                'ip_address' => $request?->ip(),
                'user_agent' => substr((string) $request?->userAgent(), 0, 500),
            ]);

            return $feedback;
        });
    }

    /** The customer's own feedback, newest first. */
    public function forCustomer(Customer $customer, int $perPage = 15): LengthAwarePaginator
    {
        return CustomerFeedback::query()
            ->where('customer_id', $customer->id)
            ->latest('submitted_at')->latest('id')
            ->paginate(max(1, min($perPage, 50)))
            ->through(fn (CustomerFeedback $feedback) => $this->present($feedback, false));
    }

    /**
     * Internal moderation queue. Financial values are never part of this payload.
     *
     * @param  array<string, mixed>  $filters
     */
    public function queue(array $filters = []): LengthAwarePaginator
    {
        $query = CustomerFeedback::query()->with(['customer:id,name,phone,email', 'moderator:id,name']);

        $status = (string) ($filters['status'] ?? '');
        if ($status !== '' && in_array($status, config('crm.feedback.statuses', []), true)) {
            $query->where('status', $status);
        }

        if (filled($filters['search'] ?? null)) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $filters['search']).'%';
            $query->whereHas('customer', fn ($customer) => $customer->where('name', 'like', $term)
                ->orWhere('phone', 'like', $term)->orWhere('email', 'like', $term));
        }

        return $query->latest('submitted_at')->latest('id')
            ->paginate(max(1, min((int) ($filters['per_page'] ?? 20), 100)))
            ->through(fn (CustomerFeedback $feedback) => $this->present($feedback, true));
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function moderate(CustomerFeedback $feedback, array $input, User $actor, Request $request): CustomerFeedback
    {
        $status = (string) ($input['status'] ?? '');
        if (! in_array($status, config('crm.feedback.statuses', []), true)) {
            throw ValidationException::withMessages(['status' => ['Unknown feedback status.']]);
        }

        $responseBody = array_key_exists('response_body', $input) ? trim((string) $input['response_body']) : null;

        return DB::transaction(function () use ($feedback, $status, $input, $responseBody, $actor, $request): CustomerFeedback {
            $before = ['status' => $feedback->status];

            $feedback->forceFill([
                'status' => $status,
                'moderated_by' => $actor->id,
                'moderated_at' => now(),
                'moderation_note' => isset($input['moderation_note']) ? substr(trim((string) $input['moderation_note']), 0, 500) : $feedback->moderation_note,
            ]);

            if ($responseBody !== null && $responseBody !== '') {
                $feedback->forceFill([
                    'response_body' => $responseBody,
                    'responded_by' => $actor->id,
                    'responded_at' => now(),
                ]);
            }

            $feedback->save();

            $this->audit->log($actor, 'crm.feedback.moderated', 'Moderated customer feedback #'.$feedback->id.'.', $feedback, $before, ['status' => $status], $request);

            return $feedback->refresh();
        });
    }

    /** @return array<string, mixed> */
    public function present(CustomerFeedback $feedback, bool $internal): array
    {
        $payload = [
            'id' => $feedback->id,
            'reference' => 'FB-'.str_pad((string) $feedback->id, 6, '0', STR_PAD_LEFT),
            'rating' => $feedback->rating,
            'comment' => $feedback->comment,
            'status' => $feedback->status,
            'source' => $feedback->source,
            'submitted_at' => $feedback->submitted_at,
            'response_body' => $feedback->response_body,
            'responded_at' => $feedback->responded_at,
        ];

        if ($internal) {
            $payload['customer'] = $feedback->customer ? [
                'id' => $feedback->customer->id,
                'name' => $feedback->customer->name,
                'phone' => $feedback->customer->phone,
            ] : null;
            $payload['moderated_at'] = $feedback->moderated_at;
            $payload['moderation_note'] = $feedback->moderation_note;
            $payload['moderated_by'] = $feedback->moderator?->name;
        }

        return $payload;
    }
}
