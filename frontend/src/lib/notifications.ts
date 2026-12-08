import type { NotificationRecord } from "@/types/notifications";

export const NOTIFICATIONS_UPDATED_EVENT = "special-delicacies:notifications-updated";
export const STAFF_NOTIFICATIONS_UPDATED_EVENT = "special-delicacies:staff-notifications-updated";

export function formatNotificationDate(value: string | null): string {
  if (!value) return "—";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "—";
  return date.toLocaleString(undefined, {
    day: "2-digit",
    month: "short",
    year: "numeric",
    hour: "2-digit",
    minute: "2-digit",
  });
}

export function notificationInitials(name: string | null | undefined): string {
  if (!name) return "?";
  return name
    .trim()
    .split(/\s+/)
    .slice(0, 2)
    .map((part) => part.charAt(0).toUpperCase())
    .join("");
}

/** Human status tone used by the detail pages. */
export function statusTone(status: string | null): "success" | "warning" | "danger" | "neutral" {
  if (!status) return "neutral";
  const value = status.toLowerCase();
  if (["completed", "confirmed", "paid", "active", "delivered", "approved", "issued", "accepted", "succeeded", "seated"].includes(value)) return "success";
  if (["cancelled", "declined", "failed", "rejected", "void", "inactive", "no show", "refunded"].includes(value)) return "danger";
  if (["pending", "requested", "awaiting payment", "draft", "open", "preparing", "queued"].includes(value)) return "warning";
  return "neutral";
}

/** Tell every notification surface in this tab that the list changed. */
export function announceNotificationsUpdated(scope: "staff" | "customer"): void {
  window.dispatchEvent(new Event(scope === "staff" ? STAFF_NOTIFICATIONS_UPDATED_EVENT : NOTIFICATIONS_UPDATED_EVENT));
}

export function sortByNewest(items: NotificationRecord[]): NotificationRecord[] {
  return [...items].sort((a, b) => (b.created_at ?? "").localeCompare(a.created_at ?? ""));
}
