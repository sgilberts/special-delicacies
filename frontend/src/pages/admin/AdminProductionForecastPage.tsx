import { useCallback, useEffect, useState } from "react";
import { Download, Loader2, RefreshCw } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { apiMessage } from "@/lib/inventory";
import {
  ErrorBanner,
  LoadingState,
  PageHeader,
  Panel,
  StatCard,
  buttonPrimary,
  buttonSecondary,
  inputClass,
} from "@/components/inventory/InventoryUi";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import { DEFAULT_PAGE_SIZE } from "@/lib/tableModel";
import {
  DefinitionList,
  ForecastMethodPanel,
  ForecastTrend,
  FreshnessPanel,
  Metric,
  WarningsPanel,
} from "@/components/intelligence/IntelligenceUi";
import { HORIZON_OPTIONS, downloadIntelligenceExport, formatDay, type ProductionForecast } from "@/lib/intelligence";

type StationRow = ProductionForecast["stations"][number];

// Phase 27 — production workload forecast. Advisory only: the kitchen command
// centre remains the operational source of truth.

export default function AdminProductionForecastPage() {
  const { user } = useAuth();
  const [horizon, setHorizon] = useState(7);
  const [data, setData] = useState<ProductionForecast | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [exporting, setExporting] = useState(false);

  const canExport = hasAnyPermission(
    user?.permissions ?? [],
    ["business_intelligence.forecasts.export"],
    user?.roles,
  );

  const exportCsv = async () => {
    setExporting(true);
    setError("");
    try {
      await downloadIntelligenceExport("/admin/intelligence/production-forecast/export", { horizon_days: horizon });
    } catch (cause) {
      setError(apiMessage(cause, "The production forecast export could not be downloaded."));
    } finally {
      setExporting(false);
    }
  };

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.post("/admin/intelligence/production-forecast", { horizon_days: horizon });
      setData(response.data.data ?? null);
    } catch (cause) {
      setError(apiMessage(cause, "The production forecast could not be generated."));
    } finally {
      setLoading(false);
    }
  }, [horizon]);

  useEffect(() => {
    void load();
  }, [load]);

  // The station workload arrives complete in one response, so the shared table sorts and pages it.
  const stationColumns: DataTableColumn<StationRow>[] = [
    {
      key: "station",
      label: "Station",
      cardTitle: true,
      sortValue: (row) => row.station,
      sortType: "text",
      render: (row) => <span className="font-medium">{row.station}</span>,
    },
    {
      key: "historical_meals",
      label: "Historical meals",
      align: "right",
      sortValue: (row) => row.historical_meals,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.historical_meals}</span>,
    },
    {
      key: "minutes_per_meal",
      label: "Minutes per meal",
      align: "right",
      sortValue: (row) => row.minutes_per_meal,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.minutes_per_meal ?? "—"}</span>,
    },
    {
      key: "forecast_meals",
      label: "Forecast meals",
      align: "right",
      sortValue: (row) => row.forecast_meals,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.forecast_meals}</span>,
    },
    {
      key: "forecast_minutes",
      label: "Forecast minutes",
      align: "right",
      sortValue: (row) => row.forecast_minutes,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.forecast_minutes ?? "—"}</span>,
    },
    {
      key: "forecast_hours",
      label: "Forecast hours",
      align: "right",
      sortValue: (row) => row.forecast_hours,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.forecast_hours ?? "—"}</span>,
    },
  ];

  return (
    <div>
      <PageHeader
        title="Production workload forecast"
        subtitle="Expected meals, station workload and late-job risk. No production job is created or changed here."
        actions={
          <>
            <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading}>
              {loading ? <Loader2 className="h-4 w-4 animate-spin" /> : <RefreshCw className="h-4 w-4" />} Refresh
            </button>
            {canExport && (
              <button type="button" className={buttonPrimary} onClick={() => void exportCsv()} disabled={exporting || loading}>
                {exporting ? <Loader2 className="h-4 w-4 animate-spin" /> : <Download className="h-4 w-4" />} Export CSV
              </button>
            )}
          </>
        }
      />

      <ErrorBanner message={error} />

      <Panel className="mb-4">
        <label className="block text-xs font-semibold text-[var(--color-text-secondary)]">
          Forecast horizon
          <select className={`${inputClass} mt-1 max-w-xs`} value={horizon} onChange={(event) => setHorizon(Number(event.target.value))} disabled={loading}>
            {HORIZON_OPTIONS.map((option) => (
              <option key={option} value={option}>{option} days</option>
            ))}
          </select>
        </label>
      </Panel>

      {loading && !data ? <LoadingState label="Building the production forecast…" /> : null}

      {data && (
        <>
          <WarningsPanel warnings={data.warnings} />
          <FreshnessPanel rows={data.data_freshness} />

          <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard label="Forecast meals" value={data.forecast.total} hint={`${data.window.from} to ${data.window.to}`} />
            <StatCard label="Already approved" value={data.confirmed.meals} hint={`${data.confirmed.jobs} production jobs`} tone="info" />
            <StatCard
              label="Busiest day"
              value={data.peaks ? `${data.peaks.meals} meals` : "—"}
              hint={data.peaks ? formatDay(data.peaks.date) : "No forecast peak"}
            />
            <StatCard
              label="Capacity"
              value={data.capacity.status === "not_configured" ? "Not configured" : data.capacity.status}
              hint={data.capacity.message}
              tone={data.capacity.status === "exceeded" ? "danger" : data.capacity.status === "not_configured" ? "warning" : "success"}
            />
          </div>

          <ForecastMethodPanel forecast={data.forecast} />

          <Panel className="mb-4">
            <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Daily forecast meals</h2>
            <ForecastTrend points={data.forecast.points} unit="meals" />
          </Panel>

          <Panel className="mb-4">
            <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Station workload</h2>
            <DataTable
              columns={stationColumns}
              rows={data.stations}
              rowKey={(row) => row.station}
              caption="Station workload"
              emptyLabel="No station workload was calculated for this window."
              defaultPageSize={DEFAULT_PAGE_SIZE}
            />
          </Panel>

          <Panel className="mb-4">
            <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Recorded preparation performance</h2>
            <div className="grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
              <Metric label="Jobs with duration" value={data.durations.jobs_with_duration} />
              <Metric label="Average minutes per job" value={data.durations.average_minutes_per_job ?? "—"} />
              <Metric label="Average meals per job" value={data.durations.average_meals_per_job ?? "—"} />
              <Metric label="Late job rate" value={data.durations.late_job_rate === null ? "—" : `${data.durations.late_job_rate}%`} />
            </div>
            <p className="mt-2 text-xs text-[var(--color-text-secondary)]">
              Special-meal share: {data.special_meals.share_percentage === null ? "—" : `${data.special_meals.share_percentage}%`}. {data.special_meals.note}
            </p>
          </Panel>

          {data.run && (
            <Panel className="mb-4">
              <div className="grid gap-2 sm:grid-cols-2">
                <Metric label="Forecast run" value={data.run.reference} />
                <Metric label="Generated" value={data.run.created_at ?? data.generated_at} />
              </div>
            </Panel>
          )}

          <DefinitionList items={data.definitions} />
        </>
      )}
    </div>
  );
}
