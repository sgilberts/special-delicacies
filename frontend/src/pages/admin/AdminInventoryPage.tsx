import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { AlertTriangle, Boxes, CalendarClock, ClipboardCheck, RefreshCw } from "lucide-react";
import api from "@/lib/api";
import {
  apiMessage,
  formatDate,
  formatQuantity,
  type InventorySummary,
  type OnHandRow,
  type StockBatchRow,
} from "@/lib/inventory";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { DEFAULT_PAGE_SIZE } from "@/lib/tableModel";
import { ErrorBanner, LoadingState, PageHeader, Panel, StatCard, buttonSecondary } from "@/components/inventory/InventoryUi";

const QUICK_LINKS = [
  { to: "/admin/inventory/items", label: "Stock items", hint: "Catalogue, units and locations" },
  { to: "/admin/inventory/operations", label: "Stock operations", hint: "Issue, adjust, transfer and wastage" },
  { to: "/admin/inventory/counts", label: "Stock counts", hint: "Count, submit and approve" },
  { to: "/admin/inventory/reports", label: "Inventory reports", hint: "On hand, batches and ledger" },
  { to: "/admin/suppliers", label: "Suppliers", hint: "Directory and activity" },
  { to: "/admin/procurement/requisitions", label: "Requisitions", hint: "Request and approve stock" },
  { to: "/admin/procurement/orders", label: "Purchase orders", hint: "Order and receive goods" },
  { to: "/admin/procurement/reports", label: "Procurement reports", hint: "Receipts, invoices and demand" },
];

// Both overview lists are loaded in one request, so the shared table sorts and pages them.
const lowStockColumns: DataTableColumn<OnHandRow>[] = [
  {
    key: "item",
    label: "Item",
    cardTitle: true,
    sortValue: (row) => row.item,
    sortType: "text",
    render: (row) => (
      <>
        <span className="font-semibold">{row.item}</span>
        <span className="block text-xs text-[var(--color-text-secondary)]">{row.sku}</span>
      </>
    ),
  },
  {
    key: "location",
    label: "Location",
    sortValue: (row) => row.location,
    sortType: "text",
    render: (row) => row.location,
  },
  {
    key: "on_hand",
    label: "On hand",
    align: "right",
    sortValue: (row) => row.quantity,
    sortType: "number",
    render: (row) => (
      <span className="tabular-nums font-semibold text-[var(--color-warning)]">{formatQuantity(row.quantity, row.unit)}</span>
    ),
  },
  {
    key: "minimum",
    label: "Minimum",
    align: "right",
    sortValue: (row) => row.minimum,
    sortType: "number",
    render: (row) => <span className="tabular-nums">{formatQuantity(row.minimum, row.unit)}</span>,
  },
];

const expiringColumns: DataTableColumn<StockBatchRow>[] = [
  {
    key: "batch",
    label: "Batch",
    cardTitle: true,
    sortValue: (batch) => batch.batch_reference,
    sortType: "reference",
    render: (batch) => <span className="font-semibold">{batch.batch_reference}</span>,
  },
  {
    key: "item",
    label: "Item",
    sortValue: (batch) => batch.item?.name ?? "",
    sortType: "text",
    render: (batch) => batch.item?.name ?? "—",
  },
  {
    key: "expiry",
    label: "Expiry",
    sortValue: (batch) => batch.expiry_date,
    sortType: "date",
    render: (batch) => formatDate(batch.expiry_date),
  },
  {
    key: "remaining",
    label: "Remaining",
    align: "right",
    sortValue: (batch) => batch.remaining_quantity,
    sortType: "number",
    render: (batch) => <span className="tabular-nums">{formatQuantity(batch.remaining_quantity)}</span>,
  },
];

export default function AdminInventoryPage() {
  const [summary, setSummary] = useState<InventorySummary | null>(null);
  const [lowStock, setLowStock] = useState<OnHandRow[]>([]);
  const [expiring, setExpiring] = useState<StockBatchRow[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const [summaryResponse, lowResponse, batchResponse] = await Promise.all([
        api.get<{ data: InventorySummary }>("/admin/inventory/summary"),
        api.get<{ data: OnHandRow[] }>("/admin/inventory/reports/low-stock", { params: { per_page: 8 } }),
        api.get<{ data: StockBatchRow[] }>("/admin/inventory/reports/batches", { params: { status: "expiring", per_page: 8 } }),
      ]);
      setSummary(summaryResponse.data.data);
      setLowStock(lowResponse.data.data);
      setExpiring(batchResponse.data.data);
    } catch (requestError) {
      setError(apiMessage(requestError, "The inventory overview could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  return (
    <div>
      <PageHeader
        title="Inventory"
        subtitle="Operational stock position. Quantities only — no valuation is calculated."
        actions={
          <Tooltip label="Reload the inventory position">
            <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading} aria-label="Refresh inventory">
              <RefreshCw className={`h-4 w-4 ${loading ? "animate-spin" : ""}`} /> Refresh
            </button>
          </Tooltip>
        }
      />

      <ErrorBanner message={error} />

      {loading && !summary ? (
        <LoadingState label="Loading inventory position…" />
      ) : (
        <>
          <div className="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
            <StatCard label="Active items" value={summary?.active_items ?? 0} tone="info" />
            <StatCard label="Low stock" value={summary?.low_stock_items ?? 0} hint="At or below the minimum" tone="warning" />
            <StatCard label="Expiring batches" value={summary?.expiring_batches ?? 0} tone="warning" />
            <StatCard label="Expired batches" value={summary?.expired_batches ?? 0} tone="danger" />
            <StatCard label="Pending counts" value={summary?.pending_counts ?? 0} tone="info" />
            <StatCard label="Movements today" value={summary?.movements_today ?? 0} tone="success" />
            <StatCard label="Active locations" value={summary?.active_locations ?? 0} tone="neutral" />
          </div>

          <div className="grid gap-4 lg:grid-cols-2">
            <Panel>
              <div className="mb-3 flex items-center gap-2">
                <AlertTriangle className="h-4 w-4 text-[var(--color-warning)]" />
                <h2 className="text-sm font-bold text-[var(--color-text)]">Low stock</h2>
              </div>
              <DataTable
                columns={lowStockColumns}
                rows={lowStock}
                rowKey={(row) => `${row.item_id}-${row.location_id}`}
                caption="Low stock items"
                loading={loading}
                emptyLabel="No item is at or below its minimum."
                defaultPageSize={DEFAULT_PAGE_SIZE}
              />
              <Link to="/admin/inventory/reports" className="mt-3 inline-block text-xs font-semibold text-[var(--color-accent)]">
                Open the full low-stock report →
              </Link>
            </Panel>

            <Panel>
              <div className="mb-3 flex items-center gap-2">
                <CalendarClock className="h-4 w-4 text-[var(--color-warning)]" />
                <h2 className="text-sm font-bold text-[var(--color-text)]">Expiring soon</h2>
              </div>
              <DataTable
                columns={expiringColumns}
                rows={expiring}
                rowKey={(batch) => batch.id}
                caption="Batches expiring soon"
                loading={loading}
                emptyLabel="No batch expires inside the operational window."
                defaultPageSize={DEFAULT_PAGE_SIZE}
              />
              <Link to="/admin/inventory/reports" className="mt-3 inline-block text-xs font-semibold text-[var(--color-accent)]">
                Inspect batches and expiry →
              </Link>
            </Panel>
          </div>

          <div className="mt-5">
            <div className="mb-3 flex items-center gap-2">
              <Boxes className="h-4 w-4 text-[var(--color-text-secondary)]" />
              <h2 className="text-sm font-bold text-[var(--color-text)]">Workspaces</h2>
            </div>
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
              {QUICK_LINKS.map((link) => (
                <Link
                  key={link.to}
                  to={link.to}
                  className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4 transition-colors hover:border-[var(--color-accent)]"
                >
                  <p className="text-sm font-bold text-[var(--color-text)]">{link.label}</p>
                  <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{link.hint}</p>
                </Link>
              ))}
            </div>
          </div>

          <Panel className="mt-5">
            <div className="flex items-start gap-3">
              <ClipboardCheck className="mt-0.5 h-4 w-4 text-[var(--color-text-secondary)]" />
              <p className="text-xs text-[var(--color-text-secondary)]">
                The stock ledger is append-only. Balances are derived from posted movements, stock counts snapshot the system quantity
                before counting, and approval is independent of counting. Phase 21 reports quantities only — no stock valuation, asset
                value or financial statement is produced.
              </p>
            </div>
          </Panel>
        </>
      )}
    </div>
  );
}
