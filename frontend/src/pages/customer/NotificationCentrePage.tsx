import { useCallback, useEffect, useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { ArrowLeft, Bell, CheckCheck, Trash2 } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { getCustomerEcho } from "@/lib/customerEcho";
import { useCustomerAccount } from "@/app/providers/useCustomerAccount";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import {
  announceNotificationsUpdated,
  formatNotificationDate,
  NOTIFICATIONS_UPDATED_EVENT,
} from "@/lib/notifications";
import type { NotificationListResponse, NotificationRecord } from "@/types/notifications";

const CATEGORY_FILTERS = [
  { key: "", label: "All" },
  { key: "order", label: "Orders" },
  { key: "reservation", label: "Reservations" },
  { key: "catering", label: "Catering" },
  { key: "document", label: "Documents" },
  { key: "payment", label: "Payments" },
];

export default function NotificationCentrePage() {
  const navigate = useNavigate();
  const confirm = useConfirm();
  const account = useCustomerAccount();

  const [items, setItems] = useState<NotificationRecord[]>([]);
  const [unread, setUnread] = useState(0);
  const [category, setCategory] = useState("");
  const [selected, setSelected] = useState<number[]>([]);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [customerId, setCustomerId] = useState<number | null>(account.customerId);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const response = await customerApi.get<{ data: NotificationListResponse }>("/customer/notifications", {
        params: { per_page: 50, ...(category ? { category } : {}) },
      });
      setItems(response.data.data?.notifications ?? []);
      setUnread(response.data.data?.unread_count ?? 0);
      setSelected([]);
    } finally {
      setLoading(false);
    }
  }, [category]);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    const refresh = () => void load();
    window.addEventListener(NOTIFICATIONS_UPDATED_EVENT, refresh);
    return () => window.removeEventListener(NOTIFICATIONS_UPDATED_EVENT, refresh);
  }, [load]);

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

  const allSelected = items.length > 0 && selected.length === items.length;

  return (
    <div className="mx-auto max-w-4xl space-y-5 px-4 py-8 md:py-10">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <Link to="/account" className="inline-flex items-center gap-2 text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
            <ArrowLeft className="h-4 w-4" /> Back to account
          </Link>
          <h1 className="font-display mt-2 text-2xl sm:text-3xl font-extrabold text-[var(--color-text)]">Notifications</h1>
          <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
            {unread > 0 ? `${unread} unread` : "You are all caught up."}
          </p>
        </div>
        <button type="button" onClick={() => void markAllRead()} className="btn-ghost">
          <CheckCheck className="h-4 w-4" /> Mark all as read
        </button>
      </div>

      <div className="-mx-1 flex gap-2 overflow-x-auto no-scrollbar px-1 pb-1">
        {CATEGORY_FILTERS.map((filter) => (
          <button
            key={filter.key || "all"}
            type="button"
            onClick={() => setCategory(filter.key)}
            className={`shrink-0 rounded-full border px-3.5 py-2 text-[11px] font-bold uppercase tracking-wider transition-all ${
              category === filter.key
                ? "border-[var(--color-accent)] bg-[var(--color-accent)] text-[var(--color-on-accent)]"
                : "border-[var(--color-border)] bg-[var(--color-surface)] text-[var(--color-text-secondary)]"
            }`}
          >
            {filter.label}
          </button>
        ))}
      </div>

      {loading ? (
        <p className="text-sm text-[var(--color-text-secondary)]">Loading notifications…</p>
      ) : items.length === 0 ? (
        <div className="pub-card p-10 text-center">
          <Bell className="mx-auto h-9 w-9 text-[var(--color-accent)]" />
          <p className="mt-2 text-sm text-[var(--color-text-secondary)]">You are all caught up.</p>
        </div>
      ) : (
        <div className="space-y-3">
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
              className="inline-flex min-h-9 items-center gap-1.5 rounded-lg border px-3 text-xs font-bold text-[var(--color-danger)] disabled:opacity-40"
              style={{ borderColor: "var(--color-border)" }}
            >
              <Trash2 className="h-3.5 w-3.5" /> Delete selected{selected.length > 0 ? ` (${selected.length})` : ""}
            </button>
          </div>

          {items.map((item) => (
            <div
              key={item.id}
              className={`pub-card p-4 transition-colors ${!item.read_at ? "border-[var(--color-accent)] bg-[var(--accent-bg)]" : ""}`}
            >
              <div className="flex items-start gap-3">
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
                    <span className="text-[9px] font-bold uppercase tracking-[0.14em] text-[var(--color-accent)]">
                      {item.category_label}
                    </span>
                    {!item.read_at ? (
                      <span className="rounded-full px-2 py-0.5 text-[9px] font-bold uppercase tracking-wider" style={{ background: "var(--accent-bg)", color: "var(--color-accent)" }}>
                        Unread
                      </span>
                    ) : null}
                  </span>
                  <span className="mt-1 block font-display text-sm font-bold text-[var(--color-text)]">{item.title}</span>
                  {item.body ? (
                    <span className="mt-1 block line-clamp-2 text-xs leading-relaxed text-[var(--color-text-secondary)]">{item.body}</span>
                  ) : null}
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
                  className="grid h-9 w-9 shrink-0 place-items-center rounded-lg border text-[var(--color-text-secondary)] hover:bg-red-500/10 hover:text-red-600 disabled:opacity-40"
                  style={{ borderColor: "var(--color-border)" }}
                >
                  <Trash2 className="h-4 w-4" />
                </button>
              </div>
            </div>
          ))}
        </div>
      )}
    </div>
  );
}
