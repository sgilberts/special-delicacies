import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, Coins } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import { MotionCard, MotionPage } from "@/components/ui/MotionPrimitives";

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

  const stat = (label: string, value: string) => (
    <MotionCard>
      <div className="sd-panel h-full">
        <p className="sd-eyebrow">{label}</p>
        <p className="mt-2 font-display text-3xl font-extrabold tabular-nums text-[var(--color-text)]">{value}</p>
      </div>
    </MotionCard>
  );

  return (
    <div>
      <PageHeader
        eyebrow="Your account"
        title="Loyalty points"
        subtitle="Points are earned on verified receipts and can be redeemed against future orders."
        align="start"
        actions={
          <Link to="/account" className="sd-btn sd-btn--ghost sd-btn--sm">
            <ArrowLeft size={15} aria-hidden="true" /> Back to account
          </Link>
        }
      />

      <MotionPage className="sd-container grid gap-6 py-8 sm:py-10">
        <section className="grid grid-cols-1 gap-3 sm:grid-cols-3">
          {stat("Available points", new Intl.NumberFormat("en-GB").format(summary?.points_balance ?? 0))}
          {stat("Tier", summary?.tier || "Member")}
          {stat("Redeemable value", `${summary?.currency || "GH₵"} ${summary?.redeemable_value || "0.00"}`)}
        </section>

        <section aria-labelledby="loyalty-history-heading">
          <h2 id="loyalty-history-heading" className="sd-eyebrow mb-3">Points history</h2>
          {history.length === 0 ? (
            <div className="sd-panel text-center">
              <Coins size={26} strokeWidth={1.5} className="mx-auto text-[var(--color-text-secondary)]" aria-hidden="true" />
              <p className="sd-headline-sm mt-2">No points yet</p>
              <p className="sd-body mt-1 text-[var(--color-text-secondary)]">Points appear once a payment for one of your orders is verified.</p>
            </div>
          ) : (
            <ul className="sd-card divide-y divide-[var(--color-border)]">
              {history.map((entry) => (
                <li key={entry.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-3.5 text-sm sm:px-5">
                  <span className="min-w-0">
                    <span className="font-semibold text-[var(--color-text)]">{entry.description || entry.type}</span>
                    <span className="ml-2 text-xs text-[var(--color-text-secondary)]">{new Date(entry.created_at).toLocaleString()}</span>
                  </span>
                  <span className={`font-mono font-bold ${entry.points < 0 ? "text-[var(--color-danger)]" : "text-[var(--color-success)]"}`}>
                    {entry.points > 0 ? "+" : ""}{entry.points}
                  </span>
                </li>
              ))}
            </ul>
          )}
        </section>

        <p className="sd-hint">Points are not money and are not part of your customer credit.</p>
      </MotionPage>
    </div>
  );
}
