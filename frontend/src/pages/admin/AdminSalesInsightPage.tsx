import { useCallback, useEffect, useState } from "react";
import { Loader2, RefreshCw } from "lucide-react";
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
  buttonSecondary,
} from "@/components/inventory/InventoryUi";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import { DEFAULT_PAGE_SIZE } from "@/lib/tableModel";
import {
  DefinitionList,
  Metric,
  PeriodControls,
  WarningsPanel,
  periodParams,
  type PeriodState,
} from "@/components/intelligence/IntelligenceUi";
import { formatMoney, type ProfitabilityResult, type SalesResult } from "@/lib/intelligence";

type OrderTypeRow = SalesResult["sales"]["by_order_type"][number];
type ProgrammeRow = SalesResult["sales"]["by_programme"][number];
type TopItemRow = SalesResult["top_items"][number];

// Phase 27 — sales and profitability intelligence. Sales, cash and estimated
// margin are separate measures and are never combined into a profit figure.

export default function AdminSalesInsightPage() {
  const { user } = useAuth();
  const permissions = user?.permissions ?? [];
  const canViewProfitability = hasAnyPermission(permissions, ["business_intelligence.profitability.view"], user?.roles);

  const [period, setPeriod] = useState<PeriodState>({ preset: "this_month", from: "", to: "" });
  const [sales, setSales] = useState<SalesResult | null>(null);
  const [profitability, setProfitability] = useState<ProfitabilityResult | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const params = periodParams(period);
      const salesResponse = await api.get("/admin/intelligence/sales", { params });
      setSales(salesResponse.data.data ?? null);
      if (canViewProfitability) {
        const marginResponse = await api.get("/admin/intelligence/profitability", { params });
        setProfitability(marginResponse.data.data ?? null);
      }
    } catch (cause) {
      setError(apiMessage(cause, "Sales intelligence could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [period, canViewProfitability]);

  useEffect(() => {
    void load();
  }, [load]);

  const currency = sales?.currency ?? "GHS";

  // Each breakdown arrives complete in one response, so the shared table sorts and pages it.
  const orderTypeColumns: DataTableColumn<OrderTypeRow>[] = [
    {
      key: "order_type",
      label: "Order type",
      cardTitle: true,
      sortValue: (row) => row.order_type,
      sortType: "text",
      render: (row) => <span className="font-medium">{row.order_type}</span>,
    },
    {
      key: "orders",
      label: "Orders",
      align: "right",
      sortValue: (row) => row.orders,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.orders}</span>,
    },
    {
      key: "value",
      label: "Value",
      align: "right",
      sortValue: (row) => row.value,
      sortType: "currency",
      render: (row) => <span className="tabular-nums">{formatMoney(row.value, currency)}</span>,
    },
  ];

  const programmeColumns: DataTableColumn<ProgrammeRow>[] = [
    {
      key: "programme",
      label: "Programme",
      cardTitle: true,
      sortValue: (row) => row.programme,
      sortType: "text",
      render: (row) => <span className="font-medium">{row.programme}</span>,
    },
    {
      key: "orders",
      label: "Orders",
      align: "right",
      sortValue: (row) => row.orders,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.orders}</span>,
    },
    {
      key: "value",
      label: "Value",
      align: "right",
      sortValue: (row) => row.value,
      sortType: "currency",
      render: (row) => <span className="tabular-nums">{formatMoney(row.value, currency)}</span>,
    },
  ];

  const topItemColumns: DataTableColumn<TopItemRow>[] = [
    {
      key: "item",
      label: "Item",
      cardTitle: true,
      sortValue: (row) => row.name,
      sortType: "text",
      render: (row) => <span className="font-medium">{row.name}</span>,
    },
    {
      key: "quantity",
      label: "Quantity",
      align: "right",
      sortValue: (row) => row.quantity,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.quantity}</span>,
    },
    {
      key: "revenue",
      label: "Revenue",
      align: "right",
      sortValue: (row) => row.revenue,
      sortType: "currency",
      render: (row) => <span className="tabular-nums">{formatMoney(row.revenue, currency)}</span>,
    },
  ];

  return (
    <div>
      <PageHeader
        title="Sales intelligence"
        subtitle="Order value, commercial documents and cash receipts for the selected period. Each measure keeps its own definition."
        actions={
          <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading}>
            {loading ? <Loader2 className="h-4 w-4 animate-spin" /> : <RefreshCw className="h-4 w-4" />} Refresh
          </button>
        }
      />

      <ErrorBanner message={error} />
      <PeriodControls value={period} onChange={setPeriod} />

      {loading && !sales ? <LoadingState label="Reading sales records…" /> : null}

      {sales && (
        <>
          <WarningsPanel warnings={sales.warnings} />

          <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard label="Orders" value={sales.sales.orders} hint={sales.period.label} />
            <StatCard label="Order value" value={formatMoney(sales.sales.order_value, currency)} hint={`Average ${formatMoney(sales.sales.average_order_value, currency)}`} />
            <StatCard label="Cash received" value={formatMoney(sales.cash.receipts.value, currency)} hint={`${sales.cash.receipts.count} payments`} tone="success" />
            <StatCard label="Refunds" value={formatMoney(sales.cash.refunds.value, currency)} hint={`${sales.cash.refunds.count} confirmed refunds`} tone="warning" />
          </div>

          <div className="mb-4 grid gap-4 lg:grid-cols-2">
            <Panel>
              <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">By order type</h2>
              <DataTable
                columns={orderTypeColumns}
                rows={sales.sales.by_order_type}
                rowKey={(row) => row.order_type}
                caption="Orders by order type"
                emptyLabel="No orders recorded for this period."
                defaultPageSize={DEFAULT_PAGE_SIZE}
              />
            </Panel>

            <Panel>
              <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">By programme</h2>
              <DataTable
                columns={programmeColumns}
                rows={sales.sales.by_programme}
                rowKey={(row) => row.programme}
                caption="Orders by programme"
                emptyLabel="No programme orders recorded for this period."
                defaultPageSize={DEFAULT_PAGE_SIZE}
              />
            </Panel>
          </div>

          <Panel className="mb-4">
            <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Commercial documents and cash</h2>
            <div className="grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
              <Metric label={`Quotations (${sales.commercial_documents.quotations.count})`} value={formatMoney(sales.commercial_documents.quotations.value, currency)} />
              <Metric label={`Invoices (${sales.commercial_documents.invoices.count})`} value={formatMoney(sales.commercial_documents.invoices.value, currency)} />
              <Metric label={`Credit notes (${sales.commercial_documents.credit_notes.count})`} value={formatMoney(sales.commercial_documents.credit_notes.value, currency)} />
            </div>
            <p className="mt-2 text-xs text-[var(--color-text-secondary)]">
              An invoice is not proof of payment. Receipts are cash received, not recognised revenue.
            </p>
            {sales.cash.outstanding_receivables.length > 0 && (
              <div className="mt-3 grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
                {sales.cash.outstanding_receivables.map((row) => (
                  <Metric key={row.currency} label={`Outstanding ${row.currency}`} value={formatMoney(row.outstanding, row.currency)} />
                ))}
              </div>
            )}
          </Panel>

          <Panel className="mb-4">
            <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Top selling items</h2>
            <DataTable
              columns={topItemColumns}
              rows={sales.top_items}
              rowKey={(row) => row.name}
              caption="Top selling items"
              emptyLabel="No item sales recorded for this period."
              defaultPageSize={DEFAULT_PAGE_SIZE}
            />
          </Panel>

          {canViewProfitability && profitability && (
            <Panel className="mb-4">
              <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Estimated gross margin</h2>
              <WarningsPanel warnings={profitability.warnings} />
              <div className="grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
                <Metric label="Order value" value={formatMoney(profitability.profitability.order_value, profitability.currency)} />
                <Metric label="Estimated food cost" value={formatMoney(profitability.profitability.estimated_food_cost, profitability.currency)} />
                <Metric label="Estimated gross margin" value={formatMoney(profitability.profitability.estimated_gross_margin, profitability.currency)} />
                <Metric
                  label="Cost coverage"
                  value={profitability.profitability.cost_coverage_percentage === null ? "—" : `${profitability.profitability.cost_coverage_percentage}%`}
                />
              </div>
              <p className="mt-2 text-xs text-[var(--color-text-secondary)]">{profitability.profitability.net_profit_reason}</p>
            </Panel>
          )}

          <DefinitionList items={sales.definitions} />
        </>
      )}
    </div>
  );
}
