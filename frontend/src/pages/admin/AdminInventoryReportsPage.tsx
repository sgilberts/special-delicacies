import { useCallback, useEffect, useState } from "react";
import { RefreshCw, ShieldCheck } from "lucide-react";
import api from "@/lib/api";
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
  EmptyState,
  ErrorBanner,
  LoadingState,
  PageHeader,
  Pager,
  Panel,
  StatusPill,
  TableShell,
  Tabs,
  Td,
  Th,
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

export default function AdminInventoryReportsPage() {
  const [tab, setTab] = useState<TabKey>("on-hand");
  const [locations, setLocations] = useState<StockLocation[]>([]);
  const [categories, setCategories] = useState<StockCategory[]>([]);

  const [rows, setRows] = useState<Record<TabKey, unknown[]>>({ "on-hand": [], "low-stock": [], movements: [], batches: [], wastage: [], balance: [] });
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [page, setPage] = useState(1);
  const [filters, setFilters] = useState({ search: "", location_id: "", category_id: "", movement_type: "", from: "", to: "", batch_status: "" });
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [wastageTotals, setWastageTotals] = useState<Record<string, string>>({});
  const [balance, setBalance] = useState<{ consistent: boolean; mismatches: unknown[] } | null>(null);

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
        const response = await api.get<{ data: { consistent: boolean; mismatches: unknown[] } }>("/admin/inventory/reports/balance-check");
        setBalance(response.data.data);
        setMeta(null);
        return;
      }

      const endpoint =
        tab === "on-hand"
          ? "/admin/inventory/reports/stock-on-hand"
          : tab === "low-stock"
            ? "/admin/inventory/reports/low-stock"
            : tab === "movements"
              ? "/admin/inventory/reports/movements"
              : tab === "batches"
                ? "/admin/inventory/reports/batches"
                : "/admin/inventory/reports/wastage";

      const params: Record<string, string | number> = { page, per_page: 25 };
      if (filters.search) params.search = filters.search;
      if (filters.location_id) params.location_id = filters.location_id;
      if (filters.category_id && (tab === "on-hand" || tab === "low-stock")) params.category_id = filters.category_id;
      if (filters.movement_type && tab === "movements") params.movement_type = filters.movement_type;
      if (filters.from && (tab === "movements" || tab === "wastage")) params.from = filters.from;
      if (filters.to && (tab === "movements" || tab === "wastage")) params.to = filters.to;
      if (filters.batch_status && tab === "batches") params.status = filters.batch_status;

      const response = await api.get<{ data: unknown[]; meta: PageMeta; totals_by_item?: Record<string, string> }>(endpoint, { params });
      setRows((previous) => ({ ...previous, [tab]: response.data.data }));
      setMeta(response.data.meta);
      setWastageTotals(response.data.totals_by_item ?? {});
    } catch (requestError) {
      setError(apiMessage(requestError, "The inventory report could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [tab, page, filters]);

  useEffect(() => {
    void load();
  }, [load]);

  const switchTab = (next: TabKey) => {
    setTab(next);
    setPage(1);
    setError("");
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
                <input type="date" className={inputClass} value={filters.from} onChange={(event) => setFilters({ ...filters, from: event.target.value })} />
                <input type="date" className={inputClass} value={filters.to} onChange={(event) => setFilters({ ...filters, to: event.target.value })} />
              </>
            )}
          </div>
        )}

        {loading ? (
          <LoadingState />
        ) : tab === "balance" ? (
          <div>
            <div className="mb-4 flex items-center gap-2">
              <ShieldCheck className={`h-5 w-5 ${balance?.consistent ? "text-[var(--color-success)]" : "text-[var(--color-danger)]"}`} />
              <p className="text-sm font-semibold text-[var(--color-text)]">
                {balance?.consistent ? "Every derived balance agrees with the ledger." : `${balance?.mismatches.length ?? 0} balance(s) disagree with the ledger.`}
              </p>
            </div>
            {!balance?.consistent && (
              <TableShell>
                <thead>
                  <tr>
                    <Th>Item</Th>
                    <Th>Location</Th>
                    <Th className="text-right">Ledger</Th>
                    <Th className="text-right">Derived</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {(balance?.mismatches ?? []).map((mismatch, index) => {
                    const row = mismatch as Record<string, unknown>;
                    return (
                      <tr key={index}>
                        <Td>{String(row.item_id ?? row.sku ?? "—")}</Td>
                        <Td>{String(row.location_id ?? "—")}</Td>
                        <Td className="text-right">{String(row.ledger_quantity ?? "—")}</Td>
                        <Td className="text-right">{String(row.balance_quantity ?? "—")}</Td>
                      </tr>
                    );
                  })}
                </tbody>
              </TableShell>
            )}
            <p className="mt-3 text-xs text-[var(--color-text-secondary)]">
              A derived balance can be rebuilt from the ledger by an administrator. Rebuilding never changes a movement.
            </p>
          </div>
        ) : rows[tab].length === 0 ? (
          <EmptyState message="No record matches these filters." />
        ) : (
          <>
            {tab === "on-hand" || tab === "low-stock" ? (
              <TableShell>
                <thead>
                  <tr>
                    <Th>Item</Th>
                    <Th>Category</Th>
                    <Th>Location</Th>
                    <Th className="text-right">On hand</Th>
                    <Th className="text-right">Minimum</Th>
                    <Th>Last movement</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {(rows[tab] as OnHandRow[]).map((row) => (
                    <tr key={`${row.item_id}-${row.location_id}`}>
                      <Td>
                        <span className="font-semibold">{row.item}</span>
                        <span className="block text-xs text-[var(--color-text-secondary)]">{row.sku}</span>
                      </Td>
                      <Td>{row.category}</Td>
                      <Td>{row.location}</Td>
                      <Td className={`text-right font-semibold ${row.low_stock ? "text-[var(--color-warning)]" : ""}`}>{formatQuantity(row.quantity, row.unit)}</Td>
                      <Td className="text-right">{formatQuantity(row.minimum, row.unit)}</Td>
                      <Td className="text-xs">{formatDateTime(row.last_movement_at)}</Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            ) : tab === "movements" ? (
              <TableShell>
                <thead>
                  <tr>
                    <Th>When</Th>
                    <Th>Reference</Th>
                    <Th>Item</Th>
                    <Th>Type</Th>
                    <Th>Location</Th>
                    <Th className="text-right">Quantity</Th>
                    <Th>By</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {(rows.movements as StockMovementRow[]).map((movement) => (
                    <tr key={movement.id}>
                      <Td className="whitespace-nowrap text-xs">{formatDateTime(movement.occurred_at)}</Td>
                      <Td className="font-mono text-xs">{movement.reference}</Td>
                      <Td>{movement.item?.name ?? "—"}</Td>
                      <Td>
                        <StatusPill label={movement.movement_label} tone={directionTone(movement.direction)} />
                      </Td>
                      <Td>{movement.location ?? "—"}</Td>
                      <Td className="text-right font-semibold">
                        {directionSign(movement.direction)}
                        {formatQuantity(movement.quantity, movement.unit)}
                      </Td>
                      <Td className="text-xs">{movement.actor ?? "—"}</Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            ) : tab === "batches" ? (
              <TableShell>
                <thead>
                  <tr>
                    <Th>Batch</Th>
                    <Th>Item</Th>
                    <Th>Location</Th>
                    <Th>Received</Th>
                    <Th>Expiry</Th>
                    <Th className="text-right">Remaining</Th>
                    <Th>Status</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {(rows.batches as StockBatchRow[]).map((batch) => (
                    <tr key={batch.id}>
                      <Td className="font-mono text-xs">{batch.batch_reference}</Td>
                      <Td>{batch.item?.name ?? "—"}</Td>
                      <Td>{batch.location ?? "—"}</Td>
                      <Td className="text-xs">{formatDate(batch.received_at)}</Td>
                      <Td className="text-xs">{formatDate(batch.expiry_date)}</Td>
                      <Td className="text-right font-semibold">{formatQuantity(batch.remaining_quantity)}</Td>
                      <Td>
                        <StatusPill label={humanize(batch.status)} tone={statusTone(batch.status)} />
                      </Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            ) : (
              <>
                {Object.keys(wastageTotals).length > 0 && (
                  <div className="mb-3 flex flex-wrap gap-2">
                    {Object.entries(wastageTotals).map(([sku, quantity]) => (
                      <span key={sku} className="rounded-full bg-[var(--color-surface-secondary)] px-3 py-1 text-xs font-semibold text-[var(--color-text)]">
                        {sku}: {quantity}
                      </span>
                    ))}
                  </div>
                )}
                <TableShell>
                  <thead>
                    <tr>
                      <Th>When</Th>
                      <Th>Reference</Th>
                      <Th>Item</Th>
                      <Th>Type</Th>
                      <Th>Location</Th>
                      <Th className="text-right">Quantity</Th>
                      <Th>Reason</Th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-[var(--color-border)]">
                    {(rows.wastage as WastageRow[]).map((row) => (
                      <tr key={row.id}>
                        <Td className="whitespace-nowrap text-xs">{formatDateTime(row.occurred_at)}</Td>
                        <Td className="font-mono text-xs">{row.reference}</Td>
                        <Td>{row.item?.name ?? "—"}</Td>
                        <Td>
                          <StatusPill label={humanize(row.movement_type)} tone="danger" />
                        </Td>
                        <Td>{row.location ?? "—"}</Td>
                        <Td className="text-right font-semibold">{formatQuantity(row.quantity, row.unit)}</Td>
                        <Td className="max-w-[16rem] text-xs">{row.reason ?? "—"}</Td>
                      </tr>
                    ))}
                  </tbody>
                </TableShell>
              </>
            )}
            <Pager meta={meta} onPage={setPage} />
          </>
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
