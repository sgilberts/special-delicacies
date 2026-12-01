/**
 * Phase 18 — notification centre filters.
 *
 * The `value` of every category option is the exact category string the backend
 * stores on a notification (see App\Models\CustomerNotification::CATEGORIES and
 * the CustomerNotificationController `in:` validation). Never rename or invent
 * one here: an unknown value is rejected by the API.
 */
export type NotificationCategoryOption = { value: string; label: string };

export type NotificationFilters = { category: string; onlyUnread: boolean };

export const NOTIFICATION_CATEGORIES: NotificationCategoryOption[] = [
  { value: "", label: "All categories" },
  { value: "order", label: "Orders" },
  { value: "catering", label: "Catering" },
  { value: "corporate", label: "Corporate meals" },
  { value: "school", label: "School meals" },
  { value: "reservation", label: "Reservations" },
  { value: "document", label: "Documents & payments" },
  { value: "payment", label: "Payments" },
  { value: "production", label: "Kitchen & production" },
];

export const NOTIFICATION_CATEGORY_LABELS: Record<string, string> = {
  order: "Order",
  catering: "Catering",
  corporate: "Corporate",
  school: "School",
  reservation: "Reservation",
  document: "Document",
  payment: "Payment",
  production: "Production",
};

export function notificationCategoryLabel(category: string): string {
  return NOTIFICATION_CATEGORY_LABELS[category] ?? category;
}

/**
 * Query parameters for GET /customer/notifications.
 *
 * An empty category means "all", so it is omitted rather than sent as an empty
 * string (which the API would reject). The API validates `unread` as a boolean
 * flag, so send 1 rather than "true".
 */
export function notificationFilterParams(filters: NotificationFilters): {
  category?: string;
  unread?: 1;
} {
  return {
    category: filters.category || undefined,
    unread: filters.onlyUnread ? 1 : undefined,
  };
}
