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
  StatusPill,
  buttonPrimary,
  buttonSecondary,
  inputClass,
} from "@/components/inventory/InventoryUi";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import { DEFAULT_PAGE_SIZE } from "@/lib/tableModel";
import {
  DefinitionList,
  ForecastMethodPanel,
  FreshnessPanel,
  Metric,
  WarningsPanel,
} from "@/components/intelligence/IntelligenceUi";
import {
  HORIZON_OPTIONS,
  downloadIntelligenceExport,
  type IngredientForecast,
  type IngredientRow,
} from "@/lib/intelligence";

type MenuDemandRow = IngredientForecast["demand"]["menu_items"][number];

// Phase 27 — ingredient demand forecast. Figures are produced by the backend;
// this page only presents them with their assumptions and limitations.

export default function AdminIngredientForecastPage() {
  const { user } = useAuth();
  const [horizon, setHorizon] = useState(14);
  const [data, setData] = useState<IngredientForecast | null>(null);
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
      await downloadIntelligenceExport("/admin/intelligence/ingredient-forecast/export", { horizon_days: horizon });
    } catch (cause) {
      setError(apiMessage(cause, "The ingredient forecast export could not be downloaded."));
    } finally {
      setExporting(false);
    }
  };

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.post("/admin/intelligence/ingredient-forecast", { horizon_days: horizon });
      setData(response.data.data ?? null);
    } catch (cause) {
      setError(apiMessage(cause, "The ingredient forecast could not be generated."));
    } finally {
      setLoading(false);
    }
  }, [horizon]);

  useEffect(() => {
    void load();
  }, [load]);

  // Both breakdowns arrive complete in one response, so the shared table sorts and pages them.
  const menuDemandColumns: DataTableColumn<MenuDemandRow>[] = [
    {
      key: "menu_item",
      label: "Menu item",
      cardTitle: true,
      sortValue: (row) => row.name,
      sortType: "text",
      render: (row) => <span className="font-medium">{row.name}</span>,
    },
    {
      key: "share",
      label: "Share",
      align: "right",
      sortValue: (row) => row.share_percentage,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.share_percentage}%</span>,
    },
    {
      key: "confirmed",
      label: "Confirmed portions",
      align: "right",
      sortValue: (row) => row.confirmed_portions,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.confirmed_portions}</span>,
    },
    {
      key: "expected",
      label: "Expected portions",
      align: "right",
      sortValue: (row) => row.expected_portions,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.expected_portions}</span>,
    },
    {
      key: "forecast_only",
      label: "Forecast-only portions",
      align: "right",
      sortValue: (row) => row.forecast_only_portions,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.forecast_only_portions}</span>,
    },
  ];

  const ingredientColumns: DataTableColumn<IngredientRow>[] = [
    {
      key: "ingredient",
      label: "Ingredient",
      cardTitle: true,
      sortValue: (row) => row.name,
      sortType: "text",
      render: (row) => (
        <>
          <span className="font-medium">{row.name}</span>
          <span className="block text-[11px] text-[var(--color-text-secondary)]">
            {row.sku} · {row.base_unit ?? "unit not set"}
          </span>
          {row.warnings.length > 0 && (
            <span className="mt-1 block text-[11px] text-amber-700 dark:text-amber-300">{row.warnings.join(" · ")}</span>
          )}
        </>
      ),
    },
    {
      key: "confirmed",
      label: "Confirmed",
      align: "right",
      sortValue: (row) => row.confirmed_requirement,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.confirmed_requirement}</span>,
    },
    {
      key: "expected",
      label: "Expected",
      align: "right",
      sortValue: (row) => row.expected_requirement,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.expected_requirement}</span>,
    },
    {
      key: "forecast_only",
      label: "Forecast only",
      align: "right",
      sortValue: (row) => row.forecast_only_requirement,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.forecast_only_requirement}</span>,
    },
    {
      key: "gross",
      label: "Gross requirement",
      align: "right",
      sortValue: (row) => row.gross_requirement,
      sortType: "number",
      render: (row) => <span className="font-semibold tabular-nums">{row.gross_requirement}</span>,
    },
    {
      key: "available",
      label: "Available",
      align: "right",
      sortValue: (row) => row.available_stock,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.available_stock}</span>,
    },
    {
      key: "incoming",
      label: "Incoming",
      align: "right",
      sortValue: (row) => row.incoming_stock,
      sortType: "number",
      render: (row) => (
        <>
          <span className="tabular-nums">{row.incoming_stock}</span>
          {Number(row.incoming_beyond_window) > 0 && (
            <span className="block text-[11px] text-[var(--color-text-secondary)]">+{row.incoming_beyond_window} later</span>
          )}
        </>
      ),
    },
    {
      key: "purchasing",
      label: "To purchase",
      align: "right",
      sortValue: (row) => row.purchasing_requirement,
      sortType: "number",
      render: (row) =>
        Number(row.purchasing_requirement) > 0 ? (
          <span className="font-semibold tabular-nums text-[var(--color-accent)]">{row.purchasing_requirement}</span>
        ) : (
          <span className="text-[var(--color-text-secondary)]">Covered</span>
        ),
    },
    {
      key: "minimum",
      label: "Minimum",
      align: "right",
      sortValue: (row) => row.minimum_stock,
      sortType: "number",
      render: (row) => (
        <>
          <span className="tabular-nums">{row.minimum_stock ?? "—"}</span>
          {row.below_minimum && (
            <span className="mt-1 block">
              <StatusPill label="Below minimum" tone="warning" />
            </span>
          )}
        </>
      ),
    },
  ];

  return (
    <div>
      <PageHeader
        title="Ingredient demand forecast"
        subtitle="Advisory requirement per ingredient from confirmed commitments and statistical demand. It does not create requisitions."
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

      {loading && !data ? <LoadingState label="Building the ingredient forecast…" /> : null}

      {data && (
        <>
          <WarningsPanel warnings={data.warnings} />
          <FreshnessPanel rows={data.data_freshness} />

          <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard label="Forecast meals" value={data.demand.forecast_meals} hint={`${data.window.from} to ${data.window.to}`} />
            <StatCard label="Confirmed meals" value={data.demand.confirmed_meals} hint={`${data.demand.expected_meals} expected, ${data.demand.forecast_only_meals} forecast only`} tone="info" />
            <StatCard label="Ingredients analysed" value={data.summary.ingredients} hint={`${data.summary.purchasing_items} need purchasing`} />
            <StatCard
              label="Shortage items"
              value={data.summary.shortage_items}
              hint={data.summary.unresolved > 0 ? `${data.summary.unresolved} lines could not be matched` : "All recorded lines matched"}
              tone={data.summary.shortage_items > 0 ? "warning" : "success"}
            />
          </div>

          <ForecastMethodPanel forecast={data.forecast} />

          <Panel className="mb-4">
            <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Menu demand breakdown</h2>
            <DataTable
              columns={menuDemandColumns}
              rows={data.demand.menu_items}
              rowKey={(row) => row.menu_item_id}
              caption="Menu demand breakdown"
              emptyLabel="No confirmed or forecast menu demand falls inside this window."
              defaultPageSize={DEFAULT_PAGE_SIZE}
            />
          </Panel>

          <Panel className="mb-4">
            <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Ingredient requirement</h2>
            <DataTable
              columns={ingredientColumns}
              rows={data.ingredients}
              rowKey={(row) => row.stock_item_id}
              caption="Ingredient requirement"
              emptyLabel="No ingredient requirement was calculated for this window."
              defaultPageSize={DEFAULT_PAGE_SIZE}
            />
          </Panel>

          {data.unresolved.length > 0 && (
            <Panel className="mb-4">
              <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Lines excluded from the forecast</h2>
              <ul className="space-y-2 text-xs">
                {data.unresolved.map((row, index) => (
                  <li key={`${row.source}-${index}`} className="rounded-xl border border-[var(--color-border)] px-3 py-2">
                    <span className="font-semibold text-[var(--color-text)]">{row.item_name}</span>
                    <span className="block text-[var(--color-text-secondary)]">{row.source} · {row.reason}</span>
                  </li>
                ))}
              </ul>
            </Panel>
          )}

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
