import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowRight, ChefHat, ClipboardList, ShoppingBag, Truck, Utensils } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import type { OrderRecord } from "@/types/api";
import { formatCedis, getOrderStatusMeta, getSpiceTileAccent } from "@/lib/hospitality";
import { PageHeader, Panel, StatCard, TableShell, Td, Th } from "@/components/inventory/InventoryUi";

type DashboardStats = {
  orders_today: number;
  active_orders: number;
  revenue_today: string;
  currency: string;
  reservations_upcoming: number;
  catering_open: number;
  menu_items_count: number;
  recent_orders: OrderRecord[];
};

const QUICK_LAUNCH = [
  { label: "Waiter Floor", to: "/admin/waiter", icon: ClipboardList, desc: "Confirm dine-in & takeaway tickets" },
  { label: "Kitchen Prep", to: "/admin/kitchen", icon: ChefHat, desc: "Advance preparing and ready tickets" },
  { label: "Delivery Dispatch", to: "/admin/delivery", icon: Truck, desc: "Assign riders and track drops" },
  { label: "Menu & Pricing", to: "/admin/items", icon: Utensils, desc: "Toggle dish availability and prices" },
];

export default function AdminDashboardPage() {
  const { user } = useAuth();
  const [stats, setStats] = useState<DashboardStats | null>(null);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    api
      .get<{ data: DashboardStats }>("/admin/dashboard/stats")
      .then((res) => setStats(res.data.data))
      .finally(() => setLoading(false));
  }, []);

  const recentOrders = stats?.recent_orders || [];

  return (
    <div className="space-y-6">
      <PageHeader
        title={`Welcome back, ${user?.name || "Team"}`}
        subtitle="Live Special Delicacies operational snapshot across kitchen, floor, delivery, and reservations."
        actions={
          <>
            <Link to="/admin/orders" className="btn-accent rounded-xl px-4 py-2 text-sm font-bold no-underline">
              Order Oversight
            </Link>
            <Link to="/admin/kitchen" className="btn-ghost rounded-xl border px-4 py-2 text-sm font-semibold no-underline">
              Kitchen Queue
            </Link>
          </>
        }
      />

      <div className="grid gap-3.5 sm:grid-cols-2 lg:grid-cols-4">
        <StatCard
          label="Orders Today"
          value={loading ? "—" : stats?.orders_today ?? 0}
          hint={`${stats?.active_orders ?? 0} active now`}
          tone="info"
        />
        <StatCard
          label="Revenue Today"
          value={loading ? "—" : formatCedis(stats?.revenue_today ?? 0)}
          hint="Confirmed & active tickets"
          tone="success"
        />
        <StatCard
          label="Upcoming Reservations"
          value={loading ? "—" : stats?.reservations_upcoming ?? 0}
          hint="Active table bookings"
          tone="warning"
        />
        <StatCard
          label="Catering & Menu"
          value={loading ? "—" : `${stats?.catering_open ?? 0} open`}
          hint={`${stats?.menu_items_count ?? 0} live dishes`}
          tone="neutral"
        />
      </div>

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        {QUICK_LAUNCH.map((card, index) => {
          const accent = getSpiceTileAccent(index);
          const Icon = card.icon;
          return (
            <Link
              key={card.to}
              to={card.to}
              className="group flex flex-col justify-between rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4 no-underline shadow-[var(--shadow-sm)] transition-all hover:border-[var(--color-accent)] hover:shadow-[var(--shadow)]"
            >
              <div className="flex items-center justify-between">
                <span className={`grid h-10 w-10 place-items-center rounded-xl border ${accent.bg} ${accent.text} ${accent.border}`}>
                  <Icon className="h-5 w-5" />
                </span>
                <ArrowRight className="h-4 w-4 text-[var(--color-text-secondary)] transition-transform group-hover:translate-x-0.5 group-hover:text-[var(--color-accent)]" />
              </div>
              <div className="mt-4">
                <p className="font-display text-sm sm:text-base font-bold text-[var(--color-text)]">{card.label}</p>
                <p className="mt-0.5 text-xs leading-relaxed text-[var(--color-text-secondary)]">{card.desc}</p>
              </div>
            </Link>
          );
        })}
      </div>

      <Panel>
        <div className="mb-4 flex items-center justify-between gap-2">
          <div className="flex items-center gap-2.5">
            <span className="grid h-8 w-8 place-items-center rounded-xl bg-[var(--accent-bg)] text-[var(--color-accent)]">
              <ShoppingBag className="h-4 w-4" />
            </span>
            <div>
              <h2 className="font-display text-base font-bold text-[var(--color-text)]">Recent Orders</h2>
              <p className="text-xs text-[var(--color-text-secondary)]">Latest tickets across dine-in, takeaway & delivery</p>
            </div>
          </div>
          <Link to="/admin/orders" className="text-xs font-bold text-[var(--color-accent)] no-underline hover:underline">
            View all →
          </Link>
        </div>

        {/* Desktop Table */}
        <div className="hidden md:block">
          <TableShell>
            <thead>
              <tr>
                <Th>Order #</Th>
                <Th>Customer</Th>
                <Th>Channel</Th>
                <Th>Status</Th>
                <Th>Total</Th>
              </tr>
            </thead>
            <tbody className="divide-y divide-[var(--color-border)]">
              {recentOrders.map((order) => {
                const statusMeta = getOrderStatusMeta(order.status);
                return (
                  <tr key={order.id} className="hover:bg-[var(--color-surface-secondary)]/50">
                    <Td className="font-mono text-xs font-bold">{order.order_number}</Td>
                    <Td className="font-medium">{order.customer_name}</Td>
                    <Td className="capitalize text-[var(--color-text-secondary)]">{order.order_type.replace(/_/g, " ")}</Td>
                    <Td>
                      <span className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[11px] font-bold uppercase tracking-wider ${statusMeta.badgeClass}`}>
                        <span className="h-1.5 w-1.5 rounded-full" style={{ backgroundColor: statusMeta.dotColor }} />
                        {statusMeta.label}
                      </span>
                    </Td>
                    <Td className="tabular-nums font-bold">{formatCedis(order.total_amount)}</Td>
                  </tr>
                );
              })}
            </tbody>
          </TableShell>
        </div>

        {/* Mobile Card Stack */}
        <div className="space-y-2.5 md:hidden">
          {recentOrders.map((order) => {
            const statusMeta = getOrderStatusMeta(order.status);
            return (
              <div
                key={order.id}
                className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/60 p-3.5"
              >
                <div className="flex items-start justify-between gap-2">
                  <div>
                    <p className="font-mono text-xs font-bold text-[var(--color-text)]">{order.order_number}</p>
                    <p className="mt-0.5 text-sm font-semibold text-[var(--color-text)]">{order.customer_name}</p>
                  </div>
                  <span className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wider ${statusMeta.badgeClass}`}>
                    <span className="h-1.5 w-1.5 rounded-full" style={{ backgroundColor: statusMeta.dotColor }} />
                    {statusMeta.label}
                  </span>
                </div>
                <div className="mt-2.5 flex items-center justify-between text-xs">
                  <span className="capitalize text-[var(--color-text-secondary)]">{order.order_type.replace(/_/g, " ")}</span>
                  <span className="tabular-nums font-bold text-[var(--color-text)]">{formatCedis(order.total_amount)}</span>
                </div>
              </div>
            );
          })}
        </div>
      </Panel>
    </div>
  );
}
