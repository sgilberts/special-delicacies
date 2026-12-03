import { useCallback, useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import customerApi from "@/lib/customerApi";
import { borderStyle, cardClass, primaryButtonClass } from "@/components/school/ui";
import {
  formatDate,
  formatMoney,
  fulfilmentStatusLabels,
  orderStatusLabels,
  paymentStatusLabels,
  type SchoolOrder,
} from "@/components/school/orderTypes";

type Abilities = { view_orders: boolean; place_orders: boolean; approve_orders: boolean };

const filters = [
  { value: "", label: "All" },
  { value: "pending_approval", label: "Awaiting approval" },
  { value: "approved", label: "Approved" },
  { value: "rejected", label: "Rejected" },
  { value: "cancelled", label: "Cancelled" },
];

const statusClass: Record<string, string> = {
  pending_approval: "bg-[var(--color-warning)]/10 text-[var(--color-warning)]",
  approved: "bg-[var(--color-success)]/10 text-[var(--color-success)]",
  rejected: "bg-[var(--color-danger)]/10 text-[var(--color-danger)]",
  cancelled: "bg-[var(--color-surface-muted,rgba(0,0,0,0.05))] text-[var(--color-text-secondary)]",
};

export default function SchoolOrdersPage() {
  const { organisationId } = useParams();
  const [orders, setOrders] = useState<SchoolOrder[]>([]);
  const [abilities, setAbilities] = useState<Abilities>({ view_orders: false, place_orders: false, approve_orders: false });
  const [status, setStatus] = useState("");
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    if (!organisationId) return;
    setLoading(true);
    setError("");
    try {
      const response = await customerApi.get<{ data: SchoolOrder[]; meta: { total: number } }>(
        `/customer/organisations/${organisationId}/school/orders`,
        { params: { per_page: 50, ...(status ? { status } : {}) } },
      );
      setOrders(response.data.data);
      setTotal(response.data.meta.total);
    } catch {
      setError("We could not load your school meal orders.");
    } finally {
      setLoading(false);
    }
  }, [organisationId, status]);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    if (!organisationId) return;
    customerApi
      .get<{ data: { id: number; abilities: Abilities }[] }>("/customer/schools")
      .then((response) => {
        const account = response.data.data.find((row) => row.id === Number(organisationId));
        if (account) setAbilities(account.abilities);
      })
      .catch(() => setAbilities({ view_orders: false, place_orders: false, approve_orders: false }));
  }, [organisationId]);

  return (
    <main className="mx-auto max-w-5xl space-y-5 px-4 py-8 sm:px-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <Link to={`/account/schools/${organisationId}`} className="text-sm font-semibold text-[var(--color-accent)]">← School account</Link>
          <h1 className="mt-2 text-2xl font-bold text-[var(--color-text)]">Meal orders</h1>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Every weekly meal order your school has placed.</p>
        </div>
        <div className="flex flex-wrap gap-2">
          <Link
            to={`/account/schools/${organisationId}/menus`}
            className="inline-flex min-h-11 items-center rounded-xl border px-4 text-sm font-semibold text-[var(--color-text)] no-underline"
            style={borderStyle}
          >
            Weekly menus
          </Link>
          {abilities.place_orders && (
            <Link to={`/account/schools/${organisationId}/orders/new`} className={`${primaryButtonClass} no-underline`}>
              New order
            </Link>
          )}
        </div>
      </div>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}

      <div className="flex flex-wrap gap-2">
        {filters.map((filter) => (
          <button
            key={filter.value || "all"}
            type="button"
            onClick={() => setStatus(filter.value)}
            className={`min-h-10 rounded-xl border px-4 text-sm font-semibold ${
              status === filter.value ? "bg-[var(--color-accent)] text-white" : "bg-[var(--color-surface)] text-[var(--color-text)]"
            }`}
            style={borderStyle}
          >
            {filter.label}
          </button>
        ))}
      </div>

      {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading meal orders…</p>}

      {!loading && !error && orders.length === 0 && (
        <p className="rounded-xl border bg-[var(--color-surface)] p-5 text-sm text-[var(--color-text-secondary)]" style={borderStyle}>
          {status ? "No meal orders match this filter." : "You have not placed a school meal order yet."}
        </p>
      )}

      <div className="space-y-3">
        {orders.map((order) => (
          <Link
            key={order.id}
            to={`/account/schools/${organisationId}/orders/${order.reference}`}
            className={`${cardClass} block no-underline transition hover:border-[var(--color-accent)]`}
            style={borderStyle}
          >
            <div className="flex flex-wrap items-start justify-between gap-2">
              <div>
                <p className="font-bold text-[var(--color-text)]">{order.reference}</p>
                <p className="text-sm text-[var(--color-text-secondary)]">
                  {order.weekly_menu ? order.weekly_menu.title : "Weekly meal order"}
                  {" · "}
                  {order.service_date_count} service date{order.service_date_count === 1 ? "" : "s"}
                </p>
              </div>
              <div className="flex flex-wrap gap-1 text-xs font-semibold">
                <span className={`rounded-full px-3 py-1 ${statusClass[order.status] ?? ""}`}>
                  {orderStatusLabels[order.status] ?? order.status}
                </span>
                <span className="rounded-full bg-[var(--color-surface-muted,rgba(0,0,0,0.05))] px-3 py-1 text-[var(--color-text-secondary)]">
                  {paymentStatusLabels[order.payment_status] ?? order.payment_status}
                </span>
                <span className="rounded-full bg-[var(--color-surface-muted,rgba(0,0,0,0.05))] px-3 py-1 text-[var(--color-text-secondary)]">
                  {fulfilmentStatusLabels[order.fulfilment_status] ?? order.fulfilment_status}
                </span>
              </div>
            </div>
            <div className="flex flex-wrap items-center justify-between gap-2 border-t pt-3 text-sm" style={borderStyle}>
              <span className="text-[var(--color-text-secondary)]">
                Submitted {formatDate(order.submitted_at ?? order.created_at)}
              </span>
              <span className="font-bold text-[var(--color-text)]">{formatMoney(order.total)}</span>
            </div>
            {order.dietary_summary.safety_critical_count > 0 && (
              <p className="text-xs font-semibold text-[var(--color-danger)]">
                {order.dietary_summary.safety_critical_count} safety-critical dietary instruction
                {order.dietary_summary.safety_critical_count === 1 ? "" : "s"}
              </p>
            )}
          </Link>
        ))}
      </div>

      {!loading && total > orders.length && (
        <p className="text-center text-xs text-[var(--color-text-secondary)]">Showing {orders.length} of {total} orders.</p>
      )}
    </main>
  );
}
