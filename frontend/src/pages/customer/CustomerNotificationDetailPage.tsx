import { useCallback, useEffect, useState } from "react";
import { Link, useNavigate, useParams } from "react-router-dom";
import { ArrowLeft, ArrowUpRight, Bell, CheckCircle2, Trash2 } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import { MotionPage } from "@/components/ui/MotionPrimitives";
import { announceNotificationsUpdated, formatNotificationDate, statusTone } from "@/lib/notifications";
import type { NotificationRecord } from "@/types/notifications";

export default function CustomerNotificationDetailPage() {
  const { notificationId = "" } = useParams();
  const navigate = useNavigate();
  const confirm = useConfirm();

  const [notification, setNotification] = useState<NotificationRecord | null>(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    setError("");
    try {
      const response = await customerApi.get<{ data: NotificationRecord }>(`/customer/notifications/${notificationId}`);
      setNotification(response.data.data);
      announceNotificationsUpdated("customer");
    } catch {
      setError("This notification is not available for your account.");
      setNotification(null);
    }
  }, [notificationId]);

  useEffect(() => {
    void load();
  }, [load]);

  async function remove() {
    if (!notification) return;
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
      navigate("/account/notifications");
    } finally {
      setBusy(false);
    }
  }

  if (error) {
    return (
      <main className="mx-auto max-w-3xl space-y-4 px-4 py-8">
        <Link to="/account/notifications" className="inline-flex items-center gap-2 text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
          <ArrowLeft className="h-4 w-4" /> Back to notifications
        </Link>
        <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>
      </main>
    );
  }

  if (!notification) {
    return (
      <main className="mx-auto max-w-3xl px-4 py-10">
        <p className="text-sm text-[var(--color-text-secondary)]">Loading notification…</p>
      </main>
    );
  }

  return (
    <MotionPage>
      <main className="mx-auto max-w-3xl space-y-5 px-4 py-8 md:py-10">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <Link to="/account/notifications" className="inline-flex items-center gap-2 text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
          <ArrowLeft className="h-4 w-4" /> Back to notifications
        </Link>
        <button
          type="button"
          onClick={() => void remove()}
          disabled={busy}
          className="inline-flex min-h-10 items-center gap-2 rounded-xl border px-3 text-sm font-bold text-[var(--color-danger)] disabled:opacity-50"
          style={{ borderColor: "var(--color-border)" }}
        >
          <Trash2 className="h-4 w-4" /> Delete
        </button>
      </div>

      <section className="pub-card overflow-hidden" aria-labelledby="customer-notification-title">
        <div className="px-5 py-6" style={{ background: "var(--gradient-sunset-spice)" }}>
          <div className="flex flex-wrap items-center gap-2 text-white/90">
            <span className="inline-flex items-center gap-1.5 rounded-full bg-black/20 px-2.5 py-1 text-[10px] font-bold uppercase tracking-[0.16em]">
              <Bell className="h-3 w-3" /> {notification.category_label}
            </span>
            <span className="rounded-full bg-black/20 px-2.5 py-1 text-[10px] font-bold uppercase tracking-[0.16em]">
              {notification.read_at ? "Read" : "Unread"}
            </span>
            {notification.status ? (
              <span className="rounded-full bg-white/90 px-2.5 py-1 text-[10px] font-bold uppercase tracking-[0.16em] text-[#3b2314]">
                {notification.status}
              </span>
            ) : null}
          </div>
          <h1 id="customer-notification-title" className="font-display mt-3 text-xl font-extrabold leading-snug text-white sm:text-2xl">
            {notification.title}
          </h1>
          <p className="mt-1.5 text-xs font-semibold text-white/85">Received {formatNotificationDate(notification.created_at)}</p>
        </div>

        <div className="space-y-5 px-5 py-6">
          <div>
            <h2 className="text-[10px] font-bold uppercase tracking-[0.16em] text-[var(--color-text-secondary)]">Details</h2>
            <p className="mt-2 whitespace-pre-line text-sm leading-relaxed text-[var(--color-text)]">
              {notification.body || "No further detail was recorded for this notification."}
            </p>
          </div>

          {notification.action_path && notification.action_label ? (
            <Link
              to={notification.action_path}
              className="btn-primary inline-flex items-center gap-2 no-underline"
            >
              {notification.action_label} <ArrowUpRight className="h-4 w-4" />
            </Link>
          ) : null}

          <dl className="grid gap-4 sm:grid-cols-2">
            <div>
              <dt className="text-[10px] font-bold uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">Reference</dt>
              <dd className="mt-1 text-sm font-semibold text-[var(--color-text)]">{notification.reference || "—"}</dd>
            </div>
            <div>
              <dt className="text-[10px] font-bold uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">Status</dt>
              <dd className="mt-1 text-sm font-semibold text-[var(--color-text)]">{notification.status || "—"}</dd>
            </div>
            <div>
              <dt className="text-[10px] font-bold uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">Event time</dt>
              <dd className="mt-1 text-sm font-semibold text-[var(--color-text)]">{formatNotificationDate(notification.event_at)}</dd>
            </div>
            <div>
              <dt className="text-[10px] font-bold uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">Received</dt>
              <dd className="mt-1 text-sm font-semibold text-[var(--color-text)]">{formatNotificationDate(notification.created_at)}</dd>
            </div>
          </dl>

          <p className="flex items-start gap-2 rounded-xl bg-[var(--color-surface-secondary)] p-3 text-[11px] text-[var(--color-text-secondary)]">
            <CheckCircle2 className="mt-0.5 h-3.5 w-3.5 shrink-0 text-[var(--color-accent)]" />
            Deleting this notification only removes it from your list. Your order, invoice, receipt or booking stays exactly as it is.
          </p>
        </div>
      </section>

      {notification.status ? (
        <p className="text-xs font-bold text-[var(--color-text-secondary)]">
          Current status: <span className="text-[var(--color-text)]">{notification.status}</span>
          <span className={`ml-2 inline-flex rounded-full px-2 py-0.5 text-[10px] font-bold uppercase ${
            statusTone(notification.status) === "success"
              ? "bg-emerald-500/10 text-emerald-600"
              : statusTone(notification.status) === "danger"
                ? "bg-red-500/10 text-red-600"
                : "bg-amber-500/10 text-amber-600"
          }`}>
            {statusTone(notification.status)}
          </span>
        </p>
      ) : null}
      </main>
    </MotionPage>
  );
}
