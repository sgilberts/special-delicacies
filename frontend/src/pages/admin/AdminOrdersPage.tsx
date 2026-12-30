import { useEffect, useMemo, useRef, useState } from "react";
import { RefreshCw, Search, Wifi } from "lucide-react";
import api from "@/lib/api";
import echo from "@/lib/echo";
import type { OrderRecord } from "@/types/api";
import { formatCedis, getOrderStatusMeta } from "@/lib/hospitality";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { PageHeader, buttonSecondary } from "@/components/inventory/InventoryUi";
import { focusRowClass, useFocusHighlight } from "@/hooks/useFocusHighlight";
import { useCollection } from "@/hooks/useCollection";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";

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
  const { user } = useAuth();
  // The only filters this queue always applies; they are part of the cache key,
  // never a page, page size, sort or search term.
  const fixedParams = useMemo<Record<string, string>>(() => {
    const params: Record<string, string> = {};
    if (filterType === "delivery") params.order_type = "delivery";
    else if (filterType === "waiter") params.order_type = "dine_in";
    else if (filterType === "kitchen") params.statuses = "pending,confirmed,preparing,ready";
    return params;
  }, [filterType]);

  // Every order in this queue is read once into the browser cache; paging,
  // sorting, searching and filtering then happen in the browser, so the table
  // never reloads and never re-reads the database.
  const { rows: orders, loading, error: loadError, merge, refresh } = useCollection<OrderRecord>("/admin/orders", fixedParams);
  const [statusFilter, setStatusFilter] = useState("all");
  const [search, setSearch] = useState("");
  const [error, setError] = useState("");
  const [lastEvent, setLastEvent] = useState("");
  const focusedId = useFocusHighlight("order");
  const seenEvents = useRef<Set<string>>(new Set());

  const loadFailure = error || loadError;

  // Search and status are applied to the cached rows with the same fields the
  // API searched, so changing them never sends a request.
  const visibleOrders = useMemo(() => {
    const term = search.trim().toLowerCase();
    return orders.filter((order) => {
      if (statusFilter !== "all" && order.status !== statusFilter) return false;
      if (!term) return true;
      return [order.order_number, order.customer_name, order.customer_phone, order.table_number ?? ""]
        .some((value) => (value ?? "").toLowerCase().includes(term));
    });
  }, [orders, statusFilter, search]);

  // The money figures stay the API's own payment-ledger totals: they are read
  // once when the queue loads, never on paging, sorting or a realtime event.
  const [ledgerStats, setLedgerStats] = useState<OrderStats | null>(null);
  useEffect(() => {
    let cancelled = false;
    void api
      .get<{ stats?: OrderStats }>("/admin/orders", { params: { ...fixedParams, per_page: 1 } })
      .then((response) => {
        if (!cancelled && response.data.stats) setLedgerStats(response.data.stats);
      })
      .catch(() => undefined);
    return () => { cancelled = true; };
  }, [fixedParams]);

  // Counts are derived from the same cached rows the table shows, so a realtime
  // status change moves them without another list request.
  const financialsVisible = hasAnyPermission(user?.permissions, ["financials.transactions.view"], user?.roles);
  const stats = useMemo<OrderStats>(() => {
    const byStatus: Record<string, number> = {};
    let orderValue = 0;
    let paidValue = 0;
    for (const order of orders) {
      byStatus[order.status] = (byStatus[order.status] ?? 0) + 1;
      if (order.status === "cancelled") continue;
      const total = Number(order.total_amount);
      if (!Number.isFinite(total)) continue;
      orderValue += total;
      // Money received is only counted for orders the API marked as paid.
      if (order.payment_status === "paid") paidValue += total;
    }
    return {
      total_orders: orders.length,
      by_status: byStatus,
      currency: ledgerStats?.currency ?? "GHS",
      financials_visible: financialsVisible,
      order_value: financialsVisible ? (ledgerStats?.order_value ?? orderValue.toFixed(2)) : null,
      paid_amount: financialsVisible ? (ledgerStats?.paid_amount ?? paidValue.toFixed(2)) : null,
      outstanding_amount: financialsVisible
        ? (ledgerStats?.outstanding_amount ?? Math.max(0, orderValue - paidValue).toFixed(2))
        : null,
    };
  }, [orders, financialsVisible, ledgerStats]);

  // Real-time status updates for authorised staff. Duplicate or out-of-order
  // events are ignored by event id, and each one patches the single cached row
  // so the table keeps its page, sort and scroll position.
  useEffect(() => {
    const channel = echo.private("orders.admin");
    const handler = (payload: StatusEventPayload) => {
      if (!payload?.order_id || seenEvents.current.has(payload.event_id)) return;
      seenEvents.current.add(payload.event_id);
      merge(payload.order_id, { status: payload.new_status, updated_at: payload.timestamp });
      setLastEvent(`${payload.actor.name || "Staff"} updated ${payload.order_number} to ${payload.new_status.replace(/_/g, " ")}`);
    };
    channel.listen(".order.status.updated", handler);

    return () => {
      channel.stopListening(".order.status.updated", handler);
      echo.leave("orders.admin");
    };
  }, [merge]);

  const updateStatus = async (orderId: number, status: string) => {
    try {
      const res = await api.patch<{ data: OrderRecord }>(`/admin/orders/${orderId}/status`, { status });
      merge(orderId, res.data.data);
      setError("");
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(message || "That status change could not be applied.");
    }
  };

  const statCards = [
    { label: "Total Orders", value: String(stats.total_orders) },
    { label: "Pending", value: String(stats.by_status.pending ?? 0) },
    { label: "Confirmed", value: String(stats.by_status.confirmed ?? 0) },
    { label: "Preparing", value: String(stats.by_status.preparing ?? 0) },
    { label: "Ready", value: String(stats.by_status.ready ?? 0) },
    { label: "Completed", value: String(stats.by_status.completed ?? 0) },
    { label: "Cancelled", value: String(stats.by_status.cancelled ?? 0) },
  ];

  const columns: DataTableColumn<OrderRecord>[] = [
    {
      key: "order_number",
      label: "Order",
      cardTitle: true,
      sortValue: (order) => order.order_number,
      sortType: "reference",
      render: (order) => (
        <div data-focus-record={order.id}>
          <p className="font-mono text-xs font-bold">{order.order_number}</p>
          <p className="text-xs capitalize text-[var(--color-text-secondary)]">{order.order_type.replace(/_/g, " ")}</p>
        </div>
      ),
    },
    {
      key: "guest",
      label: "Guest / Table",
      render: (order) => (
        <>
          <p className="font-semibold">{order.customer_name}</p>
          <p className="text-xs text-[var(--color-text-secondary)]">
            {order.table_number ? `Table ${order.table_number}` : order.delivery_zone_name || order.customer_phone}
          </p>
        </>
      ),
    },
    {
      key: "items",
      label: "Items",
      render: (order) => (
        <ul className="space-y-0.5 text-xs">
          {order.items.map((item) => (
            <li key={item.id}>
              <span className="font-semibold">{item.quantity}×</span> {item.name}
            </li>
          ))}
        </ul>
      ),
    },
    {
      key: "total",
      label: "Total",
      align: "right",
      sortValue: (order) => order.total_amount,
      sortType: "currency",
      render: (order) => <span className="whitespace-nowrap font-bold tabular-nums">{formatCedis(order.total_amount)}</span>,
    },
    {
      key: "status",
      label: "Status",
      sortValue: (order) => order.status,
      sortType: "status",
      render: (order) => {
        const statusMeta = getOrderStatusMeta(order.status);
        return (
          <span className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[11px] font-bold uppercase tracking-wider ${statusMeta.badgeClass}`}>
            <span className="h-1.5 w-1.5 rounded-full" style={{ backgroundColor: statusMeta.dotColor }} />
            {statusMeta.label}
          </span>
        );
      },
    },
    {
      key: "created_at",
      label: "Placed",
      hideBelow: "md",
      sortValue: (order) => order.created_at,
      sortType: "date",
      render: (order) => (
        <span className="whitespace-nowrap text-xs text-[var(--color-text-secondary)]">{new Date(order.created_at).toLocaleString()}</span>
      ),
    },
    {
      key: "update_status",
      label: "Update Status",
      align: "right",
      cardActions: true,
      render: (order) => (
        <Tooltip label={`Change the status of ${order.order_number}`}>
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
        </Tooltip>
      ),
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        title={title}
        subtitle={subtitle}
        actions={
          <button type="button" onClick={() => void refresh()} className={buttonSecondary}>
            <RefreshCw className="h-4 w-4" /> Refresh
          </button>
        }
      />

      {loadFailure && (
        <div role="alert" className="rounded-2xl border border-rose-500/30 bg-rose-500/10 p-3.5 text-sm text-rose-700 dark:text-rose-300">
          {loadFailure}
        </div>
      )}

      {!loading && (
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

      <div className="flex items-center gap-1.5 text-[11px] font-semibold text-[var(--color-text-secondary)]">
        <Wifi size={12} className="text-emerald-600 dark:text-emerald-400" />
        <span aria-live="polite">{lastEvent || "Live updates on — new status changes appear without refreshing."}</span>
      </div>

      <DataTable
        columns={columns}
        rows={visibleOrders}
        rowKey={(order) => order.id}
        caption={`${title} order queue`}
        loading={loading}
        emptyLabel="No orders match the current view."
        rowClassName={(order) => focusRowClass(focusedId, order.id)}
        toolbar={
          <div className="flex w-full flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
            <div className="flex gap-2 overflow-x-auto no-scrollbar pb-1 sm:flex-wrap">
              {["all", ...STATUS_FLOW].map((s) => (
                <button
                  key={s}
                  type="button"
                  onClick={() => setStatusFilter(s)}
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
                onChange={(e) => setSearch(e.target.value)}
                placeholder="Search reference, guest or phone"
                className="min-h-[38px] w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-input-background)] py-1.5 pl-8 pr-3 text-xs font-semibold text-[var(--color-text)] sm:w-64"
              />
            </label>
          </div>
        }
      />
    </div>
  );
}

export default function AdminOrdersPage() {
  return <OrderQueueWorkspace title="Order Oversight" subtitle="Monitor and manage all dine-in, takeaway, and delivery orders." filterType="all" />;
}
