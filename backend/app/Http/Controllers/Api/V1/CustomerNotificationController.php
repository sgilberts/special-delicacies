<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\CustomerNotificationDeleted;
use App\Http\Controllers\Controller;
use App\Models\CustomerNotification;
use App\Models\NotificationPreference;
use App\Models\Organisation;
use App\Services\NotificationPresentation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 18 — the customer notification centre and communication history.
 *
 * Every query is scoped to the authenticated customer. An organisation view
 * additionally requires the representative's `view` permission on that
 * organisation (route middleware), so one organisation can never read another's
 * communication record.
 */
class CustomerNotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = CustomerNotification::query()
            ->forInbox()
            ->where('customer_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        return $this->respond($request, (int) $request->user()->id, null);
    }

    public function organisationIndex(Request $request, Organisation $organisation): JsonResponse
    {
        return $this->respond($request, (int) $request->user()->id, (int) $organisation->id);
    }

    private function respond(Request $request, int $customerId, ?int $organisationId): JsonResponse
    {
        $validated = $request->validate([
            'category' => ['nullable', 'string', 'in:'.implode(',', CustomerNotification::CATEGORIES)],
            'unread' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $base = CustomerNotification::query()
            ->forInbox()
            ->where('customer_id', $customerId)
            ->when($organisationId !== null, fn ($query) => $query->where('organisation_id', $organisationId))
            ->when($validated['category'] ?? null, fn ($query, $category) => $query->where('category', $category));

        $unread = (clone $base)->unread()->count();

        $page = (clone $base)
            ->when($request->boolean('unread'), fn ($query) => $query->unread())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 25));

        return response()->json([
            'success' => true,
            'data' => [
                'notifications' => collect($page->items())->map(fn (CustomerNotification $notification) => $this->present($notification))->values(),
                'unread_count' => $unread,
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'per_page' => $page->perPage(),
                    'total' => $page->total(),
                ],
            ],
        ]);
    }

    public function markRead(Request $request, CustomerNotification $notification): JsonResponse
    {
        abort_unless((int) $notification->customer_id === (int) $request->user()->id, 404);

        if ($notification->read_at === null) {
            $notification->forceFill(['read_at' => now()])->save();
        }

        return response()->json(['success' => true, 'data' => $this->present($notification->fresh())]);
    }

    public function show(Request $request, CustomerNotification $notification): JsonResponse
    {
        abort_unless((int) $notification->customer_id === (int) $request->user()->id, 404);

        if ($notification->read_at === null) {
            $notification->forceFill(['read_at' => now()])->save();
        }

        return response()->json(['success' => true, 'data' => $this->present($notification->fresh(), detailed: true)]);
    }

    public function destroy(Request $request, CustomerNotification $notification): JsonResponse
    {
        abort_unless((int) $notification->customer_id === (int) $request->user()->id, 404);

        // The notification record only: the invoice, receipt, reservation or order
        // it describes keeps its own lifecycle and audit history.
        $notification->delete();

        $this->broadcastDeletion($request, [(int) $notification->id]);

        return response()->json(['success' => true, 'data' => [
            'deleted_id' => (int) $notification->id,
            'unread_count' => $this->unreadCount((int) $request->user()->id),
        ]]);
    }

    public function bulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'notification_ids' => ['required_without:delete_all', 'array', 'max:100'],
            'notification_ids.*' => ['integer'],
            'delete_all' => ['nullable', 'boolean'],
            'category' => ['required_if:delete_all,true', 'nullable', 'string', 'in:'.implode(',', CustomerNotification::CATEGORIES)],
        ]);

        $customerId = (int) $request->user()->id;

        $query = CustomerNotification::query()
            ->forInbox()
            ->where('customer_id', $customerId);

        if ($request->boolean('delete_all')) {
            $query->where('category', $validated['category']);
        } else {
            $query->whereIn('id', $validated['notification_ids'] ?? []);
        }

        $deletedIds = $query->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($deletedIds !== []) {
            CustomerNotification::query()->whereIn('id', $deletedIds)->delete();
            $this->broadcastDeletion($request, $deletedIds);
        }

        return response()->json(['success' => true, 'data' => [
            'deleted_ids' => $deletedIds,
            'unread_count' => $this->unreadCount($customerId),
        ]]);
    }

    /** Tell the customer's other sessions that these notifications are gone. */
    private function broadcastDeletion(Request $request, array $ids): void
    {
        $customerId = (int) $request->user()->id;
        $unread = $this->unreadCount($customerId);

        foreach ($ids as $id) {
            try {
                event(new CustomerNotificationDeleted($customerId, (int) $id, $unread));
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
    }

    private function unreadCount(int $customerId): int
    {
        return CustomerNotification::query()->forInbox()->where('customer_id', $customerId)->unread()->count();
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $updated = CustomerNotification::query()
            ->forInbox()
            ->where('customer_id', (int) $request->user()->id)
            ->unread()
            ->update(['read_at' => now()]);

        return response()->json(['success' => true, 'data' => ['marked' => $updated]]);
    }

    public function preferences(Request $request): JsonResponse
    {
        $preference = NotificationPreference::forCustomer((int) $request->user()->id);

        return response()->json(['success' => true, 'data' => $this->presentPreferences($preference)]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email_enabled' => ['required', 'boolean'],
            'sms_enabled' => ['required', 'boolean'],
        ]);

        $preference = NotificationPreference::forCustomer((int) $request->user()->id);
        $preference->update($validated);

        return response()->json(['success' => true, 'data' => $this->presentPreferences($preference->fresh())]);
    }

    /** @return array<string, mixed> */
    private function present(CustomerNotification $notification, bool $detailed = false): array
    {
        return [
            'id' => $notification->id,
            'category' => $notification->category,
            'category_label' => NotificationPresentation::categoryLabel($notification->category),
            'event' => $notification->event,
            'title' => $notification->title,
            'body' => $notification->body,
            'reference' => $notification->subject_reference,
            'organisation_id' => $notification->organisation_id,
            'action_path' => $notification->action_path,
            'action_label' => NotificationPresentation::actionLabel(
                null,
                (string) $notification->category,
                $notification->subject_type,
                $notification->subject_id,
                $notification->event,
            ),
            'subject_type' => NotificationPresentation::subjectLabel($notification->subject_type),
            'subject_id' => $notification->subject_id,
            'status' => NotificationPresentation::subjectStatus($notification->subject_type, $notification->subject_id),
            'event_at' => NotificationPresentation::eventAt($notification->subject_type, $notification->subject_id),
            'channels' => $notification->channels,
            'read_at' => $notification->read_at?->toIso8601String(),
            'created_at' => $notification->created_at?->toIso8601String(),
            'detail_url' => '/account/notifications/'.$notification->id,
            ...($detailed ? ['recipient' => [
                'email' => $notification->recipient_email,
                'phone' => $notification->recipient_phone,
            ]] : []),
        ];
    }

    /** @return array<string, mixed> */
    private function presentPreferences(NotificationPreference $preference): array
    {
        return [
            'email_enabled' => (bool) $preference->email_enabled,
            'sms_enabled' => (bool) $preference->sms_enabled,
            // Always on: this is the customer's own communication history.
            'in_app_enabled' => true,
        ];
    }
}
