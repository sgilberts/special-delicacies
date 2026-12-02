import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, BellRing, CheckCheck, ExternalLink } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import {
  NOTIFICATION_CATEGORIES as categories,
  notificationCategoryLabel,
  notificationFilterParams,
} from "@/lib/notificationFilters";

type Notification = {
  id: number;
  category: string;
  event: string;
  title: string;
  body: string | null;
  reference: string | null;
  action_path: string | null;
  read_at: string | null;
  created_at: string | null;
};

type Preferences = { email_enabled: boolean; sms_enabled: boolean; in_app_enabled: boolean };

function moment(value: string | null): string {
  if (!value) return "";
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? "" : date.toLocaleString();
}

/**
 * Phase 18 — the customer notification centre and communication history.
 *
 * Every entry is a recorded milestone from an authoritative business record.
 * Reading a notification here never changes an order, payment or document.
 */
export default function NotificationCentrePage() {
  const [items, setItems] = useState<Notification[]>([]);
  const [unread, setUnread] = useState(0);
  const [category, setCategory] = useState("");
  const [onlyUnread, setOnlyUnread] = useState(false);
  const [preferences, setPreferences] = useState<Preferences | null>(null);
  const [loading, setLoading] = useState(true);
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");

  const load = useCallback(() => {
    setLoading(true);
    customerApi
      .get<{ data: { notifications: Notification[]; unread_count: number } }>("/customer/notifications", {
        params: notificationFilterParams({ category, onlyUnread }),
      })
      .then((response) => {
        setItems(response.data.data.notifications);
        setUnread(response.data.data.unread_count);
        setError("");
      })
      .catch(() => setError("We could not load your notifications. Please sign in again."))
      .finally(() => setLoading(false));
  }, [category, onlyUnread]);

  useEffect(() => {
    document.title = "Notifications | Special Delicacies";
    load();
  }, [load]);

  useEffect(() => {
    customerApi
      .get<{ data: Preferences }>("/customer/notifications/preferences")
      .then((response) => setPreferences(response.data.data))
      .catch(() => {
        // Preferences are optional: the history above still works without them.
      });
  }, []);

  async function markRead(id: number) {
    setError("");
    try {
      await customerApi.post(`/customer/notifications/${id}/read`);
      setItems((current) =>
        current.map((item) => (item.id === id ? { ...item, read_at: new Date().toISOString() } : item)),
      );
      setUnread((current) => Math.max(0, current - 1));
      window.dispatchEvent(new CustomEvent("special-delicacies:notifications-updated"));
    } catch {
      setError("We could not update that notification. Please try again.");
    }
  }

  async function markAllRead() {
    setError("");
    try {
      await customerApi.post("/customer/notifications/read-all");
      const now = new Date().toISOString();
      setItems((current) => current.map((item) => ({ ...item, read_at: item.read_at ?? now })));
      setUnread(0);
      window.dispatchEvent(new CustomEvent("special-delicacies:notifications-updated"));
      setMessage("All notifications marked as read.");
    } catch {
      setError("We could not mark your notifications as read. Please try again.");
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

  return (
    <div>
      <PageHeader
        eyebrow="Your account"
        title="Notifications"
        subtitle="Every update about your orders, requests, documents and reservations — and how we contacted you."
        align="start"
        actions={
          <>
            <button
              type="button"
              onClick={() => void markAllRead()}
              disabled={unread === 0}
              className="sd-btn sd-btn--secondary"
            >
              <CheckCheck size={16} aria-hidden="true" /> Mark all read
            </button>
            <Link to="/account" className="sd-btn sd-btn--ghost">
              <ArrowLeft size={15} aria-hidden="true" /> Back to account
            </Link>
          </>
        }
      />

      <div className="sd-container grid max-w-4xl gap-5 py-8 sm:py-10">
        {message && <p role="status" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-3 text-sm text-[var(--color-success)]">{message}</p>}
        {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">{error}</p>}

        <div className="sd-panel flex flex-wrap items-end gap-4">
          <label className="sd-field min-w-[12rem] flex-1">
            <span className="sd-field-label">Category</span>
            <select value={category} onChange={(event) => setCategory(event.target.value)} className="sd-select">
              {categories.map((option) => (
                <option key={option.value} value={option.value}>{option.label}</option>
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
            <BellRing className="mx-auto text-[var(--color-text-secondary)]" size={28} aria-hidden="true" />
            <p className="sd-headline-sm mt-3">No notifications here yet.</p>
            <p className="sd-body mt-1 text-[var(--color-text-secondary)]">Updates about your orders, requests, documents and reservations will appear here.</p>
          </div>
        ) : (
          <ul className="grid gap-3">
            {items.map((item) => {
              const isUnread = item.read_at === null;
              return (
                <li key={item.id}>
                  <article className={`sd-card p-4 sm:p-5 ${isUnread ? "border-l-4 border-l-[var(--color-accent)]" : ""}`}>
                    <div className="flex flex-wrap items-start justify-between gap-2">
                      <div className="min-w-0">
                        <span className="sd-chip sd-chip--accent px-2 py-0.5 text-[11px]">{notificationCategoryLabel(item.category)}</span>
                        <h2 className="sd-headline-sm mt-2">{item.title}</h2>
                        {item.body && <p className="sd-body mt-1 text-[var(--color-text-secondary)]">{item.body}</p>}
                        {item.reference && <p className="mt-1 font-mono text-xs text-[var(--color-text-secondary)]">{item.reference}</p>}
                      </div>
                      <time dateTime={item.created_at ?? undefined} className="text-xs text-[var(--color-text-secondary)]">{moment(item.created_at)}</time>
                    </div>
                    <div className="mt-3 flex flex-wrap items-center gap-2">
                      {item.action_path && (
                        <Link to={item.action_path} className="sd-btn sd-btn--primary sd-btn--sm">
                          View details <ExternalLink size={14} aria-hidden="true" />
                        </Link>
                      )}
                      {isUnread ? (
                        <button type="button" onClick={() => void markRead(item.id)} className="sd-btn sd-btn--secondary sd-btn--sm">
                          Mark as read
                        </button>
                      ) : (
                        <span className="text-xs text-[var(--color-text-secondary)]">Read</span>
                      )}
                    </div>
                  </article>
                </li>
              );
            })}
          </ul>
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
      </div>
    </div>
  );
}
