import { useCallback, useEffect, useMemo, useState } from "react";
import { useNavigate } from "react-router-dom";
import { Bell, CheckCheck, ChevronLeft, ChevronRight, Trash2 } from "lucide-react";
import api from "@/lib/api";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import { EmptyState, PageHeader, Panel, StatusPill, buttonDanger, buttonSecondary } from "@/components/inventory/InventoryUi";
import {
  announceNotificationsUpdated,
  formatNotificationDate,
  STAFF_NOTIFICATIONS_UPDATED_EVENT,
  statusTone,
} from "@/lib/notifications";
import type { NotificationListResponse, NotificationRecord } from "@/types/notifications";

const CATEGORY_FILTERS = [
  { key: "", label: "All" },
  { key: "order", label: "Orders" },
  { key: "reservation", label: "Reservations" },
  { key: "catering", label: "Catering" },
  { key: "corporate", label: "Corporate" },
  { key: "document", label: "Documents" },
  { key: "payment", label: "Payments" },
  { key: "refund", label: "Refunds" },
  { key: "customer", label: "Customers" },
  { key: "organisation", label: "Organisations" },
  { key: "support", label: "Support" },
];

export default function AdminNotificationsPage() {
  const navigate = useNavigate();
  const confirm = useConfirm();

  const [data, setData] = useState<NotificationListResponse | null>(null);
  const [category, setCategory] = useState("");
  const [unreadOnly, setUnreadOnly] = useState(false);
  const [page, setPage] = useState(1);
  const [selected, setSelected] = useState<number[]>([]);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const response = await api.get<{ data: NotificationListResponse }>("/admin/notifications", {
        params: {
          per_page: 20,
          page,
          ...(category ? { category } : {}),
          ...(unreadOnly ? { unread: 1 } : {}),
        },
      });
      setData(response.data.data);
      setSelected([]);
    } finally {
      setLoading(false);
    }
  }, [category, page, unreadOnly]);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    const refresh = () => void load();
    window.addEventListener(STAFF_NOTIFICATIONS_UPDATED_EVENT, refresh);
    return () => window.removeEventListener(STAFF_NOTIFICATIONS_UPDATED_EVENT, refresh);
  }, [load]);

  const items = data?.notifications ?? [];
  const allSelected = items.length > 0 && selected.length === items.length;

  const categoryLabel = useMemo(
    () => CATEGORY_FILTERS.find((entry) => entry.key === category)?.label ?? "All",
    [category],
  );

  function toggle(id: number) {
    setSelected((current) => (current.includes(id) ? current.filter((value) => value !== id) : [...current, id]));
  }

  async function openNotification(notification: NotificationRecord) {
    if (!notification.read_at) {
      await api.post(`/admin/notifications/${notification.id}/read`).catch(() => undefined);
    }
    navigate(`/admin/notifications/${notification.id}`);
  }

  async function deleteOne(notification: NotificationRecord) {
    const confirmed = await confirm({
      title: "Delete this notification?",
      message: `"${notification.title}" will be removed from your notification list. The related business record is not affected.`,
      confirmLabel: "Delete notification",
      tone: "danger",
    });
    if (!confirmed) return;

    setBusy(true);
    try {
      await api.delete(`/admin/notifications/${notification.id}`);
      announceNotificationsUpdated("staff");
      await load();
    } finally {
      setBusy(false);
    }
  }

  async function deleteSelected() {
    if (selected.length === 0) return;
    const confirmed = await confirm({
      title: `Delete ${selected.length} notification${selected.length === 1 ? "" : "s"}?`,
      message: "The selected notifications will be removed from your list. The business records they describe are never deleted.",
      confirmLabel: "Delete selected",
      tone: "danger",
    });
    if (!confirmed) return;

    setBusy(true);
    try {
      await api.post("/admin/notifications/bulk-delete", { notification_ids: selected });
      announceNotificationsUpdated("staff");
      await load();
    } finally {
      setBusy(false);
    }
  }

  async function deleteCategory() {
    if (!category) return;
    const confirmed = await confirm({
      title: `Delete all ${categoryLabel.toLowerCase()} notifications?`,
      message: `Every ${categoryLabel.toLowerCase()} notification in your list will be removed. The orders, documents and payments themselves stay exactly as they are.`,
      confirmLabel: "Delete category",
      tone: "danger",
    });
    if (!confirmed) return;

    setBusy(true);
    try {
      await api.post("/admin/notifications/bulk-delete", { delete_all: true, category });
      announceNotificationsUpdated("staff");
      await load();
    } finally {
      setBusy(false);
    }
  }

  async function markAllRead() {
    await api.post("/admin/notifications/read-all").catch(() => undefined);
    announceNotificationsUpdated("staff");
    await load();
  }

  return (
    <div className="space-y-6">
      <PageHeader
        title="Notifications"
        subtitle="Every business event addressed to you, with a direct link to the record it describes."
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <button type="button" onClick={() => void markAllRead()} className={buttonSecondary}>
              <CheckCheck className="h-4 w-4" /> Mark all read
            </button>
            {category ? (
              <button type="button" onClick={() => void deleteCategory()} disabled={busy} className={buttonDanger}>
                <Trash2 className="h-4 w-4" /> Delete all {categoryLabel.toLowerCase()}
              </button>
            ) : null}
          </div>
        }
      />

      <Panel>
        <div className="-mx-1 flex gap-2 overflow-x-auto no-scrollbar px-1 pb-1 sm:flex-wrap">
          {CATEGORY_FILTERS.map((filter) => (
            <button
              key={filter.key || "all"}
              type="button"
              onClick={() => {
                setCategory(filter.key);
                setPage(1);
              }}
              className={`shrink-0 rounded-full border px-3.5 py-2 text-[11px] font-bold uppercase tracking-wider transition-all ${
                category === filter.key
                  ? "border-[var(--color-accent)] bg-[var(--color-accent)] text-[var(--color-on-accent)]"
                  : "border-[var(--color-border)] bg-[var(--color-surface)] text-[var(--color-text-secondary)] hover:border-[var(--color-accent)]"
              }`}
            >
              {filter.label}
            </button>
          ))}
          <button
            type="button"
            onClick={() => {
              setUnreadOnly((current) => !current);
              setPage(1);
            }}
            aria-pressed={unreadOnly}
            className={`shrink-0 rounded-full border px-3.5 py-2 text-[11px] font-bold uppercase tracking-wider transition-all ${
              unreadOnly
                ? "border-[var(--color-accent)] bg-[var(--accent-bg)] text-[var(--color-accent)]"
                : "border-[var(--color-border)] bg-[var(--color-surface)] text-[var(--color-text-secondary)]"
            }`}
          >
            Unread only
          </button>
        </div>
      </Panel>

      <Panel>
        <div className="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--color-border)] pb-3">
          <label className="inline-flex items-center gap-2 text-xs font-bold text-[var(--color-text-secondary)]">
            <input
              type="checkbox"
              checked={allSelected}
              onChange={() => setSelected(allSelected ? [] : items.map((item) => item.id))}
              aria-label="Select all notifications on this page"
              className="h-4 w-4 accent-[var(--color-accent)]"
            />
            Select all on this page
          </label>
          <div className="flex items-center gap-2">
            <span className="text-xs text-[var(--color-text-secondary)]">
              {selected.length > 0 ? `${selected.length} selected` : `${data?.unread_count ?? 0} unread`}
            </span>
            <button
              type="button"
              onClick={() => void deleteSelected()}
              disabled={selected.length === 0 || busy}
              className={buttonDanger}
            >
              <Trash2 className="h-4 w-4" /> Delete selected
            </button>
          </div>
        </div>

        {loading && items.length === 0 ? (
          <p className="py-10 text-center text-sm text-[var(--color-text-secondary)]">Loading notifications…</p>
        ) : items.length === 0 ? (
          <div className="py-10">
            <EmptyState message="No notifications here yet." />
          </div>
        ) : (
          <ul className="divide-y divide-[var(--color-border)]">
            {items.map((notification) => (
              <li key={notification.id} className="flex items-start gap-3 py-3.5">
                <input
                  type="checkbox"
                  checked={selected.includes(notification.id)}
                  onChange={() => toggle(notification.id)}
                  aria-label={`Select notification ${notification.title}`}
                  className="mt-1 h-4 w-4 shrink-0 accent-[var(--color-accent)]"
                />
                <div className="min-w-0 flex-1">
                  <button
                    type="button"
                    onClick={() => void openNotification(notification)}
                    className="block w-full text-left"
                  >
                    <span className="flex flex-wrap items-center gap-2">
                      <span className="text-[9px] font-bold uppercase tracking-[0.14em] text-[var(--color-accent)]">
                        {notification.category_label}
                      </span>
                      {!notification.read_at ? (
                        <span className="rounded-full px-2 py-0.5 text-[9px] font-bold uppercase tracking-wider" style={{ background: "var(--accent-bg)", color: "var(--color-accent)" }}>
                          Unread
                        </span>
                      ) : null}
                      {notification.status ? (
                        <StatusPill label={notification.status} tone={statusTone(notification.status)} />
                      ) : null}
                    </span>
                    <span className="mt-1 block text-sm font-bold text-[var(--color-text)]">{notification.title}</span>
                    {notification.body ? (
                      <span className="mt-0.5 block line-clamp-2 text-xs text-[var(--color-text-secondary)]">{notification.body}</span>
                    ) : null}
                    <span className="mt-1 block text-[11px] text-[var(--color-text-secondary)]">
                      {formatNotificationDate(notification.created_at)}
                      {notification.reference ? ` · ${notification.reference}` : ""}
                    </span>
                  </button>
                </div>
                <button
                  type="button"
                  onClick={() => void deleteOne(notification)}
                  disabled={busy}
                  aria-label={`Delete notification ${notification.title}`}
                  className="grid h-9 w-9 shrink-0 place-items-center rounded-lg border border-[var(--color-border)] text-[var(--color-text-secondary)] hover:bg-red-500/10 hover:text-red-600 disabled:opacity-40"
                >
                  <Trash2 className="h-4 w-4" />
                </button>
              </li>
            ))}
          </ul>
        )}

        {data?.meta && data.meta.last_page > 1 ? (
          <div className="flex items-center justify-between border-t border-[var(--color-border)] pt-3">
            <button
              type="button"
              onClick={() => setPage((current) => Math.max(1, current - 1))}
              disabled={data.meta.current_page <= 1}
              className={buttonSecondary}
            >
              <ChevronLeft className="h-4 w-4" /> Previous
            </button>
            <span className="text-xs text-[var(--color-text-secondary)]">
              Page {data.meta.current_page} of {data.meta.last_page}
            </span>
            <button
              type="button"
              onClick={() => setPage((current) => Math.min(data.meta!.last_page, current + 1))}
              disabled={data.meta.current_page >= data.meta.last_page}
              className={buttonSecondary}
            >
              Next <ChevronRight className="h-4 w-4" />
            </button>
          </div>
        ) : null}
      </Panel>

      <p className="flex items-center gap-2 text-[11px] text-[var(--color-text-secondary)]">
        <Bell className="h-3.5 w-3.5" /> Deleting a notification never deletes or changes the order, document or payment it refers to.
      </p>
    </div>
  );
}
