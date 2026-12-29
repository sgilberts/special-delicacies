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
  buttonSecondary,
} from "@/components/inventory/InventoryUi";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import { DEFAULT_PAGE_SIZE } from "@/lib/tableModel";
import { Metric, PeriodControls, WarningsPanel, periodParams, type PeriodState } from "@/components/intelligence/IntelligenceUi";
import { formatMoney, formatPercent, type MenuPlanningItem, type MenuPlanningResult } from "@/lib/intelligence";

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

  // The item list arrives complete in one response, so the shared table sorts and pages it.
  const itemColumns: DataTableColumn<MenuPlanningItem>[] = [
    {
      key: "item",
      label: "Menu item",
      cardTitle: true,
      sortValue: (item) => item.name,
      sortType: "text",
      render: (item) => (
        <>
          <span className="font-medium">{item.name}</span>
          <span className="block text-[11px] text-[var(--color-text-secondary)]">
            {item.category ?? "Uncategorised"}
            {item.recipe_reference ? ` · ${item.recipe_reference}` : " · no approved recipe"}
          </span>
          {item.allergens && item.allergens.length > 0 && (
            <span className="mt-1 block text-[11px] text-[var(--color-text-secondary)]">
              Allergens: {item.allergens.join(", ")}
              {item.allergens_verified ? "" : " (unverified)"}
            </span>
          )}
          {item.ingredient_constraints.length > 0 && (
            <span className="mt-1 block text-[11px] text-amber-700 dark:text-amber-300">
              Constrained: {item.ingredient_constraints.map((constraint) => constraint.name).join(", ")}
            </span>
          )}
        </>
      ),
    },
    {
      key: "sold",
      label: "Sold",
      align: "right",
      sortValue: (item) => item.quantity_sold,
      sortType: "number",
      render: (item) => <span className="tabular-nums">{item.quantity_sold}</span>,
    },
    {
      key: "revenue",
      label: "Revenue",
      align: "right",
      sortValue: (item) => item.revenue,
      sortType: "currency",
      render: (item) => <span className="tabular-nums">{formatMoney(item.revenue)}</span>,
    },
    {
      key: "price",
      label: "Price",
      align: "right",
      sortValue: (item) => item.menu_price,
      sortType: "currency",
      render: (item) => <span className="tabular-nums">{formatMoney(item.menu_price)}</span>,
    },
    {
      key: "cost_per_portion",
      label: "Cost per portion",
      align: "right",
      sortValue: (item) => item.cost?.cost_per_portion ?? null,
      sortType: "currency",
      render: (item) =>
        item.cost?.cost_per_portion ? (
          <span className="tabular-nums">{formatMoney(item.cost.cost_per_portion)}</span>
        ) : (
          <span className="text-[var(--color-text-secondary)]">Cost incomplete</span>
        ),
    },
    {
      key: "margin",
      label: "Margin",
      align: "right",
      sortValue: (item) => item.cost?.margin_amount ?? null,
      sortType: "currency",
      render: (item) =>
        item.cost?.margin_amount ? (
          <>
            <span className="tabular-nums">{formatMoney(item.cost.margin_amount)}</span>
            <span className="block text-[11px] text-[var(--color-text-secondary)]">{formatPercent(item.cost.margin_percentage)}</span>
          </>
        ) : (
          "—"
        ),
    },
    {
      key: "food_cost",
      label: "Food cost",
      align: "right",
      sortValue: (item) => item.cost?.food_cost_percentage ?? null,
      sortType: "number",
      render: (item) => (
        <span className="tabular-nums">{item.cost?.food_cost_percentage ? formatPercent(item.cost.food_cost_percentage) : "—"}</span>
      ),
    },
  ];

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
            <DataTable
              columns={itemColumns}
              rows={data.items}
              rowKey={(item) => item.menu_item_id}
              caption="Menu item performance"
              emptyLabel="No menu sales are recorded for this period."
              defaultPageSize={DEFAULT_PAGE_SIZE}
            />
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
