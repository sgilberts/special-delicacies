import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import {
  AlertCircle,
  ArrowRight,
  ChefHat,
  ClipboardList,
  DollarSign,
  RefreshCw,
  ShoppingBag,
  TrendingUp,
  Truck,
  Users,
  Utensils,
  UtensilsCrossed,
} from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import type { OrderRecord } from "@/types/api";
import { formatCedis, getSpiceTileAccent } from "@/lib/hospitality";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import PageHeader from "@/components/public/PageHeader";
import ServiceOverview from "@/components/services/ServiceOverview";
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

const PIPELINE_STAGES: { key: keyof DashboardStats["orders"]; label: string; tone: string }[] = [
  { key: "pending", label: "Pending", tone: "var(--status-pending)" },
  { key: "confirmed", label: "Confirmed", tone: "var(--status-confirmed)" },
  { key: "preparing", label: "Preparing", tone: "var(--status-preparing)" },
  { key: "ready", label: "Ready", tone: "var(--status-ready)" },
  { key: "out_for_delivery", label: "On Route", tone: "var(--status-delivery)" },
  { key: "delivered", label: "Delivered", tone: "var(--status-delivered)" },
  { key: "completed", label: "Completed", tone: "var(--status-completed)" },
  { key: "cancelled", label: "Cancelled", tone: "var(--status-cancelled)" },
];

const KNOWN_STATUSES = new Set([
  "pending",
  "confirmed",
  "preparing",
  "ready",
  "out_for_delivery",
  "delivered",
  "completed",
  "cancelled",
]);

function statusChipClass(status: string) {
  return KNOWN_STATUSES.has(status) ? `sd-status sd-status--${status}` : "sd-status";
}

export default function AdminDashboardPage() {
  const restaurantName = useRestaurantName();
  const { user } = useAuth();
  const [stats, setStats] = useState<DashboardStats | null>(null);
  const [analytics, setAnalytics] = useState<Analytics | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [days, setDays] = useState(14);
  const [refresh, setRefresh] = useState(0);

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

  const recentOrders = stats?.recent_orders ?? [];
  const showRevenue = Boolean(analytics?.permissions.financials);
  const financials = stats?.financials;

  // The widget shows only the orders the stats endpoint returns, so the shared
  // table sorts and pages that small set in compact density.
  const recentOrderColumns: DataTableColumn<OrderRecord>[] = [
    {
      key: "order",
      label: "Order",
      cardTitle: true,
      sortValue: (order) => order.order_number,
      sortType: "reference",
      render: (order) => (
        <Link to={`/admin/orders?search=${order.order_number}`} className="font-mono font-bold text-[var(--color-accent)] hover:underline">
          #{order.order_number}
        </Link>
      ),
    },
    {
      key: "type",
      label: "Type",
      sortValue: (order) => order.order_type,
      sortType: "text",
      render: (order) => (
        <span className="capitalize text-[var(--color-text-secondary)]">{order.order_type.replace("_", " ")}</span>
      ),
    },
    {
      key: "customer",
      label: "Customer / location",
      sortValue: (order) => order.customer_name,
      sortType: "text",
      render: (order) => (
        <>
          <span className="block font-semibold">{order.customer_name}</span>
          <span className="block text-xs text-[var(--color-text-secondary)]">{order.delivery_zone_name ?? "Dine-in"}</span>
        </>
      ),
    },
    {
      key: "total",
      label: "Total",
      align: "right",
      sortValue: (order) => order.total_amount,
      sortType: "currency",
      render: (order) => <span className="font-semibold tabular-nums">{formatCedis(order.total_amount)}</span>,
    },
    {
      key: "status",
      label: "Status",
      sortValue: (order) => order.status,
      sortType: "status",
      render: (order) => <span className={statusChipClass(order.status)}>{order.status.replace(/_/g, " ")}</span>,
    },
    {
      key: "payment",
      label: "Payment",
      sortValue: (order) => order.payment_status,
      sortType: "status",
      render: (order) => (
        <span className={`sd-status ${order.payment_status === "paid" ? "sd-status--completed" : "sd-status--pending"}`}>
          {order.payment_status === "paid" ? "Paid" : order.payment_method === "gateway" ? "Gateway pending" : "Cash pending"}
        </span>
      ),
    },
  ];

  const metric = (label: string, value: string, hint: string, icon: React.ReactNode, tone?: string) => (
    <div className="sd-panel flex flex-col justify-between gap-4">
      <div className="flex items-start justify-between gap-3">
        <span className="sd-label-sm uppercase tracking-[0.08em] text-[var(--color-text-secondary)]">{label}</span>
        <span className="sd-inset flex h-10 w-10 shrink-0 items-center justify-center text-[var(--color-accent)]">{icon}</span>
      </div>
      <div>
        <p className="sd-headline-md tabular-nums" style={tone ? { color: tone } : undefined}>{value}</p>
        <p className="sd-body mt-1 text-[var(--color-text-secondary)]">{hint}</p>
      </div>
    </div>
  );

  return (
    <div className="space-y-6">
      <PageHeader
        eyebrow="Administration"
        title={`Welcome back, ${user?.name || "Team"}`}
        subtitle={`Live ${restaurantName} operational snapshot across kitchen, floor, delivery and reservations.`}
        align="start"
        actions={
          <>
            <Tooltip label="Reload the dashboard figures">
              <button type="button" onClick={() => { void load(days); setRefresh((count) => count + 1); }} className="sd-btn sd-btn--ghost sd-btn--sm" disabled={loading} aria-label="Reload the dashboard figures">
                <RefreshCw size={15} className={loading ? "animate-spin" : ""} aria-hidden="true" /> Refresh
              </button>
            </Tooltip>
            <Link to="/admin/orders" className="sd-btn sd-btn--primary sd-btn--sm">
              Order oversight
            </Link>
          </>
        }
      />

      {error && (
        <div role="alert" className="sd-panel flex flex-wrap items-center justify-between gap-4 border-[color-mix(in_srgb,var(--color-danger)_35%,transparent)]">
          <div className="flex items-center gap-3">
            <AlertCircle className="shrink-0 text-[var(--color-danger)]" size={20} aria-hidden="true" />
            <p className="sd-body text-[var(--color-danger)]">{error}</p>
          </div>
          <button type="button" onClick={() => void load(days)} className="sd-btn sd-btn--danger sd-btn--sm">Retry</button>
        </div>
      )}

      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        {metric(
          "Total Sales",
          loading ? "—" : financials ? formatCedis(financials.total_sales) : "Restricted",
          financials ? "From completed transactions" : "Financial access is not assigned to your role.",
          <TrendingUp size={18} aria-hidden="true" />,
        )}
        {metric(
          "Total Orders",
          loading ? "—" : String(stats?.orders.total ?? 0),
          `${stats?.breakdown.dine_in.total ?? 0} dine-in · ${stats?.breakdown.delivery.total ?? 0} delivery`,
          <ShoppingBag size={18} aria-hidden="true" />,
        )}
        {metric(
          "Cash Awaiting Confirmation",
          loading ? "—" : financials ? formatCedis(financials.cash_awaiting_confirmation_amount) : "Restricted",
          financials
            ? `${financials.cash_awaiting_confirmation_count} orders delivered, awaiting cash receipt`
            : "Financial access is not assigned to your role.",
          <DollarSign size={18} aria-hidden="true" />,
          "var(--status-pending)",
        )}
        {metric(
          "Active Staff",
          loading ? "—" : `${stats?.resources.active_staff ?? 0} / ${stats?.resources.total_staff ?? 0}`,
          `${stats?.resources.active_tables ?? 0} tables · ${stats?.resources.active_menu_items ?? 0} dishes available`,
          <Users size={18} aria-hidden="true" />,
        )}
      </div>

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        {QUICK_LAUNCH.map((card, index) => {
          const accent = getSpiceTileAccent(index);
          const Icon = card.icon;
          return (
            <Link
              key={card.to}
              to={card.to}
              className="sd-card group flex flex-col justify-between gap-4 p-4 text-[var(--color-text)] no-underline transition-colors hover:border-[var(--color-accent)]"
            >
              <div className="flex items-center justify-between">
                <span className={`grid h-10 w-10 place-items-center rounded-xl border ${accent.bg} ${accent.text} ${accent.border}`}>
                  <Icon size={18} aria-hidden="true" />
                </span>
                <ArrowRight size={16} className="text-[var(--color-text-secondary)] transition-transform group-hover:translate-x-0.5" aria-hidden="true" />
              </div>
              <div>
                <p className="sd-headline-sm">{card.label}</p>
                <p className="mt-1 text-xs leading-relaxed text-[var(--color-text-secondary)]">{card.desc}</p>
              </div>
            </Link>
          );
        })}
      </div>

      <ServiceOverview refresh={refresh} />

      <section className="sd-panel">
        <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
          <h2 className="sd-headline-sm flex items-center gap-2 text-[var(--color-text)]">
            <ClipboardList size={18} className="text-[var(--color-accent)]" aria-hidden="true" />
            Live order pipeline
          </h2>
          <Link to="/admin/orders" className="sd-btn sd-btn--ghost sd-btn--sm">
            View all orders <ArrowRight size={14} aria-hidden="true" />
          </Link>
        </div>
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-8">
          {PIPELINE_STAGES.map((stage) => (
            <div key={stage.key} className="sd-inset flex flex-col gap-1 p-3 text-center">
              <span className="sd-label-sm text-[var(--color-text-secondary)]">{stage.label}</span>
              <span className="sd-headline-sm" style={{ color: stage.tone }}>
                {stats?.orders[stage.key] ?? 0}
              </span>
            </div>
          ))}
        </div>
      </section>

      <section className="sd-panel">
        <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 className="sd-headline-sm text-[var(--color-text)]">Sales &amp; order trends</h2>
            <p className="sd-body text-[var(--color-text-secondary)]">
              {analytics ? `${analytics.range.from} to ${analytics.range.to} · aggregated from recorded orders` : "Aggregated from recorded orders"}
            </p>
          </div>
          <div className="sd-tabs" role="tablist" aria-label="Reporting range">
            {RANGE_OPTIONS.map((option) => (
              <button
                key={option.days}
                type="button"
                role="tab"
                aria-selected={days === option.days}
                onClick={() => setDays(option.days)}
                className="sd-tab"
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
              <p className="sd-label-sm uppercase tracking-wider text-[var(--color-text-secondary)]">Orders in range</p>
              <p className="sd-headline-sm tabular-nums">{analytics.kpis.total_orders}</p>
            </div>
            <div>
              <p className="sd-label-sm uppercase tracking-wider text-[var(--color-text-secondary)]">Average order value</p>
              <p className="sd-headline-sm tabular-nums">
                {analytics.kpis.average_order_value ? formatCedis(analytics.kpis.average_order_value) : "Restricted"}
              </p>
            </div>
            <div>
              <p className="sd-label-sm uppercase tracking-wider text-[var(--color-text-secondary)]">Paid orders</p>
              <p className="sd-headline-sm tabular-nums">{analytics.kpis.paid_orders}</p>
            </div>
          </div>
        )}
      </section>

      <div className="grid gap-4 lg:grid-cols-2">
        <section className="sd-panel">
          <h2 className="sd-headline-sm text-[var(--color-text)]">Order status</h2>
          <p className="sd-body mb-2 text-[var(--color-text-secondary)]">Every recorded order in the selected period.</p>
          <CompositionDonut data={(analytics?.status_distribution ?? []).map((item) => ({ label: item.label, count: item.count }))} />
        </section>
        <section className="sd-panel">
          <h2 className="sd-headline-sm text-[var(--color-text)]">Payment methods</h2>
          <p className="sd-body mb-2 text-[var(--color-text-secondary)]">How guests chose to pay for non-cancelled orders.</p>
          <CompositionDonut data={(analytics?.payment_methods ?? []).map((item) => ({ label: item.label, count: item.count }))} />
        </section>
      </div>

      <div className="grid gap-4 lg:grid-cols-2">
        <section className="sd-panel">
          <h2 className="sd-headline-sm text-[var(--color-text)]">Top-selling items</h2>
          <p className="sd-body mb-2 text-[var(--color-text-secondary)]">Ranked by quantity from order line snapshots.</p>
          <TopItemsBar data={analytics?.top_items ?? []} showRevenue={showRevenue} />
        </section>
        <section className="sd-panel">
          <h2 className="sd-headline-sm text-[var(--color-text)]">Sales by category</h2>
          <p className="sd-body mb-2 text-[var(--color-text-secondary)]">Items sold across the live menu categories.</p>
          <CategorySalesBar data={analytics?.category_sales ?? []} />
        </section>
      </div>

      <div className="grid gap-4 lg:grid-cols-3">
        <section className="sd-panel lg:col-span-2">
          <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
            <h2 className="sd-headline-sm flex items-center gap-2 text-[var(--color-text)]">
              <ShoppingBag size={18} className="text-[var(--color-accent)]" aria-hidden="true" />
              Recent operational orders
            </h2>
            <Link to="/admin/orders" className="sd-btn sd-btn--ghost sd-btn--sm">
              View all <ArrowRight size={14} aria-hidden="true" />
            </Link>
          </div>
          <DataTable
            columns={recentOrderColumns}
            rows={recentOrders}
            rowKey={(order) => order.id}
            caption={`${restaurantName} recent operational orders`}
            emptyLabel={`No ${restaurantName} orders recorded for this period.`}
            density="compact"
            defaultPageSize={5}
          />
        </section>

        <section className="sd-panel">
          <h2 className="sd-headline-sm flex items-center gap-2 text-[var(--color-text)]">
            <UtensilsCrossed size={18} className="text-[var(--color-accent)]" aria-hidden="true" />
            Low stock
          </h2>
          <p className="sd-body mb-3 text-[var(--color-text-secondary)]">Items at or below their minimum level.</p>
          {analytics?.low_stock.length ? (
            <ul className="grid gap-2.5">
              {analytics.low_stock.map((item) => (
                <li key={item.name} className="sd-inset p-3">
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
        </section>
      </div>
    </div>
  );
}
