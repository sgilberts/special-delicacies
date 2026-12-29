import { useCallback, useEffect, useState } from "react";
import { RefreshCw, ShieldCheck } from "lucide-react";
import api from "@/lib/api";
import DataTable, { type DataTableColumn, type DataTableServer } from "@/components/ui/DataTable";
import { DEFAULT_PAGE_SIZE, serverSortParams, type PageSizeOption, type SortState } from "@/lib/tableModel";
import {
  MOVEMENT_TYPE_OPTIONS,
  apiMessage,
  directionSign,
  directionTone,
  formatDate,
  formatDateTime,
  formatQuantity,
  humanize,
  statusTone,
  type OnHandRow,
  type PageMeta,
  type StockBatchRow,
  type StockCategory,
  type StockLocation,
  type StockMovementRow,
} from "@/lib/inventory";
import {
  ErrorBanner,
  LoadingState,
  PageHeader,
  Panel,
  StatusPill,
  Tabs,
  buttonPrimary,
  buttonSecondary,
  inputClass,
} from "@/components/inventory/InventoryUi";

type TabKey = "on-hand" | "low-stock" | "movements" | "batches" | "wastage" | "balance";

interface WastageRow {
  id: number;
  reference: string;
  item: { sku: string; name: string } | null;
  location: string | null;
  batch: string | null;
  movement_type: string;
  quantity: string;
  unit: string | null;
  base_quantity: string;
  reason: string | null;
  actor: string | null;
  occurred_at: string | null;
}

interface BalanceMismatchRow {
  item: string | null;
  item_name: string | null;
  location: string | null;
  batch_id: number | null;
  stored_quantity: string;
  ledger_quantity: string;
}

interface ReportRows {
  "on-hand": OnHandRow[];
  "low-stock": OnHandRow[];
  movements: StockMovementRow[];
  batches: StockBatchRow[];
  wastage: WastageRow[];
}

const EMPTY_ROWS: ReportRows = { "on-hand": [], "low-stock": [], movements: [], batches: [], wastage: [] };

const REPORT_ENDPOINTS: Record<keyof ReportRows, string> = {
  "on-hand": "/admin/inventory/reports/stock-on-hand",
  "low-stock": "/admin/inventory/reports/low-stock",
  movements: "/admin/inventory/reports/movements",
  batches: "/admin/inventory/reports/batches",
  wastage: "/admin/inventory/reports/wastage",
};

// Sort keys match the whitelists in InventoryReportService; columns resolved
// from a relation or computed per row carry no sortValue.
const ON_HAND_COLUMNS: DataTableColumn<OnHandRow>[] = [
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
    key: "category",
    label: "Category",
    hideBelow: "lg",
    sortValue: (row) => row.category,
    sortType: "text",
    render: (row) => row.category,
  },
  {
    key: "location",
    label: "Location",
    sortValue: (row) => row.location,
    sortType: "text",
    render: (row) => row.location,
  },
  {
    key: "quantity",
    label: "On hand",
    align: "right",
    sortValue: (row) => row.quantity,
    sortType: "number",
    render: (row) => (
      <span className={row.low_stock ? "font-semibold text-[var(--color-warning)]" : "font-semibold"}>{formatQuantity(row.quantity, row.unit)}</span>
    ),
  },
  {
    key: "minimum",
    label: "Minimum",
    align: "right",
    sortValue: (row) => row.minimum,
    sortType: "number",
    render: (row) => formatQuantity(row.minimum, row.unit),
  },
  {
    key: "last_movement_at",
    label: "Last movement",
    hideBelow: "md",
    cellClassName: "text-xs",
    sortValue: (row) => row.last_movement_at,
    sortType: "date",
    render: (row) => formatDateTime(row.last_movement_at),
  },
];

const MOVEMENT_COLUMNS: DataTableColumn<StockMovementRow>[] = [
  {
    key: "occurred_at",
    label: "When",
    cellClassName: "whitespace-nowrap text-xs",
    sortValue: (row) => row.occurred_at,
    sortType: "date",
    render: (row) => formatDateTime(row.occurred_at),
  },
  {
    key: "reference",
    label: "Reference",
    cardTitle: true,
    cellClassName: "font-mono text-xs",
    sortValue: (row) => row.reference,
    sortType: "reference",
    render: (row) => row.reference,
  },
  {
    key: "item",
    label: "Item",
    render: (row) => row.item?.name ?? "—",
  },
  {
    key: "movement_type",
    label: "Type",
    sortValue: (row) => row.movement_type,
    sortType: "status",
    render: (row) => <StatusPill label={row.movement_label} tone={directionTone(row.direction)} />,
  },
  {
    key: "location",
    label: "Location",
    hideBelow: "md",
    render: (row) => row.location ?? "—",
  },
  {
    key: "quantity",
    label: "Quantity",
    align: "right",
    cellClassName: "font-semibold",
    sortValue: (row) => row.quantity,
    sortType: "number",
    render: (row) => `${directionSign(row.direction)}${formatQuantity(row.quantity, row.unit)}`,
  },
  {
    key: "actor",
    label: "By",
    hideBelow: "lg",
    cellClassName: "text-xs",
    render: (row) => row.actor ?? "—",
  },
];

const BATCH_COLUMNS: DataTableColumn<StockBatchRow>[] = [
  {
    key: "batch_reference",
    label: "Batch",
    cardTitle: true,
    cellClassName: "font-mono text-xs",
    sortValue: (row) => row.batch_reference,
    sortType: "reference",
    render: (row) => row.batch_reference,
  },
  {
    key: "item",
    label: "Item",
    render: (row) => row.item?.name ?? "—",
  },
  {
    key: "location",
    label: "Location",
    hideBelow: "md",
    render: (row) => row.location ?? "—",
  },
  {
    key: "received_at",
    label: "Received",
    hideBelow: "lg",
    cellClassName: "text-xs",
    sortValue: (row) => row.received_at,
    sortType: "date",
    render: (row) => formatDate(row.received_at),
  },
  {
    key: "expiry_date",
    label: "Expiry",
    cellClassName: "text-xs",
    sortValue: (row) => row.expiry_date,
    sortType: "date",
    render: (row) => formatDate(row.expiry_date),
  },
  {
    key: "remaining_quantity",
    label: "Remaining",
    align: "right",
    cellClassName: "font-semibold",
    sortValue: (row) => row.remaining_quantity,
    sortType: "number",
    render: (row) => formatQuantity(row.remaining_quantity),
  },
  {
    key: "status",
    label: "Status",
    render: (row) => <StatusPill label={humanize(row.status)} tone={statusTone(row.status)} />,
  },
];

const WASTAGE_COLUMNS: DataTableColumn<WastageRow>[] = [
  {
    key: "occurred_at",
    label: "When",
    cellClassName: "whitespace-nowrap text-xs",
    sortValue: (row) => row.occurred_at,
    sortType: "date",
    render: (row) => formatDateTime(row.occurred_at),
  },
  {
    key: "reference",
    label: "Reference",
    cardTitle: true,
    cellClassName: "font-mono text-xs",
    sortValue: (row) => row.reference,
    sortType: "reference",
    render: (row) => row.reference,
  },
  {
    key: "item",
    label: "Item",
    render: (row) => row.item?.name ?? "—",
  },
  {
    key: "movement_type",
    label: "Type",
    sortValue: (row) => row.movement_type,
    sortType: "status",
    render: (row) => <StatusPill label={humanize(row.movement_type)} tone="danger" />,
  },
  {
    key: "location",
    label: "Location",
    hideBelow: "md",
    render: (row) => row.location ?? "—",
  },
  {
    key: "quantity",
    label: "Quantity",
    align: "right",
    cellClassName: "font-semibold",
    sortValue: (row) => row.quantity,
    sortType: "number",
    render: (row) => formatQuantity(row.quantity, row.unit),
  },
  {
    key: "reason",
    label: "Reason",
    hideBelow: "lg",
    cellClassName: "max-w-[16rem] text-xs",
    sortValue: (row) => row.reason,
    sortType: "text",
    render: (row) => row.reason ?? "—",
  },
];

const MISMATCH_COLUMNS: DataTableColumn<BalanceMismatchRow>[] = [
  {
    key: "item",
    label: "Item",
    cardTitle: true,
    sortValue: (row) => row.item_name,
    sortType: "text",
    render: (row) => (
      <>
        <span className="font-semibold">{row.item_name ?? "—"}</span>
        <span className="block text-xs text-[var(--color-text-secondary)]">{row.item ?? "—"}</span>
      </>
    ),
  },
  {
    key: "location",
    label: "Location",
    sortValue: (row) => row.location,
    sortType: "text",
    render: (row) => row.location ?? "—",
  },
  {
    key: "batch_id",
    label: "Batch",
    hideBelow: "sm",
    sortValue: (row) => row.batch_id,
    sortType: "number",
    render: (row) => row.batch_id === null ? "—" : `#${row.batch_id}`,
  },
  {
    key: "ledger_quantity",
    label: "Ledger",
    align: "right",
    sortValue: (row) => row.ledger_quantity,
    sortType: "number",
    render: (row) => formatQuantity(row.ledger_quantity),
  },
  {
    key: "stored_quantity",
    label: "Derived",
    align: "right",
    sortValue: (row) => row.stored_quantity,
    sortType: "number",
    render: (row) => formatQuantity(row.stored_quantity),
  },
];

export default function AdminInventoryReportsPage() {
  const [tab, setTab] = useState<TabKey>("on-hand");
  const [locations, setLocations] = useState<StockLocation[]>([]);
  const [categories, setCategories] = useState<StockCategory[]>([]);

  const [rows, setRows] = useState<ReportRows>(EMPTY_ROWS);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState<PageSizeOption>(DEFAULT_PAGE_SIZE);
  const [sort, setSort] = useState<SortState>(null);
  const [filters, setFilters] = useState({ search: "", location_id: "", category_id: "", movement_type: "", from: "", to: "", batch_status: "" });
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [wastageTotals, setWastageTotals] = useState<Record<string, string>>({});
  const [balance, setBalance] = useState<{ consistent: boolean; mismatches: BalanceMismatchRow[] } | null>(null);

  useEffect(() => {
    Promise.all([
      api.get<{ data: StockLocation[] }>("/admin/inventory/catalogue/locations"),
      api.get<{ data: StockCategory[] }>("/admin/inventory/catalogue/categories"),
    ])
      .then(([locationResponse, categoryResponse]) => {
        setLocations(locationResponse.data.data);
        setCategories(categoryResponse.data.data);
      })
      .catch(() => undefined);
  }, []);

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      if (tab === "balance") {
        const response = await api.get<{ data: { consistent: boolean; mismatches: BalanceMismatchRow[] } }>("/admin/inventory/reports/balance-check");
        setBalance(response.data.data);
        setMeta(null);
        return;
      }

      const params: Record<string, string | number> = { page, per_page: pageSize, ...serverSortParams(sort) };
      if (filters.search) params.search = filters.search;
      if (filters.location_id) params.location_id = filters.location_id;
      if (filters.category_id && (tab === "on-hand" || tab === "low-stock")) params.category_id = filters.category_id;
      if (filters.movement_type && tab === "movements") params.movement_type = filters.movement_type;
      if (filters.from && (tab === "movements" || tab === "wastage")) params.from = filters.from;
      if (filters.to && (tab === "movements" || tab === "wastage")) params.to = filters.to;
      if (filters.batch_status && tab === "batches") params.status = filters.batch_status;

      const response = await api.get<{ data: ReportRows[typeof tab]; meta: PageMeta; totals_by_item?: Record<string, string> }>(REPORT_ENDPOINTS[tab], { params });
      setRows((previous) => ({ ...previous, [tab]: response.data.data }));
      setMeta(response.data.meta);
      setWastageTotals(response.data.totals_by_item ?? {});
    } catch (requestError) {
      setError(apiMessage(requestError, "The inventory report could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [tab, page, pageSize, sort, filters]);

  useEffect(() => {
    void load();
  }, [load]);

  const switchTab = (next: TabKey) => {
    setTab(next);
    setPage(1);
    setSort(null);
    if (next !== tab) setMeta(null);
    setError("");
  };

  const server: DataTableServer = {
    page,
    pageCount: meta?.last_page ?? 1,
    total: meta?.total ?? 0,
    pageSize,
    sort,
    onPage: setPage,
    onPageSizeChange: (size) => {
      setPageSize(size);
      setPage(1);
    },
    onSort: (next) => {
      setSort(next);
      setPage(1);
    },
    busy: loading,
  };

  return (
    <div>
      <PageHeader
        title="Inventory reports"
        subtitle="Operational quantities only. No stock valuation or financial statement is produced."
        actions={
          <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading}>
            <RefreshCw className={`h-4 w-4 ${loading ? "animate-spin" : ""}`} /> Refresh
          </button>
        }
      />

      <Tabs
        tabs={[
          { key: "on-hand", label: "Stock on hand" },
          { key: "low-stock", label: "Low stock" },
          { key: "movements", label: "Movements" },
          { key: "batches", label: "Batches & expiry" },
          { key: "wastage", label: "Wastage" },
          { key: "balance", label: "Balance check" },
        ]}
        active={tab}
        onChange={switchTab}
      />

      <ErrorBanner message={error} />

      <Panel>
        {tab !== "balance" && (
          <div className="mb-4 grid gap-2 sm:grid-cols-2 lg:grid-cols-5">
            {(tab === "on-hand" || tab === "low-stock" || tab === "movements") && (
              <input
                className={inputClass}
                placeholder="Search item or reference"
                value={filters.search}
                onChange={(event) => {
                  setPage(1);
                  setFilters({ ...filters, search: event.target.value });
                }}
              />
            )}
            <select
              className={inputClass}
              value={filters.location_id}
              onChange={(event) => {
                setPage(1);
                setFilters({ ...filters, location_id: event.target.value });
              }}
            >
              <option value="">All locations</option>
              {locations.map((location) => (
                <option key={location.id} value={location.id}>
                  {location.name}
                </option>
              ))}
            </select>
            {(tab === "on-hand" || tab === "low-stock") && (
              <select
                className={inputClass}
                value={filters.category_id}
                onChange={(event) => {
                  setPage(1);
                  setFilters({ ...filters, category_id: event.target.value });
                }}
              >
                <option value="">All categories</option>
                {categories.map((category) => (
                  <option key={category.id} value={category.id}>
                    {category.name}
                  </option>
                ))}
              </select>
            )}
            {tab === "movements" && (
              <select
                className={inputClass}
                value={filters.movement_type}
                onChange={(event) => {
                  setPage(1);
                  setFilters({ ...filters, movement_type: event.target.value });
                }}
              >
                {MOVEMENT_TYPE_OPTIONS.map((option) => (
                  <option key={option.value} value={option.value}>
                    {option.label}
                  </option>
                ))}
              </select>
            )}
            {tab === "batches" && (
              <select
                className={inputClass}
                value={filters.batch_status}
                onChange={(event) => {
                  setPage(1);
                  setFilters({ ...filters, batch_status: event.target.value });
                }}
              >
                <option value="">All batches</option>
                <option value="expiring">Expiring soon</option>
                <option value="expired">Expired</option>
              </select>
            )}
            {(tab === "movements" || tab === "wastage") && (
              <>
                <input type="date" className={inputClass} value={filters.from} onChange={(event) => { setPage(1); setFilters({ ...filters, from: event.target.value }); }} aria-label="Occurred from" />
                <input type="date" className={inputClass} value={filters.to} onChange={(event) => { setPage(1); setFilters({ ...filters, to: event.target.value }); }} aria-label="Occurred to" />
              </>
            )}
          </div>
        )}

        {tab === "balance" ? (
          loading ? (
            <LoadingState />
          ) : (
            <div>
              <div className="mb-4 flex items-center gap-2">
                <ShieldCheck className={`h-5 w-5 ${balance?.consistent ? "text-[var(--color-success)]" : "text-[var(--color-danger)]"}`} />
                <p className="text-sm font-semibold text-[var(--color-text)]">
                  {balance?.consistent ? "Every derived balance agrees with the ledger." : `${balance?.mismatches.length ?? 0} balance(s) disagree with the ledger.`}
                </p>
              </div>
              {!balance?.consistent && (
                <DataTable
                  columns={MISMATCH_COLUMNS}
                  rows={balance?.mismatches ?? []}
                  rowKey={(row, index) => `${row.item}-${row.location}-${row.batch_id ?? index}`}
                  caption="Balances that disagree with the ledger"
                  density="compact"
                  emptyLabel="No mismatched balance to show."
                />
              )}
              <p className="mt-3 text-xs text-[var(--color-text-secondary)]">
                A derived balance can be rebuilt from the ledger by an administrator. Rebuilding never changes a movement.
              </p>
            </div>
          )
        ) : tab === "on-hand" || tab === "low-stock" ? (
          <DataTable
            columns={ON_HAND_COLUMNS}
            rows={rows[tab]}
            rowKey={(row) => `${row.item_id}-${row.location_id}`}
            caption={tab === "low-stock" ? "Low stock by item and location" : "Stock on hand by item and location"}
            density="compact"
            key={tab}
            loading={loading}
            server={server}
            emptyLabel="No record matches these filters."
          />
        ) : tab === "movements" ? (
          <DataTable
            columns={MOVEMENT_COLUMNS}
            rows={rows.movements}
            rowKey={(row) => row.id}
            caption="Stock movements"
            density="compact"
            key={tab}
            loading={loading}
            server={server}
            emptyLabel="No record matches these filters."
          />
        ) : tab === "batches" ? (
          <DataTable
            columns={BATCH_COLUMNS}
            rows={rows.batches}
            rowKey={(row) => row.id}
            caption="Stock batches and expiry dates"
            density="compact"
            key={tab}
            loading={loading}
            server={server}
            emptyLabel="No record matches these filters."
          />
        ) : (
          <DataTable
            columns={WASTAGE_COLUMNS}
            rows={rows.wastage}
            rowKey={(row) => row.id}
            caption="Wastage and spoilage movements"
            density="compact"
            key={tab}
            loading={loading}
            server={server}
            footer={
              Object.keys(wastageTotals).length > 0 ? (
                <div className="mt-3 flex flex-wrap items-center gap-2">
                  <span className="text-xs font-semibold text-[var(--color-text-secondary)]">Total for these filters</span>
                  {Object.entries(wastageTotals).map(([sku, quantity]) => (
                    <span key={sku} className="rounded-full bg-[var(--color-surface-secondary)] px-3 py-1 text-xs font-semibold text-[var(--color-text)]">
                      {sku}: {quantity}
                    </span>
                  ))}
                </div>
              ) : null
            }
            emptyLabel="No record matches these filters."
          />
        )}
      </Panel>

      {tab === "balance" && (
        <div className="mt-4">
          <button type="button" className={buttonPrimary} onClick={() => void load()} disabled={loading}>
            Re-run balance check
          </button>
        </div>
      )}
    </div>
  );
}
