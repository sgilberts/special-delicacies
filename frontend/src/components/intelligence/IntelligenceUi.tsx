import { AlertTriangle, CheckCircle2, Clock } from "lucide-react";
import { EmptyState, Panel, StatusPill, inputClass } from "@/components/inventory/InventoryUi";
import {
  RELIABILITY_TONES,
  SEVERITY_TONES,
  formatDateTime,
  formatDay,
  formatPercent,
  type Anomaly,
  type Definition,
  type ForecastCore,
  type ForecastPoint,
  type FreshnessRow,
  type Reliability,
  type Warning,
} from "@/lib/intelligence";

// Phase 27 — shared presentation for the intelligence pages. Layout only.

export function ReliabilityBadge({ reliability }: { reliability: Reliability }) {
  return <StatusPill label={reliability.label} tone={RELIABILITY_TONES[reliability.category]} />;
}

export function WarningsPanel({ warnings }: { warnings: Warning[] }) {
  if (!warnings?.length) return null;
  return (
    <Panel className="mb-4 border-amber-300 bg-amber-50 dark:border-amber-800 dark:bg-amber-900/20">
      <div className="flex items-start gap-2">
        <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0 text-amber-700 dark:text-amber-300" />
        <div>
          <p className="text-sm font-bold text-amber-900 dark:text-amber-200">Data limitations</p>
          <ul className="mt-1 list-disc space-y-1 pl-4 text-xs text-amber-900/90 dark:text-amber-200/90">
            {warnings.map((warning) => (
              <li key={warning.code}>{warning.message}</li>
            ))}
          </ul>
        </div>
      </div>
    </Panel>
  );
}

export function FreshnessPanel({ rows }: { rows: FreshnessRow[] }) {
  if (!rows?.length) return null;
  return (
    <Panel className="mb-4">
      <p className="mb-2 flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
        <Clock className="h-4 w-4" /> Data freshness
      </p>
      <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
        {rows.map((row) => (
          <div key={row.key} className="flex items-center justify-between gap-2 rounded-xl border border-[var(--color-border)] px-3 py-2 text-xs">
            <span className="text-[var(--color-text-secondary)]">{row.label}</span>
            <span className={row.stale ? "font-semibold text-amber-700 dark:text-amber-300" : "text-[var(--color-text)]"}>
              {row.latest ? formatDateTime(row.latest) : "No records"}
            </span>
          </div>
        ))}
      </div>
    </Panel>
  );
}

export function ForecastMethodPanel({ forecast, extra }: { forecast: ForecastCore; extra?: string }) {
  const backtest = forecast.backtest;
  return (
    <Panel className="mb-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <p className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Forecast method</p>
          <p className="mt-1 text-sm font-semibold text-[var(--color-text)]">{forecast.method_label}</p>
        </div>
        <ReliabilityBadge reliability={forecast.reliability} />
      </div>
      <p className="mt-2 text-xs text-[var(--color-text-secondary)]">{forecast.reliability.reason}</p>
      {forecast.history && (
        <p className="mt-2 text-xs text-[var(--color-text-secondary)]">
          History: {forecast.history.observations} daily observations ({forecast.history.from} to {forecast.history.to}),{" "}
          {forecast.history.non_zero_days} with recorded activity.
        </p>
      )}
      {backtest?.status === "evaluated" ? (
        <div className="mt-3 grid gap-2 text-xs sm:grid-cols-2 lg:grid-cols-4">
          <Metric label="Held-out MAE" value={backtest.mae ?? "—"} />
          <Metric label="WAPE" value={backtest.wape === null || backtest.wape === undefined ? "Not reported (zero actuals)" : formatPercent(backtest.wape)} />
          <Metric label="Naive baseline MAE" value={backtest.baseline_mae ?? "—"} />
          <Metric
            label="Versus baseline"
            value={backtest.beats_baseline ? `Better by ${formatPercent(backtest.improvement_percentage)}` : "Not better"}
          />
        </div>
      ) : (
        <p className="mt-2 text-xs text-[var(--color-text-secondary)]">
          Backtesting: {backtest?.reason ?? "Not enough history for a held-out comparison."}
        </p>
      )}
      {extra && <p className="mt-2 text-xs text-[var(--color-text-secondary)]">{extra}</p>}
    </Panel>
  );
}

export function DefinitionList({ items }: { items: Definition[] }) {
  if (!items?.length) return null;
  return (
    <Panel className="mt-4">
      <p className="mb-2 flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
        <CheckCircle2 className="h-4 w-4" /> Calculation definitions
      </p>
      <dl className="grid gap-2 text-xs sm:grid-cols-2">
        {items.map((item) => (
          <div key={item.key}>
            <dt className="font-semibold text-[var(--color-text)]">{item.key.replaceAll("_", " ")}</dt>
            <dd className="text-[var(--color-text-secondary)]">{item.definition}</dd>
          </div>
        ))}
      </dl>
    </Panel>
  );
}

export function Metric({ label, value }: { label: string; value: string | number }) {
  return (
    <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)] px-3 py-2">
      <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">{label}</p>
      <p className="mt-0.5 text-sm font-semibold text-[var(--color-text)]">{value}</p>
    </div>
  );
}

export function SeverityPill({ severity }: { severity: Anomaly["severity"] }) {
  return <StatusPill label={severity} tone={SEVERITY_TONES[severity]} />;
}

/** Daily forecast bars. Values are the figures the API already returned. */
export function ForecastTrend({ points, unit }: { points: ForecastPoint[]; unit?: string }) {
  if (!points?.length) return <EmptyState message="No forecast days to display." />;
  const max = Math.max(...points.map((point) => point.value), 1);

  return (
    <div>
      <div className="flex h-24 items-end gap-1">
        {points.map((point) => (
          <div
            key={point.date}
            className="flex-1 rounded-t bg-[var(--color-accent)]/60"
            style={{ height: `${Math.max(3, (point.value / max) * 100)}%` }}
            title={`${formatDay(point.date)}: ${point.value}${unit ? ` ${unit}` : ""}`}
          />
        ))}
      </div>
      <div className="mt-1 flex justify-between text-[10px] text-[var(--color-text-secondary)]">
        <span>{formatDay(points[0].date)}</span>
        <span>{formatDay(points[points.length - 1].date)}</span>
      </div>
    </div>
  );
}

export const PERIOD_PRESETS = [
  { value: "today", label: "Today" },
  { value: "this_week", label: "This week" },
  { value: "this_month", label: "This month" },
  { value: "this_quarter", label: "This quarter" },
  { value: "custom", label: "Custom range" },
] as const;

export type PeriodPreset = (typeof PERIOD_PRESETS)[number]["value"];

export interface PeriodState {
  preset: PeriodPreset;
  from: string;
  to: string;
}

/** Shared period selector: a preset, or an explicit custom range. */
export function PeriodControls({ value, onChange }: { value: PeriodState; onChange: (next: PeriodState) => void }) {
  return (
    <Panel className="mb-4">
      <div className="grid gap-3 sm:grid-cols-3">
        <label className="block text-xs font-semibold text-[var(--color-text-secondary)]">
          Period
          <select
            className={`${inputClass} mt-1`}
            value={value.preset}
            onChange={(event) => onChange({ ...value, preset: event.target.value as PeriodPreset })}
          >
            {PERIOD_PRESETS.map((preset) => (
              <option key={preset.value} value={preset.value}>{preset.label}</option>
            ))}
          </select>
        </label>
        {value.preset === "custom" && (
          <>
            <label className="block text-xs font-semibold text-[var(--color-text-secondary)]">
              From
              <input type="date" className={`${inputClass} mt-1`} value={value.from} onChange={(event) => onChange({ ...value, from: event.target.value })} />
            </label>
            <label className="block text-xs font-semibold text-[var(--color-text-secondary)]">
              To
              <input type="date" className={`${inputClass} mt-1`} value={value.to} onChange={(event) => onChange({ ...value, to: event.target.value })} />
            </label>
          </>
        )}
      </div>
    </Panel>
  );
}

/** Request parameters for the selected period. */
export function periodParams(value: PeriodState): Record<string, string> {
  const params: Record<string, string> = { preset: value.preset };
  if (value.preset === "custom") {
    if (value.from) params.from = value.from;
    if (value.to) params.to = value.to;
  }
  return params;
}
