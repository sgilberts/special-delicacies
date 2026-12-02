import { useState, useEffect, useCallback } from "react";
import { Link } from "react-router-dom";
import {
  ShoppingBag,
  TrendingUp,
  Clock,
  Truck,
  Users,
  UtensilsCrossed,
  Table2,
  AlertCircle,
  ArrowRight,
  RefreshCw,
  DollarSign,
  ClipboardList,
} from "lucide-react";
import { cachedGet } from "@/lib/api";
import type { AdminDashboardStats, ApiResponse } from "@/types/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";

type PeriodOption = "today" | "this_week" | "this_month" | "all_time";

const PERIOD_OPTIONS: { id: PeriodOption; label: string }[] = [
  { id: "today", label: "Today" },
  { id: "this_week", label: "This Week" },
  { id: "this_month", label: "This Month" },
  { id: "all_time", label: "All Time" },
];

const PIPELINE_STAGES: { key: keyof AdminDashboardStats["orders"]; label: string; tone: string }[] = [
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
  const { user } = useAuth();
  const userPermissions = user?.permissions ?? [];
  const canViewStaff = hasAnyPermission(userPermissions, ["staff.view", "staff.manage"]);
  const canManageRoles = hasAnyPermission(userPermissions, ["roles.manage"]);
  const [stats, setStats] = useState<AdminDashboardStats | null>(null);
  const [period, setPeriod] = useState<PeriodOption>("today");
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    document.title = "Administration Dashboard | Special Delicacies";
  }, []);

  const fetchStats = useCallback(
    async (showRefreshIndicator = false) => {
      if (showRefreshIndicator) {
        setRefreshing(true);
      } else {
        setLoading(true);
      }
      setError(null);

      try {
        const response = await cachedGet<ApiResponse<AdminDashboardStats>>(`/admin/dashboard/stats?period=${period}`, 10_000);
        if (response.data.success && response.data.data) {
          setStats(response.data.data);
        } else {
          setError("Failed to load dashboard operational statistics.");
        }
      } catch (err: unknown) {
        const message =
          err instanceof Error
            ? err.message
            : "An unexpected error occurred while loading dashboard metrics.";
        setError(message);
      } finally {
        setLoading(false);
        setRefreshing(false);
      }
    },
    [period]
  );

  useEffect(() => {
    fetchStats();
  }, [fetchStats]);

  const formatCurrency = (val: string | number) => {
    const num = typeof val === "string" ? parseFloat(val) : val;
    return isNaN(num) ? "GH₵ 0.00" : `GH₵ ${num.toFixed(2)}`;
  };

  return (
    <div className="space-y-6">
      {/* Header and period controls */}
      <header className="flex flex-col gap-4 border-b border-[var(--color-border)] pb-5 lg:flex-row lg:items-end lg:justify-between">
        <div>
          <span className="sd-eyebrow">Administration</span>
          <h1 className="sd-headline-lg mt-1 text-[var(--color-text)]">Operational dashboard</h1>
          <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
            Central operational overview and restaurant metrics
          </p>
        </div>

        <div className="flex items-center gap-2">
          <div className="sd-tabs" role="tablist" aria-label="Reporting period">
            {PERIOD_OPTIONS.map((item) => (
              <button
                key={item.id}
                type="button"
                role="tab"
                aria-selected={period === item.id}
                onClick={() => setPeriod(item.id)}
                className="sd-tab"
              >
                {item.label}
              </button>
            ))}
          </div>

          <button
            type="button"
            onClick={() => fetchStats(true)}
            disabled={loading || refreshing}
            className="sd-btn sd-btn--ghost sd-btn--icon"
            title="Refresh statistics"
            aria-label="Refresh statistics"
          >
            <RefreshCw size={18} className={refreshing ? "animate-spin text-[var(--color-accent)]" : ""} />
          </button>
        </div>
      </header>

      {error && (
        <div
          role="alert"
          className="sd-panel flex items-center justify-between gap-4 border-[color-mix(in_srgb,var(--color-danger)_35%,transparent)]"
        >
          <div className="flex items-center gap-3">
            <AlertCircle className="shrink-0 text-[var(--color-danger)]" size={20} />
            <p className="sd-body text-[var(--color-danger)]">{error}</p>
          </div>
          <button type="button" onClick={() => fetchStats()} className="sd-btn sd-btn--danger sd-btn--sm">
            Retry
          </button>
        </div>
      )}

      {loading && !stats && (
        <div className="animate-pulse space-y-6">
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            {[1, 2, 3, 4].map((i) => (
              <div key={i} className="sd-panel h-28" />
            ))}
          </div>
          <div className="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-8">
            {[1, 2, 3, 4, 5, 6, 7, 8].map((i) => (
              <div key={i} className="sd-inset h-20" />
            ))}
          </div>
          <div className="sd-panel h-64" />
        </div>
      )}

      {stats && (
        <div className="space-y-6">
          {/* Headline metrics */}
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <div className="sd-panel flex flex-col justify-between gap-4">
              <div className="flex items-start justify-between gap-3">
                <span className="sd-label-sm uppercase tracking-[0.08em] text-[var(--color-text-secondary)]">
                  Total Sales
                </span>
                <span className="sd-inset flex h-10 w-10 shrink-0 items-center justify-center text-[var(--color-accent)]">
                  <TrendingUp size={18} />
                </span>
              </div>
              <div>
                <p className="sd-headline-md text-[var(--color-text)]">
                  {stats.financials ? formatCurrency(stats.financials.total_sales) : "Restricted"}
                </p>
                <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
                  {stats.financials
                    ? "From completed transactions"
                    : "Financial access is not assigned to your role."}
                </p>
              </div>
            </div>

            <div className="sd-panel flex flex-col justify-between gap-4">
              <div className="flex items-start justify-between gap-3">
                <span className="sd-label-sm uppercase tracking-[0.08em] text-[var(--color-text-secondary)]">
                  Total Orders
                </span>
                <span className="sd-inset flex h-10 w-10 shrink-0 items-center justify-center text-[var(--color-accent)]">
                  <ShoppingBag size={18} />
                </span>
              </div>
              <div>
                <p className="sd-headline-md text-[var(--color-text)]">{stats.orders.total}</p>
                <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
                  {stats.breakdown.dine_in.total} Dine-in · {stats.breakdown.delivery.total} Delivery
                </p>
              </div>
            </div>

            <div className="sd-panel flex flex-col justify-between gap-4">
              <div className="flex items-start justify-between gap-3">
                <span className="sd-label-sm uppercase tracking-[0.08em] text-[var(--color-text-secondary)]">
                  Cash Awaiting Confirmation
                </span>
                <span className="sd-inset flex h-10 w-10 shrink-0 items-center justify-center text-[var(--status-pending)]">
                  <DollarSign size={18} />
                </span>
              </div>
              <div>
                <p className="sd-headline-md" style={{ color: "var(--status-pending)" }}>
                  {stats.financials
                    ? formatCurrency(stats.financials.cash_awaiting_confirmation_amount)
                    : "Restricted"}
                </p>
                <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
                  {stats.financials
                    ? `${stats.financials.cash_awaiting_confirmation_count} orders delivered, awaiting cash receipt`
                    : "Financial access is not assigned to your role."}
                </p>
              </div>
            </div>

            <div className="sd-panel flex flex-col justify-between gap-4">
              <div className="flex items-start justify-between gap-3">
                <span className="sd-label-sm uppercase tracking-[0.08em] text-[var(--color-text-secondary)]">
                  Active Staff
                </span>
                <span className="sd-inset flex h-10 w-10 shrink-0 items-center justify-center text-[var(--color-accent)]">
                  <Users size={18} />
                </span>
              </div>
              <div>
                <p className="sd-headline-md text-[var(--color-text)]">
                  {stats.resources.active_staff}{" "}
                  <span className="sd-body font-normal text-[var(--color-text-secondary)]">
                    / {stats.resources.total_staff} total
                  </span>
                </p>
                <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
                  {stats.resources.active_tables} tables · {stats.resources.active_menu_items} dishes available
                </p>
              </div>
            </div>
          </div>

          {/* Order pipeline */}
          <section className="sd-panel">
            <div className="mb-4 flex items-center justify-between gap-3">
              <h2 className="sd-headline-sm flex items-center gap-2 text-[var(--color-text)]">
                <ClipboardList size={18} className="text-[var(--color-accent)]" />
                Live Order Pipeline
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
                    {stats.orders[stage.key]}
                  </span>
                </div>
              ))}
            </div>
          </section>

          {/* Resources and recent orders */}
          <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
            <section className="sd-panel space-y-4">
              <h2 className="sd-headline-sm flex items-center gap-2 text-[var(--color-text)]">
                <UtensilsCrossed size={18} className="text-[var(--color-accent)]" />
                Restaurant Operational Assets
              </h2>

              <div className="space-y-3">
                <div className="sd-inset flex items-center justify-between gap-3 p-3">
                  <div className="flex items-center gap-3">
                    <span className="flex h-9 w-9 items-center justify-center rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-accent)_14%,transparent)] text-[var(--color-accent)]">
                      <UtensilsCrossed size={16} />
                    </span>
                    <div>
                      <p className="sd-label text-[var(--color-text)]">Active Menu Items</p>
                      <p className="sd-body text-[var(--color-text-secondary)]">Dishes currently available</p>
                    </div>
                  </div>
                  <div className="text-right">
                    <span className="sd-label text-[var(--color-text)]">{stats.resources.active_menu_items}</span>
                    <span className="sd-body block text-[var(--color-text-secondary)]">
                      / {stats.resources.total_menu_items} total
                    </span>
                  </div>
                </div>

                <div className="sd-inset flex items-center justify-between gap-3 p-3">
                  <div className="flex items-center gap-3">
                    <span className="flex h-9 w-9 items-center justify-center rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-accent)_14%,transparent)] text-[var(--color-accent)]">
                      <Table2 size={16} />
                    </span>
                    <div>
                      <p className="sd-label text-[var(--color-text)]">Dining Tables</p>
                      <p className="sd-body text-[var(--color-text-secondary)]">Active dine-in tables</p>
                    </div>
                  </div>
                  <div className="text-right">
                    <span className="sd-label text-[var(--color-text)]">{stats.resources.active_tables}</span>
                    <span className="sd-body block text-[var(--color-text-secondary)]">
                      / {stats.resources.total_tables} total
                    </span>
                  </div>
                </div>

                <div className="sd-inset flex items-center justify-between gap-3 p-3">
                  <div className="flex items-center gap-3">
                    <span className="flex h-9 w-9 items-center justify-center rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-accent)_14%,transparent)] text-[var(--color-accent)]">
                      <Truck size={16} />
                    </span>
                    <div>
                      <p className="sd-label text-[var(--color-text)]">Delivery Activity</p>
                      <p className="sd-body text-[var(--color-text-secondary)]">Active in delivery workflow</p>
                    </div>
                  </div>
                  <div className="text-right">
                    <span className="sd-label text-[var(--color-text)]">{stats.breakdown.delivery.active}</span>
                    <span className="sd-body block text-[var(--color-text-secondary)]">
                      / {stats.breakdown.delivery.total} total
                    </span>
                  </div>
                </div>
              </div>

              <div className="flex flex-wrap gap-2 border-t border-[var(--color-border)] pt-4">
                {canViewStaff && (
                  <Link to="/admin/staff" className="sd-btn sd-btn--ghost sd-btn--sm">
                    Manage Staff
                  </Link>
                )}
                {canManageRoles && (
                  <Link to="/admin/roles" className="sd-btn sd-btn--ghost sd-btn--sm">
                    Roles &amp; Permissions
                  </Link>
                )}
                <Link to="/admin/settings" className="sd-btn sd-btn--ghost sd-btn--sm">
                  Restaurant Settings
                </Link>
                <Link to="/admin/content" className="sd-btn sd-btn--ghost sd-btn--sm">
                  Website Content
                </Link>
                <Link to="/admin/audit-logs" className="sd-btn sd-btn--ghost sd-btn--sm">
                  Audit Trail
                </Link>
              </div>
            </section>

            <section className="sd-panel lg:col-span-2">
              <div className="mb-4 flex items-center justify-between gap-3">
                <h2 className="sd-headline-sm flex items-center gap-2 text-[var(--color-text)]">
                  <Clock size={18} className="text-[var(--color-accent)]" />
                  Recent Operational Orders
                </h2>
                <Link to="/admin/orders" className="sd-btn sd-btn--ghost sd-btn--sm">
                  View All <ArrowRight size={14} aria-hidden="true" />
                </Link>
              </div>

              {stats.recent_orders.length === 0 ? (
                <p className="sd-body py-12 text-center text-[var(--color-text-secondary)]">
                  No orders recorded for this period.
                </p>
              ) : (
                <div className="sd-table-wrap">
                  <table className="sd-table">
                    <thead>
                      <tr>
                        <th>Order</th>
                        <th>Type</th>
                        <th>Customer / Location</th>
                        <th>Total</th>
                        <th>Status</th>
                        <th>Payment</th>
                      </tr>
                    </thead>
                    <tbody>
                      {stats.recent_orders.map((ord) => (
                        <tr key={ord.id}>
                          <td data-card-title={`#${ord.order_number}`}>
                            <Link
                              to={`/admin/orders?search=${ord.order_number}`}
                              className="font-mono font-bold text-[var(--color-accent)] hover:underline"
                            >
                              #{ord.order_number}
                            </Link>
                          </td>
                          <td data-label="Type" className="capitalize text-[var(--color-text-secondary)]">
                            {ord.order_type === "dine_in"
                              ? "Dine-in"
                              : ord.order_type === "pickup"
                                ? "Customer pickup"
                                : "Delivery"}
                          </td>
                          <td data-label="Customer">
                            <span className="block font-semibold">{ord.customer_name}</span>
                            <span className="block text-xs text-[var(--color-text-secondary)]">
                              {ord.table?.table_number
                                ? `Table ${ord.table.table_number}`
                                : ord.delivery_zone?.name ?? "Delivery"}
                            </span>
                          </td>
                          <td data-label="Total" className="font-semibold">
                            {formatCurrency(ord.total)}
                          </td>
                          <td data-label="Status">
                            <span className={statusChipClass(ord.status)}>
                              {ord.status.replace(/_/g, " ")}
                            </span>
                          </td>
                          <td data-label="Payment">
                            <span
                              className={`sd-status ${
                                ord.payment_status === "paid" ? "sd-status--completed" : "sd-status--pending"
                              }`}
                            >
                              {ord.payment_status === "paid"
                                ? `Paid${ord.payment_details?.gateway_name ? ` via ${ord.payment_details.gateway_name}` : ""}`
                                : ord.payment_method === "gateway"
                                  ? "Gateway Pending"
                                  : "Cash Pending"}
                            </span>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </section>
          </div>
        </div>
      )}
    </div>
  );
}
