import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { RefreshCw, Search, Wifi } from "lucide-react";
import api from "@/lib/api";
import echo from "@/lib/echo";
import type { OrderRecord } from "@/types/api";
import { formatCedis, getOrderStatusMeta } from "@/lib/hospitality";
import { EmptyState, LoadingState, PageHeader, Panel, TableShell, Td, Th, buttonSecondary } from "@/components/inventory/InventoryUi";
import { focusRowClass, useFocusHighlight } from "@/hooks/useFocusHighlight";

const STATUS_FLOW = ["pending", "confirmed", "preparing", "ready", "out_for_delivery", "delivered", "completed", "cancelled"] as const;

interface OrderStats {
  total_orders: number;
  by_status: Record<string, number>;
  currency: string;
  financials_visible: boolean;
  order_value: string | null;
  paid_amount: string | null;
  outstanding_amount: string | null;
}

interface OrderListResponse {
  data: OrderRecord[];
  stats?: OrderStats;
  meta?: { current_page: number; last_page: number; per_page: number; total: number };
}

interface StatusEventPayload {
  event_id: string;
  order_id: number;
  order_number: string;
  previous_status: string | null;
  new_status: string;
  actor: { id: number | null; name: string | null };
  timestamp: string;
}

export function OrderQueueWorkspace({
  title,
  subtitle,
  filterType,
}: {
  title: string;
  subtitle: string;
  filterType?: "all" | "delivery" | "kitchen" | "waiter";
}) {
  const [orders, setOrders] = useState<OrderRecord[]>([]);
  const [stats, setStats] = useState<OrderStats | null>(null);
  const [meta, setMeta] = useState<OrderListResponse["meta"]>(undefined);
  const [loading, setLoading] = useState(true);
  const [statusFilter, setStatusFilter] = useState("all");
  const [search, setSearch] = useState("");
  const [page, setPage] = useState(1);
  const [error, setError] = useState("");
  const [lastEvent, setLastEvent] = useState("");
  const focusedId = useFocusHighlight("order");
  const statsTimer = useRef<number | null>(null);
  const seenEvents = useRef<Set<string>>(new Set());

  const params = useMemo(() => {
    const query: Record<string, string | number> = { page, per_page: 20 };
    if (statusFilter !== "all") query.status = statusFilter;
    if (search.trim()) query.search = search.trim();
    if (filterType === "delivery") query.order_type = "delivery";
    if (filterType === "waiter") query.order_type = "dine_in";
    if (filterType === "kitchen") query.statuses = "pending,confirmed,preparing,ready";
    return query;
  }, [page, statusFilter, search, filterType]);

  const load = useCallback(async (silent = false) => {
    if (!silent) setLoading(true);
    try {
      const res = await api.get<OrderListResponse>("/admin/orders", { params });
      setOrders(res.data.data || []);
      setStats(res.data.stats ?? null);
      setMeta(res.data.meta);
      setError("");
    } catch {
      if (!silent) setError("We could not load orders. Check the connection and try again.");
    } finally {
      if (!silent) setLoading(false);
    }
  }, [params]);

  useEffect(() => {
    void load();
  }, [load]);

  const refreshStats = useCallback(() => {
    if (statsTimer.current) window.clearTimeout(statsTimer.current);
    statsTimer.current = window.setTimeout(() => {
      void load(true);
    }, 900);
  }, [load]);

  useEffect(() => () => {
    if (statsTimer.current) window.clearTimeout(statsTimer.current);
  }, []);

  // Real-time status updates for authorised staff. Duplicate or out-of-order
  // events are ignored by event id; a periodic silent refresh reconciles any
  // missed event after a disconnect.
  useEffect(() => {
    const channel = echo.private("orders.admin");
    const handler = (payload: StatusEventPayload) => {
      if (!payload?.order_id || seenEvents.current.has(payload.event_id)) return;
      seenEvents.current.add(payload.event_id);
      setOrders((current) => current.map((order) => (
        order.id === payload.order_id
          ? { ...order, status: payload.new_status, updated_at: payload.timestamp }
          : order
      )));
      setLastEvent(`${payload.actor.name || "Staff"} updated ${payload.order_number} to ${payload.new_status.replace(/_/g, " ")}`);
      refreshStats();
    };
    channel.listen(".order.status.updated", handler);

    const interval = window.setInterval(() => void load(true), 60_000);
    const onFocus = () => void load(true);
    window.addEventListener("focus", onFocus);

    return () => {
      channel.stopListening(".order.status.updated", handler);
      echo.leave("orders.admin");
      window.clearInterval(interval);
      window.removeEventListener("focus", onFocus);
    };
  }, [load, refreshStats]);

  const updateStatus = async (orderId: number, status: string) => {
    try {
      const res = await api.patch<{ data: OrderRecord }>(`/admin/orders/${orderId}/status`, { status });
      setOrders((current) => current.map((order) => (order.id === orderId ? { ...order, ...res.data.data } : order)));
      setError("");
      refreshStats();
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(message || "That status change could not be applied.");
    }
  };

  const statCards = stats
    ? [
        { label: "Total Orders", value: String(stats.total_orders) },
        { label: "Pending", value: String(stats.by_status.pending ?? 0) },
        { label: "Confirmed", value: String(stats.by_status.confirmed ?? 0) },
        { label: "Preparing", value: String(stats.by_status.preparing ?? 0) },
        { label: "Ready", value: String(stats.by_status.ready ?? 0) },
        { label: "Completed", value: String(stats.by_status.completed ?? 0) },
        { label: "Cancelled", value: String(stats.by_status.cancelled ?? 0) },
      ]
    : [];

  return (
    <div className="space-y-5">
      <PageHeader
        title={title}
        subtitle={subtitle}
        actions={
          <button type="button" onClick={() => void load()} className={buttonSecondary}>
            <RefreshCw className="h-4 w-4" /> Refresh
          </button>
        }
      />

      {error && (
        <div role="alert" className="rounded-2xl border border-rose-500/30 bg-rose-500/10 p-3.5 text-sm text-rose-700 dark:text-rose-300">
          {error}
        </div>
      )}

      {stats && (
        <div className="space-y-3">
          <div className="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-7">
            {statCards.map((card) => (
              <div key={card.label} className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-3.5">
                <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">{card.label}</p>
                <p className="mt-1 font-display text-xl font-extrabold tabular-nums text-[var(--color-text)]">{card.value}</p>
              </div>
            ))}
          </div>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
            {[
              { label: "Order Value", value: stats.order_value },
              { label: "Paid Amount", value: stats.paid_amount },
              { label: "Outstanding", value: stats.outstanding_amount },
            ].map((card) => (
              <div key={card.label} className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-3.5">
                <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">{card.label}</p>
                <p className="mt-1 font-display text-lg font-extrabold tabular-nums text-[var(--color-text)]">
                  {stats.financials_visible && card.value !== null ? formatCedis(card.value) : "Restricted"}
                </p>
              </div>
            ))}
          </div>
          <p className="text-[11px] text-[var(--color-text-secondary)]">
            Order value is the value of non-cancelled orders; paid amount is money received. Outstanding is not cash received.
          </p>
        </div>
      )}

      <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
        <div className="-mx-4 flex gap-2 overflow-x-auto no-scrollbar px-4 pb-1 sm:mx-0 sm:flex-wrap sm:px-0">
          {["all", ...STATUS_FLOW].map((s) => (
            <button
              key={s}
              type="button"
              onClick={() => { setStatusFilter(s); setPage(1); }}
              className={`shrink-0 rounded-full border px-3.5 py-2 text-xs font-bold uppercase tracking-wider transition-all ${
                statusFilter === s
                  ? "border-[var(--color-accent)] bg-[var(--color-accent)] text-[var(--color-on-accent)] shadow-sm"
                  : "border-[var(--color-border)] bg-[var(--color-surface)] text-[var(--color-text-secondary)] hover:border-[var(--color-accent)]"
              }`}
            >
              {s.replace(/_/g, " ")}
            </button>
          ))}
        </div>
        <label className="relative block">
          <span className="sr-only">Search orders</span>
          <Search size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]" />
          <input
            value={search}
            onChange={(e) => { setSearch(e.target.value); setPage(1); }}
            placeholder="Search reference, guest or phone"
            className="min-h-[38px] w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-input-background)] py-1.5 pl-8 pr-3 text-xs font-semibold text-[var(--color-text)] sm:w-64"
          />
        </label>
      </div>

      <div className="flex items-center gap-1.5 text-[11px] font-semibold text-[var(--color-text-secondary)]">
        <Wifi size={12} className="text-emerald-600 dark:text-emerald-400" />
        <span aria-live="polite">{lastEvent || "Live updates on — new status changes appear without refreshing."}</span>
      </div>

      <Panel>
        {loading ? (
          <LoadingState />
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
                    <Th>Total</Th>
                    <Th>Status</Th>
                    <Th>Update Status</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {orders.map((order) => {
                    const meta = getOrderStatusMeta(order.status);
                    return (
                      <tr
                        key={order.id}
                        data-focus-record={order.id}
                        className={`hover:bg-[var(--color-surface-secondary)]/50 ${focusRowClass(focusedId, order.id)}`}
                      >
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
                            {order.items.map((item) => (
                              <li key={item.id}>
                                <span className="font-semibold">{item.quantity}×</span> {item.name}
                              </li>
                            ))}
                          </ul>
                        </Td>
                        <Td className="tabular-nums font-bold">{formatCedis(order.total_amount)}</Td>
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
                            onChange={(e) => void updateStatus(order.id, e.target.value)}
                            className="min-h-[38px] rounded-xl border border-[var(--color-border)] bg-[var(--color-input-background)] px-3 py-1.5 text-xs font-semibold text-[var(--color-text)]"
                          >
                            {STATUS_FLOW.map((st) => (
                              <option key={st} value={st}>
                                {st.replace(/_/g, " ")}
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
                  <div
                    key={order.id}
                    data-focus-record={order.id}
                    className={`rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 p-4 space-y-3 ${focusRowClass(focusedId, order.id)}`}
                  >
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
                      {order.items.map((item) => (
                        <li key={item.id} className="flex items-center justify-between gap-2">
                          <span>
                            <strong className="text-[var(--color-accent)]">{item.quantity}×</strong> {item.name}
                          </span>
                        </li>
                      ))}
                    </ul>

                    <div className="flex items-center justify-between gap-3 pt-1">
                      <span className="font-display tabular-nums text-base font-extrabold text-[var(--color-text)]">
                        {formatCedis(order.total_amount)}
                      </span>
                      <select
                        aria-label={`Update status for ${order.order_number}`}
                        value={order.status}
                        onChange={(e) => void updateStatus(order.id, e.target.value)}
                        className="min-h-[40px] rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2 text-xs font-bold text-[var(--color-text)]"
                      >
                        {STATUS_FLOW.map((st) => (
                          <option key={st} value={st}>
                            {st.replace(/_/g, " ")}
                          </option>
                        ))}
                      </select>
                    </div>
                  </div>
                );
              })}
            </div>
          </>
        )}

        {meta && meta.last_page > 1 && (
          <div className="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--color-border)] p-3.5 text-xs">
            <span className="text-[var(--color-text-secondary)]">
              Page {meta.current_page} of {meta.last_page} · {meta.total} orders
            </span>
            <div className="flex gap-2">
              <button type="button" disabled={meta.current_page <= 1} onClick={() => setPage((current) => Math.max(1, current - 1))} className={buttonSecondary}>
                Previous
              </button>
              <button type="button" disabled={meta.current_page >= meta.last_page} onClick={() => setPage((current) => current + 1)} className={buttonSecondary}>
                Next
              </button>
            </div>
          </div>
        )}
      </Panel>
    </div>
  );
}

export default function AdminOrdersPage() {
  return <OrderQueueWorkspace title="Order Oversight" subtitle="Monitor and manage all dine-in, takeaway, and delivery orders." filterType="all" />;
}
