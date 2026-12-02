import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, Award } from "lucide-react";
import customerApi from "@/lib/customerApi";

type LoyaltySummary = {
  points_balance: number;
  tier: string;
  currency: string;
  redeemable_value: string;
};

type LoyaltyEntry = {
  id: number;
  type: string;
  points: number;
  description: string;
  created_at: string;
};

export default function CustomerLoyaltyPage() {
  const [summary, setSummary] = useState<LoyaltySummary | null>(null);
  const [history, setHistory] = useState<LoyaltyEntry[]>([]);

  useEffect(() => {
    Promise.all([
      customerApi.get<{ data: LoyaltySummary }>("/customer/loyalty"),
      customerApi.get<{ data: LoyaltyEntry[] }>("/customer/loyalty/history"),
    ]).then(([sRes, hRes]) => {
      setSummary(sRes.data.data);
      setHistory(hRes.data.data || []);
    });
  }, []);

  return (
    <div className="mx-auto max-w-4xl space-y-6 px-4 py-8 md:py-10">
      <Link to="/account" className="inline-flex items-center gap-2 text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
        <ArrowLeft className="h-4 w-4" /> Back to account
      </Link>

      <div className="pub-card overflow-hidden p-6 sm:p-7">
        <div className="flex flex-wrap items-center justify-between gap-4">
          <div className="flex items-center gap-4">
            <span className="grid h-14 w-14 place-items-center rounded-2xl text-white shadow-md" style={{ background: "var(--gradient-sunset-spice)" }}>
              <Award className="h-7 w-7" />
            </span>
            <div>
              <p className="text-xs font-bold uppercase tracking-wider text-[var(--color-accent)]">
                {summary?.tier || "Member"} Tier
              </p>
              <h1 className="font-display tabular-nums text-2xl sm:text-3xl font-extrabold text-[var(--color-text)]">
                {summary?.points_balance ?? 0} Loyalty Points
              </h1>
            </div>
          </div>
          <div className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-background)] px-5 py-3 text-right">
            <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Redeemable Value</p>
            <p className="font-display tabular-nums text-xl font-extrabold text-[var(--color-accent)]">
              {summary?.currency || "GH₵"} {summary?.redeemable_value || "0.00"}
            </p>
          </div>
        </div>
      </div>

      <section className="pub-card p-6">
        <h2 className="font-display text-lg font-extrabold text-[var(--color-text)]">Points Activity</h2>
        <div className="mt-4 divide-y divide-[var(--color-border)]">
          {history.map((entry) => (
            <div key={entry.id} className="flex items-center justify-between py-3.5 text-sm">
              <div>
                <p className="font-bold text-[var(--color-text)]">{entry.description}</p>
                <p className="text-xs text-[var(--color-text-secondary)]">{new Date(entry.created_at).toLocaleDateString()}</p>
              </div>
              <span className="tabular-nums font-extrabold text-emerald-600 dark:text-emerald-400">+{entry.points} pts</span>
            </div>
          ))}
        </div>
      </section>
    </div>
  );
}
