import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowRight, ChefHat, ClipboardList, RefreshCw, ShoppingBag, Truck, Utensils } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import type { OrderRecord } from "@/types/api";
import { formatCedis, getOrderStatusMeta, getSpiceTileAccent } from "@/lib/hospitality";
import { PageHeader, Panel, StatCard, TableShell, Td, Th, buttonSecondary } from "@/components/inventory/InventoryUi";
import {
  CategorySalesBar,
  CompositionDonut,
  SalesTrendChart,
  TopItemsBar,
} from "@/components/admin/dashboard/DashboardCharts";

type DashboardStats = {
  period: string;
  orders: {
    total: number;
    pending: number;
    confirmed: number;
    preparing: number;
    ready: number;
    out_for_delivery: number;
    delivered: number;
    completed: number;
    cancelled: number;
    active_total: number;
  };
  financials: {
    total_sales: string;
    currency: string;
    currency_symbol: string;
    cash_awaiting_confirmation_count: number;
    cash_awaiting_confirmation_amount: string;
  } | null;
  resources: {
    active_menu_items: number;
    total_menu_items: number;
    active_tables: number;
    total_tables: number;
    active_staff: number;
    total_staff: number;
  };
  breakdown: {
    delivery: { total: number; active: number };
    dine_in: { total: number; active: number };
  };
  recent_orders: OrderRecord[];
};

type Analytics = {
  range: { days: number; from: string; to: string };
  permissions: { financials: boolean };
  kpis: {
    total_orders: number;
    paid_orders: number;
    paid_revenue: string | null;
    average_order_value: string | null;
    active_orders: number;
    cancelled_orders: number;
    currency_symbol: string;
  };
  sales_trend: Array<{ date: string; orders: number; revenue: string | null }>;
  status_distribution: Array<{ status: string; label: string; count: number }>;
  order_types: Array<{ type: string; label: string; count: number }>;
  payment_methods: Array<{ method: string; label: string; count: number; revenue: string | null }>;
  top_items: Array<{ name: string; quantity: number; revenue: string | null }>;
  category_sales: Array<{ category: string; quantity: number; revenue: string | null }>;
  low_stock: Array<{ name: string; on_hand: number; minimum: number }>;
};

const QUICK_LAUNCH = [
  { label: "Waiter Floor", to: "/admin/waiter", icon: ClipboardList, desc: "Confirm dine-in & takeaway tickets" },
  { label: "Kitchen Prep", to: "/admin/kitchen", icon: ChefHat, desc: "Advance preparing and ready tickets" },
  { label: "Delivery Dispatch", to: "/admin/delivery", icon: Truck, desc: "Assign riders and track drops" },
  { label: "Menu & Pricing", to: "/admin/items", icon: Utensils, desc: "Edit dishes, prices and availability" },
];

const RANGE_OPTIONS = [
  { days: 7, label: "7 days" },
  { days: 14, label: "14 days" },
  { days: 30, label: "30 days" },
];

export default function AdminDashboardPage() {
  const { user } = useAuth();
  const [stats, setStats] = useState<DashboardStats | null>(null);
  const [analytics, setAnalytics] = useState<Analytics | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [days, setDays] = useState(14);

  const load = useCallback(async (rangeDays: number) => {
    setLoading(true);
    setError("");
    try {
      const [statsRes, analyticsRes] = await Promise.all([
        api.get<{ data: DashboardStats }>("/admin/dashboard/stats"),
        api.get<{ data: Analytics }>("/admin/dashboard/analytics", { params: { days: rangeDays } }),
      ]);
      setStats(statsRes.data.data);
      setAnalytics(analyticsRes.data.data);
    } catch {
      setError("We could not load the dashboard. Check the connection and try again.");
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load(days);
  }, [load, days]);

  const recentOrders = stats?.recent_orders || [];
  const showRevenue = Boolean(analytics?.permissions.financials);
  const financials = stats?.financials;

  return (
    <div className="space-y-6">
      <PageHeader
        title={`Welcome back, ${user?.name || "Team"}`}
        subtitle="Live Special Delicacies operational snapshot across kitchen, floor, delivery, and reservations."
        actions={
          <>
            <button type="button" onClick={() => void load(days)} className={buttonSecondary} disabled={loading}>
              <RefreshCw className="h-4 w-4" /> Refresh
            </button>
            <Link to="/admin/orders" className="btn-accent rounded-xl px-4 py-2 text-sm font-bold no-underline">
              Order Oversight
            </Link>
          </>
        }
      />

      {error && (
        <div role="alert" className="rounded-2xl border border-rose-500/30 bg-rose-500/10 p-4 text-sm text-rose-700 dark:text-rose-300">
          {error}
        </div>
      )}

      <div className="grid gap-3.5 sm:grid-cols-2 lg:grid-cols-4">
        <StatCard
          label="Orders Today"
          value={loading ? "—" : stats?.orders.total ?? 0}
          hint={`${stats?.orders.active_total ?? 0} active now`}
          tone="info"
        />
        <StatCard
          label="Revenue Today"
          value={loading ? "—" : financials ? formatCedis(financials.total_sales) : "Restricted"}
          hint={financials ? "Paid orders, excluding cancelled" : "Financial permission required"}
          tone="success"
        />
        <StatCard
          label="Active Orders"
          value={loading ? "—" : stats?.orders.active_total ?? 0}
          hint={`${stats?.orders.cancelled ?? 0} cancelled today`}
          tone="warning"
        />
        <StatCard
          label="Live Menu"
          value={loading ? "—" : `${stats?.resources.active_menu_items ?? 0}/${stats?.resources.total_menu_items ?? 0}`}
          hint={`${stats?.resources.active_tables ?? 0} active tables`}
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
                <p className="font-display text-sm font-bold text-[var(--color-text)] sm:text-base">{card.label}</p>
                <p className="mt-0.5 text-xs leading-relaxed text-[var(--color-text-secondary)]">{card.desc}</p>
              </div>
            </Link>
          );
        })}
      </div>

      <Panel>
        <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 className="font-display text-base font-bold text-[var(--color-text)]">Sales &amp; Order Trends</h2>
            <p className="text-xs text-[var(--color-text-secondary)]">
              {analytics ? `${analytics.range.from} to ${analytics.range.to} · aggregated from recorded orders` : "Aggregated from recorded orders"}
            </p>
          </div>
          <div className="flex gap-1.5 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)] p-1">
            {RANGE_OPTIONS.map((option) => (
              <button
                key={option.days}
                type="button"
                onClick={() => setDays(option.days)}
                className={`rounded-lg px-3 py-1.5 text-xs font-bold transition-colors ${
                  days === option.days ? "bg-[var(--color-surface)] text-[var(--color-accent)] shadow-sm" : "text-[var(--color-text-secondary)]"
                }`}
              >
                {option.label}
              </button>
            ))}
          </div>
        </div>
        {loading && !analytics ? (
          <p className="py-16 text-center text-sm text-[var(--color-text-secondary)]">Loading chart data…</p>
        ) : (
          <SalesTrendChart data={analytics?.sales_trend ?? []} showRevenue={showRevenue} />
        )}
        {analytics && (
          <div className="mt-4 grid gap-3 border-t border-[var(--color-border)] pt-4 sm:grid-cols-3">
            <div>
              <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Orders in range</p>
              <p className="font-display text-xl font-extrabold tabular-nums text-[var(--color-text)]">{analytics.kpis.total_orders}</p>
            </div>
            <div>
              <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Average order value</p>
              <p className="font-display text-xl font-extrabold tabular-nums text-[var(--color-text)]">
                {analytics.kpis.average_order_value ? formatCedis(analytics.kpis.average_order_value) : "Restricted"}
              </p>
            </div>
            <div>
              <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Paid orders</p>
              <p className="font-display text-xl font-extrabold tabular-nums text-[var(--color-text)]">{analytics.kpis.paid_orders}</p>
            </div>
          </div>
        )}
      </Panel>

      <div className="grid gap-4 lg:grid-cols-2">
        <Panel>
          <h2 className="font-display text-base font-bold text-[var(--color-text)]">Order Status</h2>
          <p className="mb-2 text-xs text-[var(--color-text-secondary)]">Every recorded order in the selected period.</p>
          <CompositionDonut data={(analytics?.status_distribution ?? []).map((item) => ({ label: item.label, count: item.count }))} />
        </Panel>
        <Panel>
          <h2 className="font-display text-base font-bold text-[var(--color-text)]">Payment Methods</h2>
          <p className="mb-2 text-xs text-[var(--color-text-secondary)]">How guests chose to pay for non-cancelled orders.</p>
          <CompositionDonut data={(analytics?.payment_methods ?? []).map((item) => ({ label: item.label, count: item.count }))} />
        </Panel>
      </div>

      <div className="grid gap-4 lg:grid-cols-2">
        <Panel>
          <h2 className="font-display text-base font-bold text-[var(--color-text)]">Top-Selling Items</h2>
          <p className="mb-2 text-xs text-[var(--color-text-secondary)]">Ranked by quantity from order line snapshots.</p>
          <TopItemsBar data={analytics?.top_items ?? []} showRevenue={showRevenue} />
        </Panel>
        <Panel>
          <h2 className="font-display text-base font-bold text-[var(--color-text)]">Sales by Category</h2>
          <p className="mb-2 text-xs text-[var(--color-text-secondary)]">Items sold across the live menu categories.</p>
          <CategorySalesBar data={analytics?.category_sales ?? []} />
        </Panel>
      </div>

      <div className="grid gap-4 lg:grid-cols-3">
        <Panel className="lg:col-span-2">
          <div className="mb-4 flex items-center justify-between gap-2">
            <div className="flex items-center gap-2.5">
              <span className="grid h-8 w-8 place-items-center rounded-xl bg-[var(--accent-bg)] text-[var(--color-accent)]">
                <ShoppingBag className="h-4 w-4" />
              </span>
              <div>
                <h2 className="font-display text-base font-bold text-[var(--color-text)]">Recent Orders</h2>
                <p className="text-xs text-[var(--color-text-secondary)]">Latest tickets across dine-in, takeaway &amp; delivery</p>
              </div>
            </div>
            <Link to="/admin/orders" className="text-xs font-bold text-[var(--color-accent)] no-underline">View all</Link>
          </div>
          {recentOrders.length === 0 ? (
            <p className="py-10 text-center text-sm text-[var(--color-text-secondary)]">No orders have been recorded yet.</p>
          ) : (
            <TableShell>
              <thead>
                <tr>
                  <Th>Order</Th>
                  <Th>Type</Th>
                  <Th>Status</Th>
                  <Th>Total</Th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[var(--color-border)]">
                {recentOrders.slice(0, 8).map((order) => {
                  const meta = getOrderStatusMeta(order.status);
                  const amount = (order as OrderRecord & { total?: number | string }).total ?? order.total_amount;
                  return (
                    <tr key={order.id}>
                      <Td className="font-semibold tabular-nums">{order.order_number}</Td>
                      <Td className="capitalize text-[var(--color-text-secondary)]">{order.order_type.replace("_", " ")}</Td>
                      <Td>
                        <span className={`inline-flex rounded-full border px-2.5 py-0.5 text-[11px] font-bold uppercase ${meta.badgeClass}`}>{meta.label}</span>
                      </Td>
                      <Td className="tabular-nums font-bold">{amount ? formatCedis(amount) : "—"}</Td>
                    </tr>
                  );
                })}
              </tbody>
            </TableShell>
          )}
        </Panel>

        <Panel>
          <h2 className="font-display text-base font-bold text-[var(--color-text)]">Low Stock</h2>
          <p className="mb-3 text-xs text-[var(--color-text-secondary)]">Items at or below their minimum level.</p>
          {analytics?.low_stock.length ? (
            <ul className="space-y-2.5">
              {analytics.low_stock.map((item) => (
                <li key={item.name} className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/50 p-3">
                  <div className="flex items-center justify-between gap-2">
                    <span className="truncate text-sm font-semibold text-[var(--color-text)]">{item.name}</span>
                    <span className="text-xs font-bold tabular-nums text-[var(--color-danger)]">{item.on_hand}</span>
                  </div>
                  <div className="mt-2 h-1.5 overflow-hidden rounded-full bg-[var(--color-border)]">
                    <span
                      className="block h-full rounded-full bg-[var(--color-danger)]"
                      style={{ width: `${Math.min(100, item.minimum > 0 ? (item.on_hand / item.minimum) * 100 : 0)}%` }}
                    />
                  </div>
                  <p className="mt-1 text-[11px] text-[var(--color-text-secondary)]">Minimum {item.minimum}</p>
                </li>
              ))}
            </ul>
          ) : (
            <p className="py-10 text-center text-sm text-[var(--color-text-secondary)]">No low-stock items recorded.</p>
          )}
        </Panel>
      </div>
    </div>
  );
}
