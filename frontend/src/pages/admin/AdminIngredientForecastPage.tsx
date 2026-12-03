import { useCallback, useEffect, useState } from "react";
import { Download, Loader2, RefreshCw } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { apiMessage } from "@/lib/inventory";
import {
  EmptyState,
  ErrorBanner,
  LoadingState,
  PageHeader,
  Panel,
  StatCard,
  StatusPill,
  TableShell,
  Td,
  Th,
  buttonPrimary,
  buttonSecondary,
  inputClass,
} from "@/components/inventory/InventoryUi";
import {
  DefinitionList,
  ForecastMethodPanel,
  FreshnessPanel,
  Metric,
  WarningsPanel,
} from "@/components/intelligence/IntelligenceUi";
import { HORIZON_OPTIONS, downloadIntelligenceExport, type IngredientForecast } from "@/lib/intelligence";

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
            {data.demand.menu_items.length === 0 ? (
              <EmptyState message="No confirmed or forecast menu demand falls inside this window." />
            ) : (
              <TableShell>
                <thead>
                  <tr>
                    <Th>Menu item</Th>
                    <Th>Share</Th>
                    <Th>Confirmed portions</Th>
                    <Th>Expected portions</Th>
                    <Th>Forecast-only portions</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {data.demand.menu_items.map((item) => (
                    <tr key={item.menu_item_id}>
                      <Td className="font-medium">{item.name}</Td>
                      <Td>{item.share_percentage}%</Td>
                      <Td>{item.confirmed_portions}</Td>
                      <Td>{item.expected_portions}</Td>
                      <Td>{item.forecast_only_portions}</Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            )}
          </Panel>

          <Panel className="mb-4">
            <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Ingredient requirement</h2>
            {data.ingredients.length === 0 ? (
              <EmptyState message="No ingredient requirement was calculated for this window." />
            ) : (
              <TableShell>
                <thead>
                  <tr>
                    <Th>Ingredient</Th>
                    <Th>Confirmed</Th>
                    <Th>Expected</Th>
                    <Th>Forecast only</Th>
                    <Th>Gross requirement</Th>
                    <Th>Available</Th>
                    <Th>Incoming</Th>
                    <Th>To purchase</Th>
                    <Th>Minimum</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {data.ingredients.map((row) => (
                    <tr key={row.stock_item_id}>
                      <Td>
                        <span className="font-medium">{row.name}</span>
                        <span className="block text-[11px] text-[var(--color-text-secondary)]">
                          {row.sku} · {row.base_unit ?? "unit not set"}
                        </span>
                        {row.warnings.length > 0 && (
                          <span className="mt-1 block text-[11px] text-amber-700 dark:text-amber-300">{row.warnings.join(" · ")}</span>
                        )}
                      </Td>
                      <Td>{row.confirmed_requirement}</Td>
                      <Td>{row.expected_requirement}</Td>
                      <Td>{row.forecast_only_requirement}</Td>
                      <Td className="font-semibold">{row.gross_requirement}</Td>
                      <Td>{row.available_stock}</Td>
                      <Td>
                        {row.incoming_stock}
                        {Number(row.incoming_beyond_window) > 0 && (
                          <span className="block text-[11px] text-[var(--color-text-secondary)]">+{row.incoming_beyond_window} later</span>
                        )}
                      </Td>
                      <Td>
                        {Number(row.purchasing_requirement) > 0 ? (
                          <span className="font-semibold text-[var(--color-accent)]">{row.purchasing_requirement}</span>
                        ) : (
                          <span className="text-[var(--color-text-secondary)]">Covered</span>
                        )}
                      </Td>
                      <Td>
                        {row.minimum_stock ?? "—"}
                        {row.below_minimum && (
                          <span className="mt-1 block">
                            <StatusPill label="Below minimum" tone="warning" />
                          </span>
                        )}
                      </Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            )}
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
