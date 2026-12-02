import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, Loader2, Mail } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { formatCrmDateTime } from "@/lib/crm";
import PageHeader from "@/components/public/PageHeader";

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
      <div className="sd-container py-10" role="status">
        <p className="flex items-center gap-2 text-sm text-[var(--color-text-secondary)]"><Loader2 size={18} className="animate-spin" /> Loading your preferences…</p>
      </div>
    );
  }

  if (state === "error" || !data) {
    return (
      <div className="sd-container py-10">
        <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">
          We could not load your marketing preferences. Please sign in again and retry.
        </p>
      </div>
    );
  }

  return (
    <div>
      <PageHeader
        eyebrow="Your account"
        title="Marketing preferences"
        subtitle={data.statement}
        align="start"
        actions={
          <Link to="/account" className="sd-btn sd-btn--ghost sd-btn--sm">
            <ArrowLeft size={15} aria-hidden="true" /> Back to account
          </Link>
        }
      />

      <div className="sd-container grid max-w-4xl gap-5 py-8 sm:py-10">
        <section className="sd-card divide-y divide-[var(--color-border)]">
          {Object.entries(data.channels).map(([channel, entry]) => (
            <div key={channel} className="flex flex-wrap items-center justify-between gap-3 p-4 sm:p-5">
              <div className="flex min-w-0 items-start gap-3">
                <span className="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-[color-mix(in_srgb,var(--color-accent)_12%,transparent)] text-[var(--color-accent)]">
                  <Mail size={16} aria-hidden="true" />
                </span>
                <div>
                  <p className="sd-label capitalize text-[var(--color-text)]">{channel} marketing</p>
                  <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                    {entry.consented ? "You have agreed to receive marketing." : "You have not agreed to receive marketing."}
                    {entry.recorded_at ? ` Recorded ${formatCrmDateTime(entry.recorded_at)}.` : ""}
                    {!entry.channel_available ? " This channel is not verified on your account, so nothing can be sent." : ""}
                  </p>
                </div>
              </div>
              <button
                type="button"
                disabled={busy}
                aria-pressed={entry.consented}
                onClick={() => void toggle(channel, !entry.consented)}
                className={`sd-btn sd-btn--sm ${entry.consented ? "sd-btn--secondary" : "sd-btn--primary"}`}
              >
                {entry.consented ? "Withdraw consent" : "Agree to marketing"}
              </button>
            </div>
          ))}
        </section>

        {message && <p role="status" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-3 text-sm text-[var(--color-success)]">{message}</p>}
        {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">{error}</p>}

        <p className="sd-hint">
          Order, delivery and receipt notifications are controlled separately in the{" "}
          <Link to="/account/notifications" className="underline">notification centre</Link>.
        </p>
      </div>
    </div>
  );
}
