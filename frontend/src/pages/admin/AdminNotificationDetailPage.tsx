import { useCallback, useEffect, useState } from "react";
import { Link, useNavigate, useParams } from "react-router-dom";
import { ArrowLeft, ArrowUpRight, Bell, CheckCircle2, Mail, Phone, Trash2, UserRound } from "lucide-react";
import api from "@/lib/api";
import PaymentNotificationDetails from "@/components/services/PaymentNotificationDetails";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import { ErrorBanner, LoadingState, Panel, StatusPill, buttonDanger, buttonPrimary } from "@/components/inventory/InventoryUi";
import {
  announceNotificationsUpdated,
  formatNotificationDate,
  notificationInitials,
  statusTone,
} from "@/lib/notifications";
import type { NotificationRecord } from "@/types/notifications";

function DetailRow({ label, value }: { label: string; value: string | null | undefined }) {
  return (
    <div className="min-w-0">
      <dt className="text-[10px] font-bold uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">{label}</dt>
      <dd className="mt-1 break-words text-sm font-semibold text-[var(--color-text)]">{value || "—"}</dd>
    </div>
  );
}

export default function AdminNotificationDetailPage() {
  const { notificationId = "" } = useParams();
  const navigate = useNavigate();
  const confirm = useConfirm();

  const [notification, setNotification] = useState<NotificationRecord | null>(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    setError("");
    try {
      const response = await api.get<{ data: NotificationRecord }>(`/admin/notifications/${notificationId}`);
      setNotification(response.data.data);
      // Reading the notification marks it read through the existing lifecycle.
      announceNotificationsUpdated("staff");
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
      message: `"${notification.title}" will be removed from your notification list. The related business record is not affected.`,
      confirmLabel: "Delete notification",
      tone: "danger",
    });
    if (!confirmed) return;

    setBusy(true);
    try {
      await api.delete(`/admin/notifications/${notification.id}`);
      announceNotificationsUpdated("staff");
      navigate("/admin/notifications");
    } finally {
      setBusy(false);
    }
  }

  if (error) {
    return (
      <div className="mx-auto max-w-3xl space-y-4">
        <Link to="/admin/notifications" className="inline-flex items-center gap-2 text-sm font-bold text-[var(--color-accent)] no-underline hover:underline">
          <ArrowLeft className="h-4 w-4" /> Back to notifications
        </Link>
        <ErrorBanner message={error} />
      </div>
    );
  }

  if (!notification) return <LoadingState label="Loading notification…" />;

  return (
    <div className="mx-auto max-w-3xl space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <Link to="/admin/notifications" className="inline-flex items-center gap-2 text-sm font-bold text-[var(--color-accent)] no-underline hover:underline">
          <ArrowLeft className="h-4 w-4" /> Back to notifications
        </Link>
        <button type="button" onClick={() => void remove()} disabled={busy} className={buttonDanger}>
          <Trash2 className="h-4 w-4" /> Delete notification
        </button>
      </div>

      <section
        className="overflow-hidden rounded-3xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-sm"
        aria-labelledby="notification-title"
      >
        <div className="relative px-5 py-6 sm:px-7" style={{ background: "var(--gradient-sunset-spice)" }}>
          <div className="flex flex-wrap items-center gap-2 text-white/90">
            <span className="inline-flex items-center gap-1.5 rounded-full bg-black/20 px-2.5 py-1 text-[10px] font-bold uppercase tracking-[0.16em]">
              <Bell className="h-3 w-3" /> {notification.category_label}
            </span>
            <span className="inline-flex items-center gap-1.5 rounded-full bg-black/20 px-2.5 py-1 text-[10px] font-bold uppercase tracking-[0.16em]">
              {notification.read_at ? "Read" : "Unread"}
            </span>
            {notification.status ? (
              <span className="rounded-full bg-white/90 px-2.5 py-1 text-[10px] font-bold uppercase tracking-[0.16em] text-[#3b2314]">
                {notification.status}
              </span>
            ) : null}
          </div>
          <h1 id="notification-title" className="font-display mt-3 text-xl font-extrabold leading-snug text-white sm:text-2xl">
            {notification.title}
          </h1>
          <p className="mt-1.5 text-xs font-semibold text-white/85">
            Received {formatNotificationDate(notification.created_at)}
          </p>
        </div>

        <div className="space-y-5 px-5 py-6 sm:px-7">
          <div>
            <h2 className="text-[10px] font-bold uppercase tracking-[0.16em] text-[var(--color-text-secondary)]">Description</h2>
            <p className="mt-2 whitespace-pre-line text-sm leading-relaxed text-[var(--color-text)]">
              {notification.body || "No further detail was recorded for this notification."}
            </p>
          </div>

          {notification.details && <PaymentNotificationDetails details={notification.details} />}

          {notification.action_path && notification.action_label ? (
            <div className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/60 p-4">
              <p className="text-[10px] font-bold uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">Related record</p>
              <p className="mt-1 text-sm font-bold text-[var(--color-text)]">
                {notification.subject_type ?? notification.category_label}
                {notification.reference ? ` · ${notification.reference}` : ""}
              </p>
              <Link
                to={notification.action_path}
                className={`${buttonPrimary} mt-3 inline-flex no-underline`}
              >
                {notification.action_label} <ArrowUpRight className="h-4 w-4" />
              </Link>
            </div>
          ) : (
            <div className="rounded-2xl border border-dashed border-[var(--color-border)] p-4 text-xs text-[var(--color-text-secondary)]">
              This notification does not point at a single business record.
            </div>
          )}

          <dl className="grid gap-4 sm:grid-cols-2">
            <DetailRow label="Business event" value={notification.event} />
            <DetailRow label="Record type" value={notification.subject_type} />
            <DetailRow label="Reference" value={notification.reference} />
            <DetailRow label="Current status" value={notification.status} />
            <DetailRow label="Event time" value={formatNotificationDate(notification.event_at)} />
            <DetailRow label="Received" value={formatNotificationDate(notification.created_at)} />
            <DetailRow label="Read state" value={notification.read_at ? `Read ${formatNotificationDate(notification.read_at)}` : "Unread"} />
            <DetailRow label="Category" value={notification.category_label} />
          </dl>

          {notification.customer ? (
            <div className="rounded-2xl border border-[var(--color-border)] p-4">
              <p className="text-[10px] font-bold uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">Customer</p>
              <div className="mt-3 flex items-start gap-3">
                <span
                  className="grid h-11 w-11 shrink-0 place-items-center rounded-full text-sm font-bold text-white"
                  style={{ background: "var(--gradient-sunset-spice)" }}
                  aria-hidden="true"
                >
                  {notificationInitials(notification.customer.name)}
                </span>
                <div className="min-w-0">
                  <p className="text-sm font-bold text-[var(--color-text)]">{notification.customer.name}</p>
                  <p className="mt-0.5 flex items-center gap-1.5 text-xs text-[var(--color-text-secondary)]">
                    <Phone className="h-3 w-3" /> {notification.customer.phone || "No phone on file"}
                  </p>
                  <p className="mt-0.5 flex items-center gap-1.5 text-xs text-[var(--color-text-secondary)]">
                    <Mail className="h-3 w-3" /> {notification.customer.email || "No email on file"}
                  </p>
                </div>
              </div>
              <Link
                to={`/admin/customers?customer=${notification.customer.id}`}
                className="mt-3 inline-flex items-center gap-1.5 text-xs font-bold text-[var(--color-accent)] no-underline hover:underline"
              >
                <UserRound className="h-3.5 w-3.5" /> View Customer
              </Link>
            </div>
          ) : null}

          <div className="flex items-start gap-2 rounded-xl bg-[var(--color-surface-secondary)]/60 p-3 text-[11px] text-[var(--color-text-secondary)]">
            <CheckCircle2 className="mt-0.5 h-3.5 w-3.5 shrink-0 text-[var(--color-accent)]" />
            Deleting this notification only removes it from your list. The underlying business record and its audit history are preserved.
          </div>
        </div>
      </section>

      {notification.status ? (
        <Panel>
          <div className="flex flex-wrap items-center justify-between gap-2">
            <p className="text-xs font-bold text-[var(--color-text-secondary)]">Live status of the related record</p>
            <StatusPill label={notification.status} tone={statusTone(notification.status)} />
          </div>
        </Panel>
      ) : null}
    </div>
  );
}
