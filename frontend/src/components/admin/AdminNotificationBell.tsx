import { useCallback, useEffect, useRef, useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { Bell, CheckCheck, Trash2 } from "lucide-react";
import api from "@/lib/api";
import echo from "@/lib/echo";
import { useAuth } from "@/app/providers/useAuth";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import { headerControlClass } from "./headerControlStyles";
import { announceNotificationsUpdated, formatNotificationDate, STAFF_NOTIFICATIONS_UPDATED_EVENT } from "@/lib/notifications";
import type { NotificationListResponse, NotificationRecord } from "@/types/notifications";

/**
 * Staff notification bell. The list is the recipient's own; clicking a row opens
 * that notification's detail view through SPA navigation, while the separate
 * delete control removes it without navigating.
 */
export default function AdminNotificationBell() {
  const { user } = useAuth();
  const navigate = useNavigate();
  const confirm = useConfirm();
  const containerRef = useRef<HTMLDivElement | null>(null);

  const [open, setOpen] = useState(false);
  const [items, setItems] = useState<NotificationRecord[]>([]);
  const [unread, setUnread] = useState(0);
  const [loading, setLoading] = useState(false);
  const [busyId, setBusyId] = useState<number | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const response = await api.get<{ data: NotificationListResponse }>("/admin/notifications", {
        params: { per_page: 8 },
      });
      setItems(response.data.data?.notifications ?? []);
      setUnread(response.data.data?.unread_count ?? 0);
    } catch {
      // A signed-out or expired session simply shows no badge.
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    const onFocus = () => void load();
    window.addEventListener("focus", onFocus);
    window.addEventListener(STAFF_NOTIFICATIONS_UPDATED_EVENT, onFocus);
    return () => {
      window.removeEventListener("focus", onFocus);
      window.removeEventListener(STAFF_NOTIFICATIONS_UPDATED_EVENT, onFocus);
    };
  }, [load]);

  useEffect(() => {
    if (!user?.id) return;
    const channel = echo.private(`staff.notifications.${user.id}`);
    // Also runs when the socket reconnects: events sent meanwhile are not replayed.
    channel.subscribed(() => void load());
    channel.listen(".staff.notification.created", () => void load());
    channel.listen(".staff.notification.deleted", () => void load());
    return () => {
      echo.leave(`staff.notifications.${user.id}`);
    };
  }, [user?.id, load]);

  useEffect(() => {
    if (!open) return;
    const onClick = (event: MouseEvent) => {
      if (!containerRef.current?.contains(event.target as Node)) setOpen(false);
    };
    const onKey = (event: KeyboardEvent) => {
      if (event.key === "Escape") setOpen(false);
    };
    document.addEventListener("mousedown", onClick);
    document.addEventListener("keydown", onKey);
    return () => {
      document.removeEventListener("mousedown", onClick);
      document.removeEventListener("keydown", onKey);
    };
  }, [open]);

  async function openNotification(notification: NotificationRecord) {
    setOpen(false);
    if (!notification.read_at) {
      setUnread((current) => Math.max(0, current - 1));
      setItems((current) => current.map((item) => (item.id === notification.id ? { ...item, read_at: new Date().toISOString() } : item)));
      await api.post(`/admin/notifications/${notification.id}/read`).catch(() => undefined);
      announceNotificationsUpdated("staff");
    }
    navigate(`/admin/notifications/${notification.id}`);
  }

  async function remove(notification: NotificationRecord) {
    const confirmed = await confirm({
      title: "Delete this notification?",
      message: `"${notification.title}" will be removed from your notification list. The related business record is not affected.`,
      confirmLabel: "Delete notification",
      tone: "danger",
    });
    if (!confirmed) return;

    setBusyId(notification.id);
    try {
      await api.delete(`/admin/notifications/${notification.id}`);
      setItems((current) => current.filter((item) => item.id !== notification.id));
      announceNotificationsUpdated("staff");
      await load();
    } finally {
      setBusyId(null);
    }
  }

  async function markAllRead() {
    await api.post("/admin/notifications/read-all").catch(() => undefined);
    announceNotificationsUpdated("staff");
    await load();
  }

  const label = unread > 0 ? `Notifications, ${unread} unread` : "Notifications";

  return (
    <div className="relative" ref={containerRef}>
      <button
        type="button"
        onClick={() => setOpen((current) => !current)}
        className={`${headerControlClass} relative`}
        style={{
          background: "var(--color-surface-secondary)",
          borderColor: "var(--color-border)",
          color: "var(--color-text-secondary)",
        }}
        aria-haspopup="dialog"
        aria-expanded={open}
        aria-label={label}
        title="Notifications"
      >
        <Bell className="h-4 w-4" aria-hidden="true" />
        {unread > 0 ? (
          <span
            aria-hidden="true"
            className="absolute -right-0.5 -top-0.5 inline-flex h-5 min-w-5 items-center justify-center rounded-full px-1 text-[10px] font-bold text-[var(--color-on-accent)]"
            style={{ background: "var(--color-accent)" }}
          >
            {unread > 9 ? "9+" : unread}
          </span>
        ) : null}
      </button>

      {open ? (
        <div
          role="dialog"
          aria-label="Notifications"
          className="fixed inset-x-3 top-[4.25rem] z-50 overflow-hidden rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-2xl sm:absolute sm:inset-x-auto sm:right-0 sm:top-[calc(100%+0.5rem)] sm:w-[22rem]"
        >
          <div className="flex items-center justify-between gap-2 border-b border-[var(--color-border)] px-4 py-3">
            <div>
              <p className="text-[10px] font-bold uppercase tracking-[0.16em] text-[var(--color-accent)]">Inbox</p>
              <p className="font-display text-sm font-extrabold text-[var(--color-text)]">Notifications</p>
            </div>
            <button
              type="button"
              onClick={() => void markAllRead()}
              disabled={unread === 0}
              className="inline-flex min-h-9 items-center gap-1.5 rounded-lg px-2 text-[11px] font-bold text-[var(--color-accent)] disabled:opacity-40"
            >
              <CheckCheck className="h-3.5 w-3.5" /> Mark all read
            </button>
          </div>

          <div className="max-h-[22rem] overflow-y-auto">
            {loading && items.length === 0 ? (
              <p className="px-4 py-6 text-center text-xs text-[var(--color-text-secondary)]">Loading notifications…</p>
            ) : items.length === 0 ? (
              <p className="px-4 py-6 text-center text-xs text-[var(--color-text-secondary)]">You are all caught up.</p>
            ) : (
              <ul className="divide-y divide-[var(--color-border)]">
                {items.map((notification) => (
                  <li key={notification.id} className="relative flex items-start gap-1 pr-1">
                    <button
                      type="button"
                      onClick={() => void openNotification(notification)}
                      className={`min-w-0 flex-1 px-4 py-3 text-left transition-colors hover:bg-[var(--color-surface-secondary)] ${
                        notification.read_at ? "" : "bg-[var(--accent-bg)]"
                      }`}
                    >
                      <span className="flex items-center gap-2">
                        <span className="text-[9px] font-bold uppercase tracking-[0.14em] text-[var(--color-accent)]">
                          {notification.category_label}
                        </span>
                        {!notification.read_at ? (
                          <span aria-label="Unread" className="h-1.5 w-1.5 rounded-full" style={{ background: "var(--color-accent)" }} />
                        ) : null}
                      </span>
                      <span className="mt-0.5 block truncate text-xs font-bold text-[var(--color-text)]">{notification.title}</span>
                      <span className="mt-0.5 block text-[11px] text-[var(--color-text-secondary)]">
                        {formatNotificationDate(notification.created_at)}
                      </span>
                    </button>
                    <button
                      type="button"
                      onClick={(event) => {
                        event.stopPropagation();
                        void remove(notification);
                      }}
                      disabled={busyId === notification.id}
                      aria-label={`Delete notification ${notification.title}`}
                      className="mt-3 grid h-8 w-8 shrink-0 place-items-center rounded-lg text-[var(--color-text-secondary)] hover:bg-red-500/10 hover:text-red-600 disabled:opacity-40"
                    >
                      <Trash2 className="h-3.5 w-3.5" />
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </div>

          <div className="border-t border-[var(--color-border)] px-4 py-2.5">
            <Link
              to="/admin/notifications"
              onClick={() => setOpen(false)}
              className="text-xs font-bold text-[var(--color-accent)] no-underline hover:underline"
            >
              View all notifications
            </Link>
          </div>
        </div>
      ) : null}
    </div>
  );
}
