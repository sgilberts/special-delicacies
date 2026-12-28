<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\StaffNotification;
use App\Models\User;
use App\Services\NotificationPresentation;
use App\Services\ServiceAccess;
use App\Services\StaffNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The staff notification centre.
 *
 * Every query is scoped to the authenticated recipient: a staff member can only
 * read or delete notifications addressed to them, and deleting one removes the
 * notification record only. The order, reservation, invoice, payment, refund or
 * customer it describes is never touched.
 */
class AdminNotificationController extends Controller
{
    public function __construct(private readonly StaffNotificationService $notifications) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category' => ['nullable', 'string', 'in:'.implode(',', StaffNotification::CATEGORIES)],
            'unread' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $userId = (int) $request->user()->id;

        $base = StaffNotification::query()
            ->where('user_id', $userId)
            ->when($validated['category'] ?? null, fn ($query, $category) => $query->where('category', $category));

        $unread = (clone $base)->unread()->count();

        $page = (clone $base)
            ->with('customer:id,name,email,phone')
            ->when($request->boolean('unread'), fn ($query) => $query->unread())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 20));

        $canSeeCustomer = $this->canSeeCustomerDetails($request->user());

        return response()->json([
            'success' => true,
            'data' => [
                'notifications' => collect($page->items())
                    ->map(fn (StaffNotification $notification) => $this->present($notification, $canSeeCustomer))
                    ->values(),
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

    public function show(Request $request, StaffNotification $notification): JsonResponse
    {
        $this->assertOwned($request, $notification);

        // Opening the detail view is reading the notification.
        if ($notification->read_at === null) {
            $notification->forceFill(['read_at' => now()])->save();
        }

        $notification->loadMissing('customer:id,name,email,phone');

        return response()->json([
            'success' => true,
            'data' => $this->present($notification, $this->canSeeCustomerDetails($request->user()), detailed: true),
        ]);
    }

    public function markRead(Request $request, StaffNotification $notification): JsonResponse
    {
        $this->assertOwned($request, $notification);

        if ($notification->read_at === null) {
            $notification->forceFill(['read_at' => now()])->save();
        }

        return response()->json(['success' => true, 'data' => [
            'notification' => $this->present($notification->fresh('customer'), $this->canSeeCustomerDetails($request->user())),
            'unread_count' => $this->notifications->unreadCount((int) $request->user()->id),
        ]]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $updated = StaffNotification::query()
            ->where('user_id', (int) $request->user()->id)
            ->unread()
            ->update(['read_at' => now()]);

        return response()->json(['success' => true, 'data' => ['marked' => $updated, 'unread_count' => 0]]);
    }

    public function destroy(Request $request, StaffNotification $notification): JsonResponse
    {
        $this->assertOwned($request, $notification);

        // The notification record only: the related business record is untouched.
        $notification->delete();
        $this->notifications->broadcastDeletion($notification);

        return response()->json(['success' => true, 'data' => [
            'deleted_id' => (int) $notification->id,
            'unread_count' => $this->notifications->unreadCount((int) $request->user()->id),
        ]]);
    }

    public function bulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'notification_ids' => ['required_without:delete_all', 'array', 'max:100'],
            'notification_ids.*' => ['integer'],
            'delete_all' => ['nullable', 'boolean'],
            // Deleting a whole category requires naming the category: there is no
            // unrestricted delete-all.
            'category' => ['required_if:delete_all,true', 'nullable', 'string', 'in:'.implode(',', StaffNotification::CATEGORIES)],
        ]);

        $userId = (int) $request->user()->id;

        $query = StaffNotification::query()->where('user_id', $userId);

        if ($request->boolean('delete_all')) {
            $query->where('category', $validated['category']);
        } else {
            $query->whereIn('id', $validated['notification_ids'] ?? []);
        }

        $notifications = $query->get();
        $deletedIds = [];

        foreach ($notifications as $notification) {
            $deletedIds[] = (int) $notification->id;
            $notification->delete();
        }

        foreach ($deletedIds as $id) {
            try {
                event(new \App\Events\StaffNotificationDeleted($userId, $id, $this->notifications->unreadCount($userId)));
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        return response()->json(['success' => true, 'data' => [
            'deleted_ids' => $deletedIds,
            'unread_count' => $this->notifications->unreadCount($userId),
        ]]);
    }

    private function assertOwned(Request $request, StaffNotification $notification): void
    {
        // A staff member can never read or delete another staff member's notification.
        abort_unless((int) $notification->user_id === (int) $request->user()->id, 404);
    }

    private function canSeeCustomerDetails(?User $user): bool
    {
        return $user !== null
            && ($user->hasRole('super-admin') || $user->hasPermission('customers.view'));
    }

    /** @return array<string, mixed> */
    private function present(StaffNotification $notification, bool $canSeeCustomer, bool $detailed = false): array
    {
        $customer = $canSeeCustomer ? $notification->customer : null;
        // Permissions can be withdrawn after a notification was recorded, so the
        // amounts are checked again every time they are shown.
        $details = $notification->details;
        $user = auth()->user();
        $moneyHidden = $details !== null && ! ($user instanceof User && ($user->hasPermission('financials.view')
            || ServiceAccess::canViewMoney($user, (string) ($details['source'] ?? 'reservation'))));

        return [
            'id' => $notification->id,
            'category' => $notification->category,
            'category_label' => NotificationPresentation::categoryLabel($notification->category),
            'event' => $notification->event,
            'title' => $notification->title,
            'body' => $moneyHidden ? 'Payment details require financial access.' : $notification->body,
            'details' => $moneyHidden ? null : $details,
            'reference' => $notification->subject_reference,
            'action_path' => NotificationPresentation::actionPath(
                $notification->action_path,
                (string) $notification->category,
                $notification->subject_type,
                $notification->subject_id,
            ),
            'action_label' => NotificationPresentation::actionLabel(
                $notification->action_label,
                (string) $notification->category,
                $notification->subject_type,
                $notification->subject_id,
                $notification->event,
            ),
            'subject_type' => NotificationPresentation::subjectLabel($notification->subject_type),
            'subject_id' => $notification->subject_id,
            'status' => NotificationPresentation::subjectStatus($notification->subject_type, $notification->subject_id),
            'event_at' => NotificationPresentation::eventAt($notification->subject_type, $notification->subject_id),
            'read_at' => $notification->read_at?->toIso8601String(),
            'created_at' => $notification->created_at?->toIso8601String(),
            'customer' => $customer ? [
                'id' => $customer->id,
                'name' => $customer->name,
                'email' => $customer->email,
                'phone' => $customer->phone,
            ] : null,
            'can_delete' => true,
            'can_view_customer' => $canSeeCustomer,
            'detail_url' => '/admin/notifications/'.$notification->id,
        ];
    }
}
