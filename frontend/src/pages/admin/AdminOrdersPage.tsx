import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { Radio, RefreshCw, Search } from "lucide-react";
import api from "@/lib/api";
import type { OrderRecord } from "@/types/api";
import { formatCedis, getOrderStatusMeta } from "@/lib/hospitality";
import {
  EmptyState,
  ErrorBanner,
  LoadingState,
  PageHeader,
  Pager,
  Panel,
  StatCard,
  TableShell,
  Td,
  Th,
  buttonSecondary,
  inputClass,
} from "@/components/inventory/InventoryUi";
import type { PageMeta } from "@/lib/inventory";
import { useOrderOversightRealtime, type OrderStatusEvent } from "@/hooks/useOrderOversightRealtime";

const STATUS_FLOW = ["pending", "confirmed", "preparing", "ready", "out_for_delivery", "delivered", "completed", "cancelled"] as const;

interface OrderSummary {
  total_orders: number;
  counts: Record<string, number>;
  financials: { currency: string; order_value: string; paid_amount: string; outstanding_amount: string } | null;
}

interface OrderResponse {
  data: OrderRecord[];
  summary?: OrderSummary;
  meta?: { current_page: number; last_page: number; per_page: number; total: number };
}

function orderValue(order: OrderRecord): number {
  return Number(order.total ?? order.grand_total ?? order.total_amount ?? 0);
}

export default function AdminOrdersPage() {
  const [orders, setOrders] = useState<OrderRecord[]>([]);
  const [summary, setSummary] = useState<OrderSummary | null>(null);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const [search, setSearch] = useState("");
  const [statusFilter, setStatusFilter] = useState("all");
  const [page, setPage] = useState(1);
  const [lastEvent, setLastEvent] = useState<string>("");
  const [busyId, setBusyId] = useState<number | null>(null);

  const seenEvents = useRef<Set<string>>(new Set());
  const filters = useRef({ search: "", status: "all", page: 1 });
  filters.current = { search, status: statusFilter, page };

  const load = useCallback(async (options?: { silent?: boolean }) => {
    if (!options?.silent) setLoading(true);
    setError("");
    try {
      const params: Record<string, string | number> = { page: filters.current.page, per_page: 20 };
      if (filters.current.search.trim() !== "") params.search = filters.current.search.trim();
      if (filters.current.status !== "all") params.status = filters.current.status;
      const res = await api.get<OrderResponse>("/admin/orders", { params });
      setOrders(res.data.data ?? []);
      setSummary(res.data.summary ?? null);
      setMeta(res.data.meta ?? null);
    } catch {
      setError("Orders could not be loaded. The summary figures below are unavailable rather than zero.");
      setSummary(null);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    const timer = window.setTimeout(() => void load(), 250);
    return () => window.clearTimeout(timer);
  }, [search, statusFilter, page, load]);

  /** Counts and money only — the visible page keeps its state. */
  const refreshSummary = useCallback(async () => {
    try {
      const params: Record<string, string | number> = { page: 1, per_page: 1 };
      if (filters.current.search.trim() !== "") params.search = filters.current.search.trim();
      if (filters.current.status !== "all") params.status = filters.current.status;
      const res = await api.get<OrderResponse>("/admin/orders", { params });
      if (res.data.summary) setSummary(res.data.summary);
    } catch {
      // A summary refresh failure never blocks the operational change.
    }
  }, []);

  const mergeOrder = useCallback(
    (updated: OrderRecord) => {
      setOrders((current) => {
        const next = current.map((order) => (order.id === updated.id ? { ...order, ...updated } : order));
        if (filters.current.status !== "all" && updated.status !== filters.current.status) {
          return next.filter((order) => order.id !== updated.id);
        }
        return next;
      });
    },
    [],
  );

  const { live } = useOrderOversightRealtime(
    (event: OrderStatusEvent) => {
      if (seenEvents.current.has(event.event_id)) return;
      seenEvents.current.add(event.event_id);

      setOrders((current) =>
        current.map((order) =>
          order.id === event.order_id
            ? {
                ...order,
                status: event.status,
                payment_status: event.payment_status,
                updated_at: event.updated_at ?? order.updated_at,
              }
            : order,
        ),
      );
      setLastEvent(
        `${event.order_number} moved to ${event.status.replace(/_/g, " ")}${event.actor ? ` by ${event.actor}` : ""}${
          event.updated_at ? ` · ${new Date(event.updated_at).toLocaleTimeString()}` : ""
        }`,
      );
      void refreshSummary();
    },
    () => void load({ silent: true }),
  );

  // Without a connected socket the dashboard reconciles on a timer instead of
  // claiming to be live; search, filters and pagination are preserved.
  useEffect(() => {
    if (live) return;
    const timer = window.setInterval(() => void load({ silent: true }), 10_000);
    return () => window.clearInterval(timer);
  }, [live, load]);

  async function updateStatus(order: OrderRecord, status: string) {
    setBusyId(order.id);
    setError("");
    try {
      const res = await api.patch<{ data: OrderRecord }>(`/admin/orders/${order.id}/status`, { status });
      const updated = res.data.data;
      if (updated) {
        mergeOrder(updated);
        setLastEvent(`${updated.order_number} moved to ${status.replace(/_/g, " ")}`);
      }
      void refreshSummary();
    } catch (requestError) {
      const message =
        (requestError as { response?: { data?: { message?: string } } })?.response?.data?.message ??
        "The status could not be updated.";
      setError(message);
      // Re-read so the row never shows a status the server rejected.
      void load({ silent: true });
    } finally {
      setBusyId(null);
    }
  }

  const counts = summary?.counts ?? {};
  const money = summary?.financials;

  const cards = useMemo(
    () => [
      { label: "Total orders", value: summary?.total_orders ?? meta?.total ?? 0, hint: "Matching the current filters" },
      { label: "Pending", value: counts.pending ?? 0, hint: "Awaiting confirmation", tone: "warning" as const },
      { label: "Preparing", value: counts.preparing ?? 0, hint: "In the kitchen", tone: "info" as const },
      { label: "Ready", value: counts.ready ?? 0, hint: "Ready to serve or dispatch", tone: "info" as const },
      { label: "Completed", value: counts.completed ?? 0, hint: "Closed successfully", tone: "success" as const },
      { label: "Cancelled", value: counts.cancelled ?? 0, hint: "Cancelled orders", tone: "danger" as const },
    ],
    [summary, counts, meta],
  );

  return (
    <div className="space-y-5">
      <PageHeader
        title="Order Oversight"
        subtitle="Monitor and manage all dine-in, takeaway, and delivery orders."
        actions={
          <div className="flex items-center gap-2">
            <span className="hidden items-center gap-1.5 rounded-full border border-[var(--color-border)] px-2.5 py-1 text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)] sm:inline-flex">
              <Radio className={`h-3.5 w-3.5 ${live ? "text-emerald-500" : "text-[var(--color-text-secondary)]"}`} />
              {live ? "Live" : "Auto-refresh"}
            </span>
            <button type="button" onClick={() => void load()} className={buttonSecondary}>
              <RefreshCw className="h-4 w-4" /> Refresh
            </button>
          </div>
        }
      />

      <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-6">
        {cards.map((card) => (
          <StatCard key={card.label} label={card.label} value={card.value} hint={card.hint} tone={card.tone ?? "neutral"} />
        ))}
      </div>

      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <StatCard label="Order value" value={money ? formatCedis(money.order_value) : "—"} hint="Value of orders placed (cancelled excluded)" />
        <StatCard label="Paid" value={money ? formatCedis(money.paid_amount) : "—"} hint="Payment recorded as received" tone="success" />
        <StatCard label="Outstanding" value={money ? formatCedis(money.outstanding_amount) : "—"} hint="Order value not yet paid" tone="warning" />
      </div>
      {!money && (
        <p className="text-xs text-[var(--color-text-secondary)]">
          Monetary totals are only shown to staff with financial transaction visibility.
        </p>
      )}

      {error && <ErrorBanner message={error} />}
      {lastEvent && (
        <p role="status" aria-live="polite" className="rounded-xl border border-emerald-500/25 bg-emerald-500/10 px-3.5 py-2 text-xs font-semibold text-emerald-800 dark:text-emerald-200">
          {lastEvent}
        </p>
      )}

      <Panel>
        <div className="flex flex-col gap-3 border-b border-[var(--color-border)] pb-4 sm:flex-row sm:items-center sm:justify-between">
          <label className="relative w-full sm:max-w-xs">
            <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--color-text-secondary)]" />
            <input
              value={search}
              onChange={(event) => {
                setSearch(event.target.value);
                setPage(1);
              }}
              placeholder="Search order, guest, phone or table"
              aria-label="Search orders"
              className={`${inputClass} pl-9`}
            />
          </label>
          <div className="-mx-1 flex gap-2 overflow-x-auto px-1 pb-1 no-scrollbar sm:mx-0 sm:flex-wrap sm:px-0">
            {["all", ...STATUS_FLOW].map((status) => (
              <button
                key={status}
                type="button"
                onClick={() => {
                  setStatusFilter(status);
                  setPage(1);
                }}
                className={`shrink-0 rounded-full border px-3 py-1.5 text-xs font-bold uppercase tracking-wider transition-all ${
                  statusFilter === status
                    ? "border-[var(--color-accent)] bg-[var(--color-accent)] text-[var(--color-on-accent)]"
                    : "border-[var(--color-border)] bg-[var(--color-surface)] text-[var(--color-text-secondary)] hover:border-[var(--color-accent)]"
                }`}
              >
                {status.replace(/_/g, " ")}
              </button>
            ))}
          </div>
        </div>

        {loading ? (
          <LoadingState label="Loading orders…" />
        ) : orders.length === 0 ? (
          <EmptyState message="No orders match the current view." />
        ) : (
          <>
            <div className="hidden md:block">
              <TableShell>
                <thead>
                  <tr>
                    <Th>Order</Th>
                    <Th>Guest / Table</Th>
                    <Th>Items</Th>
                    <Th>Value</Th>
                    <Th>Status</Th>
                    <Th>Update Status</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {orders.map((order) => {
                    const meta = getOrderStatusMeta(order.status);
                    return (
                      <tr key={order.id} data-order-row={order.id} className="hover:bg-[var(--color-surface-secondary)]/50">
                        <Td>
                          <p className="font-mono text-xs font-bold">{order.order_number}</p>
                          <p className="text-xs capitalize text-[var(--color-text-secondary)]">{order.order_type.replace(/_/g, " ")}</p>
                        </Td>
                        <Td>
                          <p className="font-semibold">{order.customer_name}</p>
                          <p className="text-xs text-[var(--color-text-secondary)]">
                            {order.table_number ? `Table ${order.table_number}` : order.delivery_zone_name || order.customer_phone}
                          </p>
                        </Td>
                        <Td>
                          <ul className="space-y-0.5 text-xs">
                            {(order.items ?? []).map((item) => (
                              <li key={item.id}>
                                <span className="font-semibold">{item.quantity}×</span> {item.name}
                              </li>
                            ))}
                          </ul>
                        </Td>
                        <Td>
                          <p className="font-bold tabular-nums">{money ? formatCedis(orderValue(order)) : "—"}</p>
                          <p className="text-[11px] uppercase tracking-wider text-[var(--color-text-secondary)]">
                            {order.payment_status?.replace(/_/g, " ") ?? "—"}
                          </p>
                        </Td>
                        <Td>
                          <span className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[11px] font-bold uppercase tracking-wider ${meta.badgeClass}`}>
                            <span className="h-1.5 w-1.5 rounded-full" style={{ backgroundColor: meta.dotColor }} />
                            {meta.label}
                          </span>
                        </Td>
                        <Td>
                          <select
                            aria-label={`Update status for ${order.order_number}`}
                            value={order.status}
                            disabled={busyId === order.id}
                            onChange={(event) => void updateStatus(order, event.target.value)}
                            className="min-h-[38px] rounded-xl border border-[var(--color-border)] bg-[var(--color-input-background)] px-3 py-1.5 text-xs font-semibold text-[var(--color-text)] disabled:opacity-60"
                          >
                            {STATUS_FLOW.map((status) => (
                              <option key={status} value={status}>
                                {status.replace(/_/g, " ")}
                              </option>
                            ))}
                          </select>
                        </Td>
                      </tr>
                    );
                  })}
                </tbody>
              </TableShell>
            </div>

            <div className="space-y-3 md:hidden">
              {orders.map((order) => {
                const meta = getOrderStatusMeta(order.status);
                return (
                  <div key={order.id} data-order-row={order.id} className="space-y-3 rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 p-4">
                    <div className="flex items-start justify-between gap-2">
                      <div>
                        <div className="flex items-center gap-2">
                          <span className="font-mono text-xs font-bold text-[var(--color-text)]">{order.order_number}</span>
                          <span className="rounded-full border border-[var(--color-border)] bg-[var(--color-surface)] px-2 py-0.5 text-[10px] font-semibold capitalize text-[var(--color-text-secondary)]">
                            {order.order_type.replace(/_/g, " ")}
                          </span>
                        </div>
                        <p className="mt-1 text-sm font-bold text-[var(--color-text)]">{order.customer_name}</p>
                        <p className="text-xs text-[var(--color-text-secondary)]">
                          {order.table_number ? `Table ${order.table_number}` : order.delivery_zone_name || order.customer_phone}
                        </p>
                      </div>
                      <span className={`inline-flex shrink-0 items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wider ${meta.badgeClass}`}>
                        <span className="h-1.5 w-1.5 rounded-full" style={{ backgroundColor: meta.dotColor }} />
                        {meta.label}
                      </span>
                    </div>

                    <ul className="space-y-1 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] p-2.5 text-xs text-[var(--color-text)]">
                      {(order.items ?? []).map((item) => (
                        <li key={item.id}>
                          <strong className="text-[var(--color-accent)]">{item.quantity}×</strong> {item.name}
                        </li>
                      ))}
                    </ul>

                    <div className="flex items-center justify-between gap-3 pt-1">
                      <span className="font-display text-base font-extrabold tabular-nums text-[var(--color-text)]">
                        {money ? formatCedis(orderValue(order)) : "—"}
                      </span>
                      <select
                        aria-label={`Update status for ${order.order_number}`}
                        value={order.status}
                        disabled={busyId === order.id}
                        onChange={(event) => void updateStatus(order, event.target.value)}
                        className="min-h-[40px] rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2 text-xs font-bold text-[var(--color-text)] disabled:opacity-60"
                      >
                        {STATUS_FLOW.map((status) => (
                          <option key={status} value={status}>
                            {status.replace(/_/g, " ")}
                          </option>
                        ))}
                      </select>
                    </div>
                  </div>
                );
              })}
            </div>

            <Pager meta={meta} onPage={setPage} />
          </>
        )}
      </Panel>
    </div>
  );
}
