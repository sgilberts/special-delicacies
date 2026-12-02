import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, Bell, CheckCheck } from "lucide-react";
import customerApi from "@/lib/customerApi";

type NotificationItem = {
  id: number;
  title: string;
  body: string;
  category: string;
  read_at: string | null;
  created_at: string;
};

export default function NotificationCentrePage() {
  const [items, setItems] = useState<NotificationItem[]>([]);
  const [loading, setLoading] = useState(true);

  const load = async () => {
    setLoading(true);
    try {
      const res = await customerApi.get<{ data: { items: NotificationItem[] } }>("/customer/notifications");
      setItems(res.data.data?.items || []);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    void load();
  }, []);

  const markAllRead = async () => {
    await customerApi.post("/customer/notifications/read-all");
    window.dispatchEvent(new Event("special-delicacies:notifications-updated"));
    await load();
  };

  return (
    <div className="mx-auto max-w-4xl space-y-6 px-4 py-8 md:py-10">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <Link to="/account" className="inline-flex items-center gap-2 text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
            <ArrowLeft className="h-4 w-4" /> Back to account
          </Link>
          <h1 className="font-display mt-2 text-2xl sm:text-3xl font-extrabold text-[var(--color-text)]">Notifications</h1>
        </div>
        <button type="button" onClick={() => void markAllRead()} className="btn-ghost">
          <CheckCheck className="h-4 w-4" /> Mark all as read
        </button>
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
          {items.map((item) => (
            <div
              key={item.id}
              className={`pub-card p-5 transition-colors ${!item.read_at ? "border-[var(--color-accent)] bg-[var(--accent-bg)]" : ""}`}
            >
              <div className="flex items-start justify-between gap-2">
                <p className="font-display font-bold text-[var(--color-text)]">{item.title}</p>
                <span className="text-xs text-[var(--color-text-secondary)] shrink-0">
                  {new Date(item.created_at).toLocaleString()}
                </span>
              </div>
              <p className="mt-1.5 text-sm leading-relaxed text-[var(--color-text-secondary)]">{item.body}</p>
            </div>
          ))}
        </div>
      )}
    </div>
  );
}
