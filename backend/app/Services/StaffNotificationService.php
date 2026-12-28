<?php

namespace App\Services;

use App\Events\StaffNotificationCreated;
use App\Events\StaffNotificationDeleted;
use App\Models\StaffNotification;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Records a business event in the notification centre of every staff member
 * entitled to see it.
 *
 * Recipients are resolved from the existing RBAC permission that already guards
 * the module (for example `reservations.view`); Super Admin always receives it.
 * Nothing here mutates the business record — the notification only describes a
 * change the owning service has already committed.
 */
class StaffNotificationService
{
    /**
     * @param  array{
     *     category: string,
     *     event: string,
     *     title: string,
     *     body?: ?string,
     *     subject?: ?Model,
     *     reference?: ?string,
     *     action_path?: ?string,
     *     action_label?: ?string,
     *     customer_id?: ?int,
     *     details?: ?array<string, mixed>,
     *     permission: string|array<int, array<int, string>>,
     *     dedupe_key: string,
     * }  $message
     * @return array<int, StaffNotification>
     */
    public function dispatch(array $message): array
    {
        if (empty($message['permission'])) {
            return [];
        }

        $created = [];

        foreach ($this->recipientIds($message['permission']) as $userId) {
            $key = 'staff.'.sha1(($message['dedupe_key'] ?? $message['event']).':'.$userId);
            if (StaffNotification::query()->where('dedupe_key', $key)->exists()) {
                continue;
            }

            $notification = StaffNotification::create([
                'user_id' => $userId,
                'customer_id' => $message['customer_id'] ?? null,
                'category' => $message['category'],
                'event' => $message['event'],
                'title' => $message['title'],
                'body' => $message['body'] ?? null,
                'details' => $message['details'] ?? null,
                'subject_type' => isset($message['subject']) ? $message['subject']::class : null,
                'subject_id' => isset($message['subject']) ? $message['subject']->getKey() : null,
                'subject_reference' => $message['reference'] ?? null,
                'action_path' => $message['action_path'] ?? null,
                'action_label' => $message['action_label'] ?? null,
                'dedupe_key' => $key,
            ]);

            $created[] = $notification;

            try {
                event(new StaffNotificationCreated($notification));
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $created;
    }

    /**
     * Active staff holding one permission, or — for a list of groups — at least
     * one permission from every group.
     *
     * @param  string|array<int, array<int, string>>  $permission
     * @return array<int, int>
     */
    private function recipientIds(string|array $permission): array
    {
        $groups = is_string($permission) ? [[$permission]] : $permission;

        return User::query()
            ->where('users.is_active', true)
            ->where(function ($query) use ($groups): void {
                $query->where(function ($holder) use ($groups): void {
                    foreach ($groups as $slugs) {
                        $holder->whereHas('roles.permissions', fn ($roles) => $roles->whereIn('permissions.slug', $slugs));
                    }
                })->orWhereHas('roles', fn ($roles) => $roles->where('roles.slug', 'super-admin'));
            })
            ->pluck('users.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** Tell the recipient's other sessions that a notification is gone. */
    public function broadcastDeletion(StaffNotification $notification): void
    {
        try {
            event(new StaffNotificationDeleted(
                (int) $notification->user_id,
                (int) $notification->id,
                $this->unreadCount((int) $notification->user_id),
            ));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function unreadCount(int $userId): int
    {
        return StaffNotification::query()->where('user_id', $userId)->unread()->count();
    }
}
