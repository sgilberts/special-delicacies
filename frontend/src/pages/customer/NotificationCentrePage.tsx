import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { BellRing, CheckCheck } from "lucide-react";
import customerApi from "@/lib/customerApi";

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

const categories = [
  { value: "", label: "All categories" },
  { value: "order", label: "Orders" },
  { value: "catering", label: "Catering" },
  { value: "corporate", label: "Corporate meals" },
  { value: "school", label: "School meals" },
  { value: "reservation", label: "Reservations" },
  { value: "document", label: "Documents & payments" },
];

const categoryLabels: Record<string, string> = {
  order: "Order",
  catering: "Catering",
  corporate: "Corporate",
  school: "School",
  reservation: "Reservation",
  document: "Document",
  payment: "Payment",
  production: "Production",
};

function moment(value: string | null): string {
  if (!value) return "";
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? "" : date.toLocaleString();
}

const field = "min-h-11 w-full rounded-xl border bg-[var(--color-surface)] px-3 text-sm text-[var(--color-text)] outline-none focus:border-[var(--color-accent)]";
const border = { borderColor: "var(--color-border)" } as const;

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
        // The API validates `unread` as a boolean flag, so send 1 rather than "true".
        params: { category: category || undefined, unread: onlyUnread ? 1 : undefined },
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
    <div className="mx-auto max-w-4xl px-4 py-8 sm:px-6">
      <header className="mb-5 flex flex-wrap items-start justify-between gap-3">
        <div>
          <p className="text-xs font-bold uppercase tracking-[0.2em] text-[var(--color-accent)]">Your account</p>
          <h1 className="mt-1 text-2xl font-bold">Notifications</h1>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
            Every update about your orders, requests, documents and reservations — and how we contacted you.
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          <Link
            to="/account"
            className="inline-flex min-h-11 items-center rounded-xl border px-4 text-sm font-semibold no-underline"
            style={{ ...border, color: "var(--color-text)" }}
          >
            Back to account
          </Link>
          <button
            type="button"
            onClick={() => void markAllRead()}
            disabled={unread === 0}
            className="inline-flex min-h-11 items-center gap-2 rounded-xl border px-4 text-sm font-semibold disabled:opacity-50"
            style={border}
          >
            <CheckCheck size={16} /> Mark all read
          </button>
        </div>
      </header>

      {message && (
        <p role="status" className="mb-4 rounded-xl bg-[var(--color-success)]/10 p-3 text-sm">
          {message}
        </p>
      )}
      {error && (
        <p role="alert" className="mb-4 rounded-xl bg-[var(--color-danger)]/10 p-3 text-sm text-[var(--color-danger)]">
          {error}
        </p>
      )}

      <div className="mb-4 flex flex-wrap items-end gap-3 rounded-2xl border bg-[var(--color-surface)] p-4" style={border}>
        <label className="text-sm font-semibold">
          Category
          <select
            value={category}
            onChange={(event) => setCategory(event.target.value)}
            className={`${field} mt-1`}
            style={border}
          >
            {categories.map((option) => (
              <option key={option.value} value={option.value}>
                {option.label}
              </option>
            ))}
          </select>
        </label>
        <label className="inline-flex min-h-11 items-center gap-2 text-sm font-semibold">
          <input
            type="checkbox"
            checked={onlyUnread}
            onChange={(event) => setOnlyUnread(event.target.checked)}
            className="h-4 w-4 accent-[var(--color-accent)]"
          />
          Unread only
        </label>
        <p className="ml-auto text-sm font-semibold" style={{ color: "var(--color-text-secondary)" }}>
          {unread} unread
        </p>
      </div>

      {loading ? (
        <p className="rounded-2xl border p-6 text-sm" style={{ ...border, color: "var(--color-text-secondary)" }}>
          Loading your notifications…
        </p>
      ) : items.length === 0 ? (
        <div className="rounded-2xl border p-8 text-center" style={border}>
          <BellRing className="mx-auto" size={28} aria-hidden="true" />
          <p className="mt-3 font-semibold">No notifications here yet.</p>
          <p className="mt-1 text-sm" style={{ color: "var(--color-text-secondary)" }}>
            Updates about your orders, requests, documents and reservations will appear here.
          </p>
        </div>
      ) : (
        <ul className="space-y-3">
          {items.map((item) => {
            const isUnread = item.read_at === null;
            return (
              <li key={item.id}>
                <article
                  className="rounded-2xl border bg-[var(--color-surface)] p-4"
                  style={{ ...border, borderLeftWidth: isUnread ? 4 : 1, borderLeftColor: isUnread ? "var(--color-accent)" : "var(--color-border)" }}
                >
                  <div className="flex flex-wrap items-start justify-between gap-2">
                    <div className="min-w-0">
                      <span className="rounded-full bg-[var(--color-accent)]/10 px-2 py-0.5 text-[11px] font-bold uppercase tracking-wide text-[var(--color-accent)]">
                        {categoryLabels[item.category] ?? item.category}
                      </span>
                      <h2 className="mt-1.5 font-bold">{item.title}</h2>
                      {item.body && <p className="mt-1 text-sm" style={{ color: "var(--color-text-secondary)" }}>{item.body}</p>}
                      {item.reference && (
                        <p className="mt-1 font-mono text-xs" style={{ color: "var(--color-text-secondary)" }}>
                          {item.reference}
                        </p>
                      )}
                    </div>
                    <time dateTime={item.created_at ?? undefined} className="text-xs" style={{ color: "var(--color-text-secondary)" }}>
                      {moment(item.created_at)}
                    </time>
                  </div>
                  <div className="mt-3 flex flex-wrap items-center gap-2">
                    {item.action_path && (
                      <Link
                        to={item.action_path}
                        className="inline-flex min-h-9 items-center rounded-lg bg-[var(--color-accent)] px-3 text-sm font-bold text-white no-underline"
                      >
                        View details
                      </Link>
                    )}
                    {isUnread && (
                      <button
                        type="button"
                        onClick={() => void markRead(item.id)}
                        className="min-h-9 rounded-lg border px-3 text-sm font-semibold"
                        style={border}
                      >
                        Mark as read
                      </button>
                    )}
                    {!isUnread && <span className="text-xs" style={{ color: "var(--color-text-secondary)" }}>Read</span>}
                  </div>
                </article>
              </li>
            );
          })}
        </ul>
      )}

      {preferences && (
        <section className="mt-8 rounded-2xl border bg-[var(--color-surface)] p-5" style={border} aria-labelledby="preferences-heading">
          <h2 id="preferences-heading" className="text-lg font-bold">
            How we contact you
          </h2>
          <p className="mt-1 text-sm" style={{ color: "var(--color-text-secondary)" }}>
            Updates always appear in this notification centre. You can switch off the extra e-mail and SMS copies.
          </p>
          <div className="mt-4 space-y-3">
            <label className="flex items-center justify-between gap-3 text-sm font-semibold">
              <span>E-mail updates</span>
              <input
                type="checkbox"
                checked={preferences.email_enabled}
                onChange={(event) => void savePreferences({ ...preferences, email_enabled: event.target.checked })}
                className="h-5 w-5 accent-[var(--color-accent)]"
              />
            </label>
            <label className="flex items-center justify-between gap-3 text-sm font-semibold">
              <span>SMS updates</span>
              <input
                type="checkbox"
                checked={preferences.sms_enabled}
                onChange={(event) => void savePreferences({ ...preferences, sms_enabled: event.target.checked })}
                className="h-5 w-5 accent-[var(--color-accent)]"
              />
            </label>
          </div>
        </section>
      )}
    </div>
  );
}
