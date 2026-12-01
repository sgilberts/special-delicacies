import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import api from "@/lib/api";
import ReportControls from "@/components/admin/reports/ReportControls";
import SummaryCards from "@/components/admin/reports/SummaryCards";
import { asNumber, formatNumber, reportQueryParams, type PeriodMeta, type ReportPreset } from "@/lib/reports";

type ExceptionGroup = {
  key: string;
  label: string;
  definition: string;
  count: number;
  link: string;
  financial: boolean;
};

type ExceptionsResponse = {
  period: PeriodMeta;
  summary: { open_exceptions: number; groups_with_exceptions: number; groups_visible: number };
  groups: ExceptionGroup[];
};

type Props = {
  preset: ReportPreset;
  from: string;
  to: string;
  onPreset: (value: ReportPreset) => void;
  onFrom: (value: string) => void;
  onTo: (value: string) => void;
};

/** Operational exceptions that need action, each linking to the module that owns it. */
export default function ExceptionsPanel({ preset, from, to, onPreset, onFrom, onTo }: Props) {
  const [data, setData] = useState<ExceptionsResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get<{ data: ExceptionsResponse }>("/admin/reports/exceptions", {
        params: reportQueryParams({ preset, from, to }),
      });
      setData(response.data.data);
    } catch {
      setError("Operational exceptions could not be loaded.");
      setData(null);
    } finally {
      setLoading(false);
    }
  }, [preset, from, to]);

  useEffect(() => {
    void load();
  }, [load]);

  return (
    <div className="space-y-4">
      <header>
        <h2 className="text-lg font-black tracking-tight text-[var(--color-text)]">Operational exceptions</h2>
        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
          Records that currently need action, grouped by the module that owns them. Only the groups your permissions allow are counted.
        </p>
      </header>

      <ReportControls
        preset={preset}
        from={from}
        to={to}
        onPreset={onPreset}
        onFrom={onFrom}
        onTo={onTo}
        periodLabel={data ? `${data.period.label} (${data.period.timezone})` : undefined}
      />

      {error && (
        <p role="alert" className="rounded-xl border border-red-300 bg-red-50 p-3 text-sm text-red-800 dark:bg-red-950/30 dark:text-red-200">
          {error}
        </p>
      )}

      <SummaryCards
        loading={loading}
        cards={data ? [
          { label: "Open exception items", value: formatNumber(asNumber(data.summary.open_exceptions)) },
          { label: "Groups needing attention", value: formatNumber(asNumber(data.summary.groups_with_exceptions)) },
          { label: "Groups visible to you", value: formatNumber(asNumber(data.summary.groups_visible)) },
        ] : []}
      />

      <section className="overflow-hidden rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-sm">
        {loading ? (
          <div className="space-y-3 p-5" aria-busy="true">
            {Array.from({ length: 5 }).map((_, index) => (
              <div key={index} className="h-12 animate-pulse rounded-lg bg-[var(--color-surface-secondary)]" />
            ))}
          </div>
        ) : (
          <ul className="divide-y divide-[var(--color-border)]">
            {(data?.groups ?? []).map((group) => (
              <li key={group.key} className="flex flex-col gap-2 p-4 sm:flex-row sm:items-center sm:justify-between">
                <div className="min-w-0">
                  <p className="text-sm font-semibold text-[var(--color-text)]">{group.label}</p>
                  <p className="mt-0.5 text-xs text-[var(--color-text-secondary)]">{group.definition}</p>
                </div>
                <div className="flex items-center gap-3">
                  <span className={`text-lg font-black tabular-nums ${group.count > 0 ? "text-[var(--color-text)]" : "text-[var(--color-text-secondary)]"}`}>
                    {formatNumber(group.count)}
                  </span>
                  <Link
                    to={group.link}
                    className="rounded-xl border border-[var(--color-border)] px-3 py-2 text-xs font-bold text-[var(--color-text)] hover:border-[var(--color-accent)]"
                  >
                    Open
                  </Link>
                </div>
              </li>
            ))}
          </ul>
        )}
      </section>
    </div>
  );
}
