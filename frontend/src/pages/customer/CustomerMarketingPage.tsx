import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { Loader2, Mail } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { formatCrmDateTime } from "@/lib/crm";

interface ConsentSummary {
  channels: Record<string, { consented: boolean; state: string | null; source: string | null; recorded_at: string | null; channel_available: boolean }>;
  transactional_preferences_are_separate: boolean;
  statement: string;
}

/**
 * Phase 20 — the customer's own marketing consent (M1).
 *
 * Deliberately separate from the notification centre: turning marketing off
 * never stops order, delivery or receipt messages.
 */
export default function CustomerMarketingPage() {
  const [data, setData] = useState<ConsentSummary | null>(null);
  const [state, setState] = useState<"loading" | "ready" | "error">("loading");
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    document.title = "Marketing preferences | Special Delicacies";
    customerApi.get<{ data: ConsentSummary }>("/customer/marketing-consent")
      .then((response) => { setData(response.data.data); setState("ready"); })
      .catch(() => setState("error"));
  }, []);

  const toggle = async (channel: string, next: boolean) => {
    setBusy(true);
    setError("");
    setMessage("");
    try {
      const response = await customerApi.patch<{ data: ConsentSummary }>("/customer/marketing-consent", { [channel]: next });
      setData(response.data.data);
      setMessage(next ? "Marketing consent granted." : "Marketing consent withdrawn.");
    } catch {
      setError("Your marketing preference could not be saved.");
    } finally {
      setBusy(false);
    }
  };

  if (state === "loading") {
    return (
      <div className="mx-auto max-w-3xl px-4 py-10" role="status">
        <p className="flex items-center gap-2 text-sm text-[var(--color-text-secondary)]"><Loader2 size={18} className="animate-spin" /> Loading your preferences…</p>
      </div>
    );
  }

  if (state === "error" || !data) {
    return (
      <div className="mx-auto max-w-3xl px-4 py-10">
        <p role="alert" className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-200">
          We could not load your marketing preferences. Please sign in again and retry.
        </p>
      </div>
    );
  }

  return (
    <div className="mx-auto max-w-3xl space-y-5 px-4 py-8 sm:px-6">
      <header>
        <h1 className="flex items-center gap-2 text-2xl font-bold text-[var(--color-text)]">
          <Mail size={22} className="text-[var(--brand-copper)]" /> Marketing preferences
        </h1>
        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">{data.statement}</p>
      </header>

      <section className="space-y-3 rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5">
        {Object.entries(data.channels).map(([channel, entry]) => (
          <div key={channel} className="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--color-border)] pb-3 last:border-0 last:pb-0">
            <div>
              <p className="font-semibold capitalize text-[var(--color-text)]">{channel} marketing</p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {entry.consented ? "You have agreed to receive marketing." : "You have not agreed to receive marketing."}
                {entry.recorded_at ? ` Recorded ${formatCrmDateTime(entry.recorded_at)}.` : ""}
                {!entry.channel_available ? " This channel is not verified on your account, so nothing can be sent." : ""}
              </p>
            </div>
            <button
              type="button"
              disabled={busy}
              aria-pressed={entry.consented}
              onClick={() => void toggle(channel, !entry.consented)}
              className={`rounded-xl px-4 py-2 text-sm font-semibold disabled:opacity-40 ${entry.consented ? "border border-[var(--color-border)] text-[var(--color-text)]" : "btn-accent"}`}
            >
              {entry.consented ? "Withdraw consent" : "Agree to marketing"}
            </button>
          </div>
        ))}

        {message && <p role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200">{message}</p>}
        {error && <p role="alert" className="rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-200">{error}</p>}
      </section>

      <p className="text-xs text-[var(--color-text-secondary)]">
        Order, delivery and receipt notifications are controlled separately in the{" "}
        <Link to="/account/notifications" className="underline">notification centre</Link>.
      </p>
    </div>
  );
}
