import { useCallback, useEffect, useState } from "react";
import { Loader2, RefreshCw } from "lucide-react";
import api from "@/lib/api";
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
  buttonSecondary,
} from "@/components/inventory/InventoryUi";
import { Metric, PeriodControls, WarningsPanel, periodParams, type PeriodState } from "@/components/intelligence/IntelligenceUi";
import { formatMoney, formatPercent, type MenuPlanningResult } from "@/lib/intelligence";

// Phase 27 — menu planning insight. Demand, margin and constraint signals from
// recorded sales and recipe costs. No menu item or price is changed here.

export default function AdminMenuPlanningPage() {
  const [period, setPeriod] = useState<PeriodState>({ preset: "this_month", from: "", to: "" });
  const [data, setData] = useState<MenuPlanningResult | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get("/admin/intelligence/menu-planning", { params: periodParams(period) });
      setData(response.data.data ?? null);
    } catch (cause) {
      setError(apiMessage(cause, "Menu planning insights could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [period]);

  useEffect(() => {
    void load();
  }, [load]);

  const weekday = Object.entries(data?.insights.weekday_demand ?? {});

  return (
    <div>
      <PageHeader
        title="Menu planning insights"
        subtitle="Best sellers, weak demand, estimated margins and ingredient constraints for the selected period."
        actions={
          <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading}>
            {loading ? <Loader2 className="h-4 w-4 animate-spin" /> : <RefreshCw className="h-4 w-4" />} Refresh
          </button>
        }
      />

      <ErrorBanner message={error} />
      <PeriodControls value={period} onChange={setPeriod} />

      {loading && !data ? <LoadingState label="Reviewing menu performance…" /> : null}

      {data && (
        <>
          <WarningsPanel warnings={data.warnings} />

          <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard label="Menu items sold" value={data.items.length} hint={data.period.label} />
            <StatCard label="Constrained ingredients" value={data.insights.constrained_ingredients.length} tone={data.insights.constrained_ingredients.length > 0 ? "warning" : "success"} />
            <StatCard label="Low-demand items" value={data.insights.low_demand.length} />
            <StatCard label="Suggested actions" value={data.suggestions.length} tone="info" />
          </div>

          <Panel className="mb-4">
            <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Item performance</h2>
            {data.items.length === 0 ? (
              <EmptyState message="No menu sales are recorded for this period." />
            ) : (
              <TableShell>
                <thead>
                  <tr>
                    <Th>Menu item</Th>
                    <Th>Sold</Th>
                    <Th>Revenue</Th>
                    <Th>Price</Th>
                    <Th>Cost per portion</Th>
                    <Th>Margin</Th>
                    <Th>Food cost</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {data.items.map((item) => (
                    <tr key={item.menu_item_id}>
                      <Td>
                        <span className="font-medium">{item.name}</span>
                        <span className="block text-[11px] text-[var(--color-text-secondary)]">
                          {item.category ?? "Uncategorised"}
                          {item.recipe_reference ? ` · ${item.recipe_reference}` : " · no approved recipe"}
                        </span>
                        {item.allergens && item.allergens.length > 0 && (
                          <span className="mt-1 block text-[11px] text-[var(--color-text-secondary)]">
                            Allergens: {item.allergens.join(", ")}{item.allergens_verified ? "" : " (unverified)"}
                          </span>
                        )}
                        {item.ingredient_constraints.length > 0 && (
                          <span className="mt-1 block text-[11px] text-amber-700 dark:text-amber-300">
                            Constrained: {item.ingredient_constraints.map((constraint) => constraint.name).join(", ")}
                          </span>
                        )}
                      </Td>
                      <Td>{item.quantity_sold}</Td>
                      <Td>{formatMoney(item.revenue)}</Td>
                      <Td>{formatMoney(item.menu_price)}</Td>
                      <Td>{item.cost?.cost_per_portion ? formatMoney(item.cost.cost_per_portion) : "Cost incomplete"}</Td>
                      <Td>
                        {item.cost?.margin_amount ? (
                          <>
                            {formatMoney(item.cost.margin_amount)}
                            <span className="block text-[11px] text-[var(--color-text-secondary)]">{formatPercent(item.cost.margin_percentage)}</span>
                          </>
                        ) : (
                          "—"
                        )}
                      </Td>
                      <Td>{item.cost?.food_cost_percentage ? formatPercent(item.cost.food_cost_percentage) : "—"}</Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            )}
          </Panel>

          <div className="mb-4 grid gap-4 lg:grid-cols-2">
            <Panel>
              <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Best sellers</h2>
              {data.insights.top_sellers.length === 0 ? (
                <EmptyState message="No sales recorded for this period." />
              ) : (
                <ul className="space-y-2 text-sm">
                  {data.insights.top_sellers.map((item) => (
                    <li key={item.menu_item_id} className="flex items-center justify-between gap-2 rounded-xl border border-[var(--color-border)] px-3 py-2">
                      <span className="font-medium">{item.name}</span>
                      <span className="text-xs text-[var(--color-text-secondary)]">{item.quantity_sold} sold · {formatMoney(item.revenue)}</span>
                    </li>
                  ))}
                </ul>
              )}
            </Panel>

            <Panel>
              <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Low demand</h2>
              {data.insights.low_demand.length === 0 ? (
                <EmptyState message="No menu item is below the low-demand threshold." />
              ) : (
                <ul className="space-y-2 text-sm">
                  {data.insights.low_demand.map((item) => (
                    <li key={item.menu_item_id} className="flex items-center justify-between gap-2 rounded-xl border border-[var(--color-border)] px-3 py-2">
                      <span className="font-medium">{item.name}</span>
                      <span className="text-xs text-[var(--color-text-secondary)]">{item.quantity_sold} sold</span>
                    </li>
                  ))}
                </ul>
              )}
            </Panel>

            <Panel>
              <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Strongest margins</h2>
              {data.insights.best_margins.length === 0 ? (
                <EmptyState message="No item has a complete recipe cost yet." />
              ) : (
                <ul className="space-y-2 text-sm">
                  {data.insights.best_margins.map((item) => (
                    <li key={item.menu_item_id} className="flex items-center justify-between gap-2 rounded-xl border border-[var(--color-border)] px-3 py-2">
                      <span className="font-medium">{item.name}</span>
                      <span className="text-xs text-[var(--color-text-secondary)]">{formatPercent(item.cost?.margin_percentage)}</span>
                    </li>
                  ))}
                </ul>
              )}
            </Panel>

            <Panel>
              <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Weakest margins</h2>
              {data.insights.lowest_margins.length === 0 ? (
                <EmptyState message="No item has a complete recipe cost yet." />
              ) : (
                <ul className="space-y-2 text-sm">
                  {data.insights.lowest_margins.map((item) => (
                    <li key={item.menu_item_id} className="flex items-center justify-between gap-2 rounded-xl border border-[var(--color-border)] px-3 py-2">
                      <span className="font-medium">{item.name}</span>
                      <span className="text-xs text-[var(--color-text-secondary)]">{formatPercent(item.cost?.margin_percentage)}</span>
                    </li>
                  ))}
                </ul>
              )}
            </Panel>
          </div>

          <Panel className="mb-4">
            <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Ingredient constraints</h2>
            {data.insights.constrained_ingredients.length === 0 ? (
              <EmptyState message="No ingredient used by these items is below its minimum stock." />
            ) : (
              <ul className="space-y-2 text-sm">
                {data.insights.constrained_ingredients.map((row, index) => (
                  <li key={`${row.name}-${index}`} className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[var(--color-border)] px-3 py-2">
                    <span className="font-medium">{row.name}</span>
                    <span className="text-xs text-[var(--color-text-secondary)]">
                      {row.available} available · minimum {row.minimum ?? "not set"} · affects {row.menu_item}
                    </span>
                  </li>
                ))}
              </ul>
            )}
          </Panel>

          {weekday.length > 0 && (
            <Panel className="mb-4">
              <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Demand by weekday</h2>
              <div className="grid grid-cols-2 gap-2 sm:grid-cols-4 xl:grid-cols-7">
                {weekday.map(([day, count]) => (
                  <Metric key={day} label={day} value={count} />
                ))}
              </div>
            </Panel>
          )}

          <Panel className="mb-4">
            <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Planning suggestions</h2>
            {data.suggestions.length === 0 ? (
              <EmptyState message="No planning suggestion was raised for this period." />
            ) : (
              <ul className="space-y-2 text-sm">
                {data.suggestions.map((suggestion, index) => (
                  <li key={`${suggestion.type}-${index}`} className="rounded-xl border border-[var(--color-border)] px-3 py-2">
                    <div className="flex flex-wrap items-center gap-2">
                      <StatusPill label={suggestion.type.replaceAll("_", " ")} tone="info" />
                      <span className="text-sm">{suggestion.message}</span>
                    </div>
                    <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Basis: {suggestion.basis}</p>
                  </li>
                ))}
              </ul>
            )}
          </Panel>

          <Panel>
            <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Limitations</h2>
            <ul className="list-disc space-y-1 pl-4 text-xs text-[var(--color-text-secondary)]">
              {data.limitations.map((line) => (
                <li key={line}>{line}</li>
              ))}
            </ul>
          </Panel>
        </>
      )}
    </div>
  );
}
