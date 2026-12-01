import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { Coins, Gift, Loader2 } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { ENTRY_TYPE_LABELS, formatCrmDateTime, formatMoney } from "@/lib/crm";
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
      <div className="mx-auto max-w-4xl px-4 py-10" role="status">
        <p className="flex items-center gap-2 text-sm text-[var(--color-text-secondary)]"><Loader2 size={18} className="animate-spin" /> Loading your loyalty balance…</p>
      </div>
    );
  }

  if (state === "error" || !data) {
    return (
      <div className="mx-auto max-w-4xl px-4 py-10">
        <p role="alert" className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-200">
          We could not load your loyalty balance. Please sign in again and retry.
        </p>
      </div>
    );
  }

  return (
    <div className="mx-auto max-w-4xl space-y-6 px-4 py-8 sm:px-6">
      <header>
        <h1 className="flex items-center gap-2 text-2xl font-bold text-[var(--color-text)]">
          <Coins size={22} className="text-[var(--brand-copper)]" /> Loyalty points
        </h1>
        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
          You earn {Number(data.programme.points_per_unit)} points for every {data.programme.currency} 1.00 of an eligible, verified receipt.
        </p>
      </header>

      <section className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <div className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4">
          <p className="text-xs uppercase tracking-wide text-[var(--color-text-secondary)]">Available points</p>
          <p className="mt-1 text-2xl font-black text-[var(--color-text)]">{new Intl.NumberFormat("en-GB").format(data.summary.points_balance)}</p>
        </div>
        <div className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4">
          <p className="text-xs uppercase tracking-wide text-[var(--color-text-secondary)]">Lifetime earned</p>
          <p className="mt-1 text-2xl font-black text-[var(--color-text)]">{new Intl.NumberFormat("en-GB").format(data.summary.lifetime_earned)}</p>
        </div>
        <div className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4">
          <p className="text-xs uppercase tracking-wide text-[var(--color-text-secondary)]">Points reversed</p>
          <p className="mt-1 text-2xl font-black text-[var(--color-text)]">{new Intl.NumberFormat("en-GB").format(data.summary.lifetime_reversed)}</p>
        </div>
      </section>

      <section className="rounded-2xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
        <p className="flex items-center gap-2 font-semibold"><Gift size={16} /> Rewards</p>
        <p className="mt-1">{data.rewards.message ?? "Rewards are not available yet."}</p>
      </section>

      <section aria-labelledby="loyalty-history-heading">
        <h2 id="loyalty-history-heading" className="mb-2 text-lg font-bold text-[var(--color-text)]">Points history</h2>
        {entries.length === 0 ? (
          <div className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-8 text-center">
            <p className="font-semibold text-[var(--color-text)]">No points yet</p>
            <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Points appear once a payment for one of your orders is verified.</p>
          </div>
        ) : (
          <ul className="divide-y divide-[var(--color-border)] overflow-hidden rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)]">
            {entries.map((entry) => (
              <li key={entry.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm">
                <span>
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

      <p className="text-xs text-[var(--color-text-secondary)]">
        Points are not money and are not part of your customer credit. <Link to="/account" className="underline">Back to your account</Link>
      </p>
    </div>
  );
}
