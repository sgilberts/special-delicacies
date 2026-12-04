import { useCallback, useEffect, useState } from "react";
import { RefreshCw } from "lucide-react";
import api from "@/lib/api";
import type { OrderRecord } from "@/types/api";
import { formatCedis, getOrderStatusMeta } from "@/lib/hospitality";
import { EmptyState, LoadingState, PageHeader, Panel, TableShell, Td, Th, buttonSecondary } from "@/components/inventory/InventoryUi";
import { focusRowClass, useFocusHighlight } from "@/hooks/useFocusHighlight";

const STATUS_FLOW = ["pending", "confirmed", "preparing", "ready", "out_for_delivery", "delivered", "completed", "cancelled"] as const;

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
  const [loading, setLoading] = useState(true);
  const [statusFilter, setStatusFilter] = useState("all");
  const focusedId = useFocusHighlight("order");

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const res = await api.get<{ data: OrderRecord[] }>("/admin/orders");
      setOrders(res.data.data || []);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  const updateStatus = async (orderId: number, status: string) => {
    await api.patch(`/admin/orders/${orderId}/status`, { status });
    await load();
  };

  const filtered = orders.filter((o) => {
    if (filterType === "delivery" && o.order_type !== "delivery") return false;
    if (filterType === "kitchen" && ["completed", "cancelled", "delivered"].includes(o.status)) return false;
    if (filterType === "waiter" && o.order_type === "delivery") return false;
    if (statusFilter !== "all" && o.status !== statusFilter) return false;
    return true;
  });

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

      {/* Horizontal swipeable status filter strip */}
      <div className="-mx-4 flex gap-2 overflow-x-auto no-scrollbar px-4 pb-1 sm:mx-0 sm:flex-wrap sm:px-0">
        {["all", "pending", "confirmed", "preparing", "ready", "out_for_delivery", "completed"].map((s) => (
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

      <Panel>
        {loading ? (
          <LoadingState />
        ) : filtered.length === 0 ? (
          <EmptyState message="No orders match the current view." />
        ) : (
          <>
            {/* Desktop Table */}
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
                  {filtered.map((order) => {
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

            {/* Mobile Ticket Card Stack */}
            <div className="space-y-3 md:hidden">
              {filtered.map((order) => {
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
      </Panel>
    </div>
  );
}

export default function AdminOrdersPage() {
  return <OrderQueueWorkspace title="Order Oversight" subtitle="Monitor and manage all dine-in, takeaway, and delivery orders." filterType="all" />;
}
