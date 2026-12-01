import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import api from "@/lib/api";
import ReportControls from "@/components/admin/reports/ReportControls";
import SummaryCards, { type SummaryCard } from "@/components/admin/reports/SummaryCards";
import {
  asCurrencyRows,
  asNumber,
  describeChange,
  formatCurrencyTotals,
  formatNumber,
  reportQueryParams,
  type OverviewMetric,
  type PeriodMeta,
  type ReportPreset,
} from "@/lib/reports";

type OverviewResponse = {
  period: PeriodMeta;
  commercial_visible: boolean;
  financial_visible: boolean;
  metrics: OverviewMetric[];
  notes: string[];
};

type Props = {
  preset: ReportPreset;
  from: string;
  to: string;
  onPreset: (value: ReportPreset) => void;
  onFrom: (value: string) => void;
  onTo: (value: string) => void;
};

const OPERATIONAL_KEYS = [
  "catering_requests", "catering_awaiting_restaurant_action", "catering_awaiting_customer_response",
  "quotations_issued", "quotations_accepted", "quotations_declined", "quotations_awaiting_response",
  "corporate_programmes_active", "corporate_programmes_awaiting_approval",
  "school_programmes_active", "school_programmes_awaiting_approval", "scheduled_meal_quantity",
  "production_jobs", "production_completed", "production_incomplete",
  "deliveries_scheduled", "deliveries_completed", "deliveries_failed",
  "reservations", "reservation_guests", "new_customers", "open_exceptions",
];

const COMMERCIAL_KEYS = ["quoted_value", "accepted_value"];

const FINANCE_KEYS = [
  "invoice_value_issued", "outstanding_receivables", "verified_receipts", "active_allocations",
  "unallocated_receipts", "refunds_awaiting_action", "refunds_completed",
  "refund_amounts_awaiting", "refund_amounts_completed", "credit_note_adjustments",
];

const CARD_KEYS = [
  "catering_requests", "quotations_awaiting_response", "scheduled_meal_quantity",
  "production_incomplete", "deliveries_scheduled", "reservations", "open_exceptions", "verified_receipts",
];

const DRILL_DOWNS = [
  { label: "Catering requests", to: "/admin/catering" },
  { label: "Quotations & invoices", to: "/admin/commercial-documents" },
  { label: "Corporate orders", to: "/admin/corporate-orders" },
  { label: "School orders", to: "/admin/school-orders" },
  { label: "Production queue", to: "/admin/production" },
  { label: "Dispatch", to: "/admin/production/dispatch" },
  { label: "Reservations", to: "/admin/reservations" },
  { label: "Payment allocations", to: "/admin/payment-allocations" },
  { label: "Refunds", to: "/admin/refunds" },
  { label: "Customers", to: "/admin/customers" },
];

const metricValue = (metric: OverviewMetric): string =>
  metric.format === "money" ? formatCurrencyTotals(asCurrencyRows(metric.value)) : formatNumber(asNumber(metric.value));

const metricPrevious = (metric: OverviewMetric): string =>
  metric.format === "money" ? formatCurrencyTotals(asCurrencyRows(metric.previous)) : formatNumber(asNumber(metric.previous));

function MetricRow({ metric }: { metric: OverviewMetric }) {
  const change = describeChange(metric.change);
  const tone = change.tone === "up" ? "text-emerald-700 dark:text-emerald-300"
    : change.tone === "down" ? "text-red-700 dark:text-red-300"
      : change.tone === "new" ? "text-[var(--color-accent)]"
        : "text-[var(--color-text-secondary)]";

  return (
    <div className="flex flex-col gap-1 border-b border-[var(--color-border)] py-3 last:border-b-0 sm:flex-row sm:items-center sm:justify-between">
      <div className="min-w-0">
        <p className="text-sm font-semibold text-[var(--color-text)]">{metric.label}</p>
        <p className="mt-0.5 text-xs text-[var(--color-text-secondary)]">{metric.definition}</p>
      </div>
      <div className="flex items-baseline gap-3 sm:justify-end">
        <span className="text-lg font-black tabular-nums text-[var(--color-text)]">{metricValue(metric)}</span>
        <span className="text-xs text-[var(--color-text-secondary)]">prev. {metricPrevious(metric)}</span>
        <span className={`text-xs font-bold ${tone}`}>{change.label}</span>
      </div>
    </div>
  );
}

/** Management overview: period cards, previous-period comparison and metric definitions. */
export default function OverviewPanel({ preset, from, to, onPreset, onFrom, onTo }: Props) {
  const [data, setData] = useState<OverviewResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get<{ data: OverviewResponse }>("/admin/reports/overview", {
        params: reportQueryParams({ preset, from, to }),
      });
      setData(response.data.data);
    } catch {
      setError("The management overview could not be loaded.");
      setData(null);
    } finally {
      setLoading(false);
    }
  }, [preset, from, to]);

  useEffect(() => {
    void load();
  }, [load]);

  const byKey = new Map((data?.metrics ?? []).map((metric) => [metric.key, metric]));
  const cards: SummaryCard[] = CARD_KEYS.map((key) => byKey.get(key))
    .filter((metric): metric is OverviewMetric => metric !== undefined)
    .map((metric) => {
      const change = describeChange(metric.change);

      return {
        label: metric.label,
        value: metricValue(metric),
        // Money metrics list their previous totals per currency; counting metrics compare as a percentage.
        hint: metric.format === "money" ? `Previous: ${metricPrevious(metric)}` : `${change.label} vs previous period`,
        definition: metric.definition,
        tone: metric.format === "money" ? "flat" : change.tone,
      };
    });

  const groups = [
    { heading: "Operations", keys: OPERATIONAL_KEYS },
    { heading: "Commercial value", keys: COMMERCIAL_KEYS },
    { heading: "Money received and adjusted", keys: FINANCE_KEYS },
  ];

  return (
    <div className="space-y-4">
      <header>
        <h2 className="text-lg font-black tracking-tight text-[var(--color-text)]">Management overview</h2>
        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
          Operational and commercial activity for the selected period, compared with the immediately preceding period of the same length.
        </p>
      </header>

      <ReportControls
        preset={preset}
        from={from}
        to={to}
        onPreset={onPreset}
        onFrom={onFrom}
        onTo={onTo}
        periodLabel={data ? `${data.period.label} (${data.period.timezone}) · previous ${data.period.previous.label}` : undefined}
      />

      {error && (
        <p role="alert" className="rounded-xl border border-red-300 bg-red-50 p-3 text-sm text-red-800 dark:bg-red-950/30 dark:text-red-200">
          {error}
        </p>
      )}

      <SummaryCards cards={cards} loading={loading} />

      {data && groups.map((group) => {
        const metrics = group.keys.map((key) => byKey.get(key)).filter((metric): metric is OverviewMetric => metric !== undefined);
        if (metrics.length === 0) return null;

        return (
          <section key={group.heading} className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4 shadow-sm sm:p-5">
            <h3 className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">{group.heading}</h3>
            <div className="mt-2">
              {metrics.map((metric) => <MetricRow key={metric.key} metric={metric} />)}
            </div>
          </section>
        );
      })}

      <section className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4 shadow-sm sm:p-5">
        <h3 className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Drill down</h3>
        <div className="mt-3 flex flex-wrap gap-2">
          {DRILL_DOWNS.map((item) => (
            <Link
              key={item.to}
              to={item.to}
              className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm font-semibold text-[var(--color-text)] hover:border-[var(--color-accent)]"
            >
              {item.label}
            </Link>
          ))}
        </div>
        {data?.notes && (
          <ul className="mt-4 space-y-1 text-xs text-[var(--color-text-secondary)]">
            {data.notes.map((note) => <li key={note}>• {note}</li>)}
          </ul>
        )}
        {data && !data.financial_visible && (
          <p className="mt-3 rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3 text-xs text-[var(--color-text-secondary)]">
            Money received, allocations and refunds are hidden because your role does not include a financial reporting permission.
            {!data.commercial_visible && " Commercial document values are hidden too."}
          </p>
        )}
      </section>
    </div>
  );
}
