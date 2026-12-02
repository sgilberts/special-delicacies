import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, Coins, Gift, Loader2 } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { ENTRY_TYPE_LABELS, formatCrmDateTime, formatMoney } from "@/lib/crm";
import PageHeader from "@/components/public/PageHeader";
import type { LoyaltyEntry } from "@/types/crm";

interface LoyaltySummary {
  summary: { enrolled: boolean; points_balance: number; lifetime_earned: number; lifetime_reversed: number; lifetime_redeemed: number; status: string | null };
  programme: { active: boolean; currency: string; points_per_unit: string; earning_basis: string; earning_scope: string[] };
  rewards: { available: boolean; items: { id: number; name: string; description: string | null; points_cost: number }[]; message: string | null };
}

/**
 * Phase 20 — the customer's own loyalty balance and history.
 *
 * The balance is the ledger's balance, not a computed estimate, and the rewards
 * area states that redemption is not available yet (decision L8).
 */
export default function CustomerLoyaltyPage() {
  const [data, setData] = useState<LoyaltySummary | null>(null);
  const [entries, setEntries] = useState<LoyaltyEntry[]>([]);
  const [state, setState] = useState<"loading" | "ready" | "error">("loading");

  useEffect(() => {
    document.title = "Loyalty | Special Delicacies";
    Promise.all([
      customerApi.get<{ data: LoyaltySummary }>("/customer/loyalty"),
      customerApi.get<{ data: LoyaltyEntry[] }>("/customer/loyalty/history"),
    ])
      .then(([summary, history]) => {
        setData(summary.data.data);
        setEntries(history.data.data);
        setState("ready");
      })
      .catch(() => setState("error"));
  }, []);

  if (state === "loading") {
    return (
      <div className="sd-container py-10" role="status">
        <p className="flex items-center gap-2 text-sm text-[var(--color-text-secondary)]"><Loader2 size={18} className="animate-spin" /> Loading your loyalty balance…</p>
      </div>
    );
  }

  if (state === "error" || !data) {
    return (
      <div className="sd-container py-10">
        <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">
          We could not load your loyalty balance. Please sign in again and retry.
        </p>
      </div>
    );
  }

  const stat = (label: string, value: number) => (
    <div className="sd-panel">
      <p className="sd-eyebrow">{label}</p>
      <p className="mt-2 font-display text-3xl font-extrabold text-[var(--color-text)]">{new Intl.NumberFormat("en-GB").format(value)}</p>
    </div>
  );

  return (
    <div>
      <PageHeader
        eyebrow="Your account"
        title="Loyalty points"
        subtitle={`You earn ${Number(data.programme.points_per_unit)} points for every ${data.programme.currency} 1.00 of an eligible, verified receipt.`}
        align="start"
        actions={
          <Link to="/account" className="sd-btn sd-btn--ghost sd-btn--sm">
            <ArrowLeft size={15} aria-hidden="true" /> Back to account
          </Link>
        }
      />

      <div className="sd-container grid gap-6 py-8 sm:py-10">
        <section className="grid grid-cols-1 gap-3 sm:grid-cols-3">
          {stat("Available points", data.summary.points_balance)}
          {stat("Lifetime earned", data.summary.lifetime_earned)}
          {stat("Points reversed", data.summary.lifetime_reversed)}
        </section>

        <section className="sd-panel flex items-start gap-3 bg-[color-mix(in_srgb,var(--accent-saffron)_12%,var(--color-surface))]">
          <span className="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-[color-mix(in_srgb,var(--accent-saffron)_22%,transparent)] text-[var(--color-text)]">
            <Gift size={18} aria-hidden="true" />
          </span>
          <div>
            <p className="sd-headline-sm">Rewards</p>
            <p className="sd-body mt-1 text-[var(--color-text-secondary)]">{data.rewards.message ?? "Rewards are not available yet."}</p>
          </div>
        </section>

        <section aria-labelledby="loyalty-history-heading">
          <h2 id="loyalty-history-heading" className="sd-eyebrow mb-3">Points history</h2>
          {entries.length === 0 ? (
            <div className="sd-panel text-center">
              <Coins size={26} strokeWidth={1.5} className="mx-auto text-[var(--color-text-secondary)]" aria-hidden="true" />
              <p className="sd-headline-sm mt-2">No points yet</p>
              <p className="sd-body mt-1 text-[var(--color-text-secondary)]">Points appear once a payment for one of your orders is verified.</p>
            </div>
          ) : (
            <ul className="sd-card divide-y divide-[var(--color-border)]">
              {entries.map((entry) => (
                <li key={entry.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-3.5 text-sm sm:px-5">
                  <span className="min-w-0">
                    <span className="font-semibold text-[var(--color-text)]">{ENTRY_TYPE_LABELS[entry.entry_type] ?? entry.entry_type}</span>
                    <span className="ml-2 text-xs text-[var(--color-text-secondary)]">
                      {entry.eligible_amount ? `${formatMoney(entry.currency, entry.eligible_amount)} · ` : ""}
                      {formatCrmDateTime(entry.created_at)}
                    </span>
                    {entry.source_reference && <span className="block text-[11px] text-[var(--color-text-secondary)]">Receipt {entry.source_reference}</span>}
                  </span>
                  <span className="flex items-center gap-3">
                    <span className={`font-mono font-bold ${entry.points < 0 ? "text-[var(--color-danger)]" : "text-[var(--color-success)]"}`}>
                      {entry.points > 0 ? "+" : ""}{entry.points}
                    </span>
                    <span className="text-xs text-[var(--color-text-secondary)]">balance {entry.balance_after}</span>
                  </span>
                </li>
              ))}
            </ul>
          )}
        </section>

        <p className="sd-hint">Points are not money and are not part of your customer credit.</p>
      </div>
    </div>
  );
}
