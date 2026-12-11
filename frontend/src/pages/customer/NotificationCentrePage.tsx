import { useCallback, useEffect, useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { ArrowLeft, Bell, CheckCheck, Trash2 } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { getCustomerEcho } from "@/lib/customerEcho";
import { useCustomerAccount } from "@/app/providers/useCustomerAccount";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import PageHeader from "@/components/public/PageHeader";
import { MotionPage } from "@/components/ui/MotionPrimitives";
import {
  announceNotificationsUpdated,
  formatNotificationDate,
  NOTIFICATIONS_UPDATED_EVENT,
} from "@/lib/notifications";
import { NOTIFICATION_CATEGORIES, notificationFilterParams } from "@/lib/notificationFilters";
import type { NotificationListResponse, NotificationRecord } from "@/types/notifications";

type Preferences = { email_enabled: boolean; sms_enabled: boolean; in_app_enabled: boolean };

/**
 * The customer notification centre and communication history.
 *
 * Every entry is a recorded milestone from an authoritative business record.
 * Reading a notification here never changes an order, payment or document.
 */
export default function NotificationCentrePage() {
  const navigate = useNavigate();
  const confirm = useConfirm();
  const account = useCustomerAccount();

  const [items, setItems] = useState<NotificationRecord[]>([]);
  const [unread, setUnread] = useState(0);
  const [category, setCategory] = useState("");
  const [onlyUnread, setOnlyUnread] = useState(false);
  const [preferences, setPreferences] = useState<Preferences | null>(null);
  const [selected, setSelected] = useState<number[]>([]);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const [customerId, setCustomerId] = useState<number | null>(account.customerId);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const response = await customerApi.get<{ data: NotificationListResponse }>("/customer/notifications", {
        params: { per_page: 50, ...notificationFilterParams({ category, onlyUnread }) },
      });
      setItems(response.data.data?.notifications ?? []);
      setUnread(response.data.data?.unread_count ?? 0);
      setSelected([]);
      setError("");
    } catch {
      setError("We could not load your notifications. Please sign in again.");
    } finally {
      setLoading(false);
    }
  }, [category, onlyUnread]);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    const refresh = () => void load();
    window.addEventListener(NOTIFICATIONS_UPDATED_EVENT, refresh);
    return () => window.removeEventListener(NOTIFICATIONS_UPDATED_EVENT, refresh);
  }, [load]);

  useEffect(() => {
    customerApi
      .get<{ data: Preferences }>("/customer/notifications/preferences")
      .then((response) => setPreferences(response.data.data))
      .catch(() => {
        // Preferences are optional: the history above still works without them.
      });
  }, []);

  // The customer's own private channel: a deletion in another session removes the row here.
  // It must authorise with the customer token, never the staff session.
  useEffect(() => {
    if (customerId) return;
    customerApi
      .get<{ data: { id: number } }>("/customer/profile")
      .then((response) => setCustomerId(response.data.data?.id ?? null))
      .catch(() => setCustomerId(null));
  }, [customerId]);

  useEffect(() => {
    if (!customerId) return;
    const client = getCustomerEcho();
    if (!client) return;
    const channel = client.private(`customer.notifications.${customerId}`);
    channel.listen(".customer.notification.deleted", () => void load());
    return () => {
      client.leave(`customer.notifications.${customerId}`);
    };
  }, [customerId, load]);

  async function markAllRead() {
    await customerApi.post("/customer/notifications/read-all").catch(() => undefined);
    announceNotificationsUpdated("customer");
    setMessage("All notifications marked as read.");
    await load();
  }

  async function openNotification(notification: NotificationRecord) {
    if (!notification.read_at) {
      await customerApi.post(`/customer/notifications/${notification.id}/read`).catch(() => undefined);
      announceNotificationsUpdated("customer");
    }
    navigate(`/account/notifications/${notification.id}`);
  }

  async function remove(notification: NotificationRecord) {
    const confirmed = await confirm({
      title: "Delete this notification?",
      message: `"${notification.title}" will be removed from your notifications. Your order, invoice or booking is not affected.`,
      confirmLabel: "Delete notification",
      tone: "danger",
    });
    if (!confirmed) return;

    setBusy(true);
    try {
      await customerApi.delete(`/customer/notifications/${notification.id}`);
      announceNotificationsUpdated("customer");
      await load();
    } finally {
      setBusy(false);
    }
  }

  async function deleteSelected() {
    if (selected.length === 0) return;
    const confirmed = await confirm({
      title: `Delete ${selected.length} notification${selected.length === 1 ? "" : "s"}?`,
      message: "The selected notifications will be removed from your list. Your orders, invoices and bookings are never deleted.",
      confirmLabel: "Delete selected",
      tone: "danger",
    });
    if (!confirmed) return;

    setBusy(true);
    try {
      await customerApi.post("/customer/notifications/bulk-delete", { notification_ids: selected });
      announceNotificationsUpdated("customer");
      await load();
    } finally {
      setBusy(false);
    }
  }

  async function savePreferences(next: Preferences) {
    setPreferences(next);
    setMessage("");
    setError("");
    try {
      const response = await customerApi.patch<{ data: Preferences }>("/customer/notifications/preferences", {
        email_enabled: next.email_enabled,
        sms_enabled: next.sms_enabled,
      });
      setPreferences(response.data.data);
      setMessage("Notification preferences saved.");
    } catch {
      setError("We could not save your preferences. Please try again.");
    }
  }

  const allSelected = items.length > 0 && selected.length === items.length;

  return (
    <div>
      <PageHeader
        eyebrow="Your account"
        title="Notifications"
        subtitle="Every update about your orders, requests, documents and reservations — and how we contacted you."
        align="start"
        actions={
          <>
            {unread > 0 && (
              <span className="sd-chip sd-chip--accent tabular-nums" aria-live="polite">
                {unread} unread
              </span>
            )}
            <button
              type="button"
              onClick={() => void markAllRead()}
              disabled={unread === 0}
              className="sd-btn sd-btn--secondary sd-btn--sm"
            >
              <CheckCheck size={15} aria-hidden="true" /> Mark all read
            </button>
            <Link to="/account" className="sd-btn sd-btn--ghost sd-btn--sm">
              <ArrowLeft size={15} aria-hidden="true" /> Back to account
            </Link>
          </>
        }
      />

      <MotionPage className="sd-container grid max-w-4xl gap-5 py-8 sm:py-10">
        {message && <p role="status" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-3 text-sm text-[var(--color-success)]">{message}</p>}
        {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">{error}</p>}

        <div className="sd-panel flex flex-wrap items-end gap-4">
          <label className="sd-field min-w-[12rem] flex-1">
            <span className="sd-field-label">Category</span>
            <select value={category} onChange={(event) => setCategory(event.target.value)} className="sd-select">
              {NOTIFICATION_CATEGORIES.map((option) => (
                <option key={option.value || "all"} value={option.value}>{option.label}</option>
              ))}
            </select>
          </label>
          <label className="flex min-h-11 cursor-pointer items-center gap-2 text-sm font-semibold text-[var(--color-text)]">
            <input
              type="checkbox"
              checked={onlyUnread}
              onChange={(event) => setOnlyUnread(event.target.checked)}
              className="h-4 w-4 accent-[var(--color-accent)]"
            />
            Unread only
          </label>
          <p className="ml-auto text-sm font-semibold text-[var(--color-text-secondary)]">
            <span className="text-[var(--color-text)]">{unread}</span> unread
          </p>
        </div>

        {loading ? (
          <p className="sd-panel text-sm text-[var(--color-text-secondary)]">Loading your notifications…</p>
        ) : items.length === 0 ? (
          <div className="sd-panel text-center">
            <Bell className="mx-auto text-[var(--color-text-secondary)]" size={28} aria-hidden="true" />
            <p className="sd-headline-sm mt-3">You are all caught up.</p>
            <p className="sd-body mt-1 text-[var(--color-text-secondary)]">Updates about your orders, requests, documents and reservations will appear here.</p>
          </div>
        ) : (
          <div className="grid gap-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <label className="inline-flex items-center gap-2 text-xs font-bold text-[var(--color-text-secondary)]">
                <input
                  type="checkbox"
                  checked={allSelected}
                  onChange={() => setSelected(allSelected ? [] : items.map((item) => item.id))}
                  aria-label="Select all notifications"
                  className="h-4 w-4 accent-[var(--color-accent)]"
                />
                Select all
              </label>
              <button
                type="button"
                onClick={() => void deleteSelected()}
                disabled={selected.length === 0 || busy}
                className="sd-btn sd-btn--ghost sd-btn--sm text-[var(--color-danger)] disabled:opacity-40"
              >
                <Trash2 size={14} aria-hidden="true" /> Delete selected{selected.length > 0 ? ` (${selected.length})` : ""}
              </button>
            </div>

            {items.map((item) => (
              <article
                key={item.id}
                className={`sd-card flex items-start gap-3 p-4 transition-colors sm:p-5 ${!item.read_at ? "border-l-4 border-l-[var(--color-accent)]" : ""}`}
              >
                <input
                  type="checkbox"
                  checked={selected.includes(item.id)}
                  onChange={() =>
                    setSelected((current) =>
                      current.includes(item.id) ? current.filter((value) => value !== item.id) : [...current, item.id],
                    )
                  }
                  aria-label={`Select notification ${item.title}`}
                  className="mt-1 h-4 w-4 shrink-0 accent-[var(--color-accent)]"
                />
                <button type="button" onClick={() => void openNotification(item)} className="min-w-0 flex-1 text-left">
                  <span className="flex flex-wrap items-center gap-2">
                    <span className="sd-chip sd-chip--accent px-2 py-0.5 text-[11px]">{item.category_label}</span>
                    {!item.read_at ? <span className="sd-chip px-2 py-0.5 text-[11px]">Unread</span> : null}
                  </span>
                  <span className="sd-headline-sm mt-2 block">{item.title}</span>
                  {item.body ? <span className="sd-body mt-1 block text-[var(--color-text-secondary)]">{item.body}</span> : null}
                  <span className="mt-1 block text-[11px] text-[var(--color-text-secondary)]">
                    {formatNotificationDate(item.created_at)}
                    {item.reference ? ` · ${item.reference}` : ""}
                  </span>
                </button>
                <button
                  type="button"
                  onClick={() => void remove(item)}
                  disabled={busy}
                  aria-label={`Delete notification ${item.title}`}
                  className="grid h-9 w-9 shrink-0 place-items-center rounded-lg border border-[var(--color-border)] text-[var(--color-text-secondary)] hover:text-[var(--color-danger)] disabled:opacity-40"
                >
                  <Trash2 size={16} aria-hidden="true" />
                </button>
              </article>
            ))}
          </div>
        )}

        {preferences && (
          <section className="sd-panel" aria-labelledby="preferences-heading">
            <h2 id="preferences-heading" className="sd-headline-md">How we contact you</h2>
            <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
              Updates always appear in this notification centre. You can switch off the extra e-mail and SMS copies.
            </p>
            <div className="mt-4 grid gap-2">
              {([
                ["email_enabled", "E-mail updates"],
                ["sms_enabled", "SMS updates"],
              ] as const).map(([key, label]) => (
                <label key={key} className="flex cursor-pointer items-center justify-between gap-3 rounded-[var(--radius-md)] border border-[var(--color-border)] px-4 py-3 text-sm font-semibold text-[var(--color-text)]">
                  <span>{label}</span>
                  <input
                    type="checkbox"
                    checked={preferences[key]}
                    onChange={(event) => void savePreferences({ ...preferences, [key]: event.target.checked })}
                    className="h-5 w-5 accent-[var(--color-accent)]"
                  />
                </label>
              ))}
            </div>
          </section>
        )}
      </MotionPage>
    </div>
  );
}
