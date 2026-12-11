import { useCallback, useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { ArrowLeft, Plus } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import { MotionCard, MotionPage } from "@/components/ui/MotionPrimitives";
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
    <div>
      <PageHeader
        eyebrow="School account"
        title="Meal orders"
        subtitle="Every weekly meal order your school has placed."
        align="start"
        actions={
          <>
            {abilities.place_orders && (
              <Link to={`/account/schools/${organisationId}/orders/new`} className="sd-btn sd-btn--primary">
                <Plus size={16} aria-hidden="true" /> New order
              </Link>
            )}
            <Link to={`/account/schools/${organisationId}/menus`} className="sd-btn sd-btn--secondary sd-btn--sm">Weekly menus</Link>
            <Link to={`/account/schools/${organisationId}`} className="sd-btn sd-btn--ghost sd-btn--sm">
              <ArrowLeft size={15} aria-hidden="true" /> School account
            </Link>
          </>
        }
      />

      <MotionPage className="sd-container grid max-w-5xl gap-5 py-8 sm:py-10">
        {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error}</p>}

        <div className="sd-tabs" role="tablist" aria-label="Order status">
          {filters.map((filter) => (
            <button
              key={filter.value || "all"}
              type="button"
              role="tab"
              aria-selected={status === filter.value}
              onClick={() => setStatus(filter.value)}
              className="sd-tab"
            >
              {filter.label}
            </button>
          ))}
        </div>

        {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading meal orders…</p>}

        {!loading && !error && orders.length === 0 && (
          <p className="sd-panel text-sm text-[var(--color-text-secondary)]">
            {status ? "No meal orders match this filter." : "You have not placed a school meal order yet."}
          </p>
        )}

        <div className="grid gap-3">
          {orders.map((order) => (
            <MotionCard key={order.id}>
              <Link
                to={`/account/schools/${organisationId}/orders/${order.reference}`}
                className="sd-card block p-4 text-[var(--color-text)] no-underline transition-colors hover:border-[var(--color-accent)] sm:p-5 h-full"
              >
                <div className="flex flex-wrap items-start justify-between gap-2">
                  <div>
                    <p className="sd-headline-sm">{order.reference}</p>
                    <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
                      {order.weekly_menu ? order.weekly_menu.title : "Weekly meal order"}
                      {" · "}
                      {order.service_date_count} service date{order.service_date_count === 1 ? "" : "s"}
                    </p>
                  </div>
                  <div className="flex flex-wrap gap-1.5">
                    <span className="sd-chip sd-chip--accent">{orderStatusLabels[order.status] ?? order.status}</span>
                    <span className="sd-chip">{paymentStatusLabels[order.payment_status] ?? order.payment_status}</span>
                    <span className="sd-chip">{fulfilmentStatusLabels[order.fulfilment_status] ?? order.fulfilment_status}</span>
                  </div>
                </div>
                <div className="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-[var(--color-border)] pt-3 text-sm">
                  <span className="text-[var(--color-text-secondary)]">
                    Submitted {formatDate(order.submitted_at ?? order.created_at)}
                  </span>
                  <span className="font-bold text-[var(--color-text)]">{formatMoney(order.total)}</span>
                </div>
                {order.dietary_summary.safety_critical_count > 0 && (
                  <p className="mt-1 text-xs font-semibold text-[var(--color-danger)]">
                    {order.dietary_summary.safety_critical_count} safety-critical dietary instruction
                    {order.dietary_summary.safety_critical_count === 1 ? "" : "s"}
                  </p>
                )}
              </Link>
            </MotionCard>
          ))}
        </div>

        {!loading && total > orders.length && (
          <p className="text-center text-xs text-[var(--color-text-secondary)]">Showing {orders.length} of {total} orders.</p>
        )}
      </MotionPage>
    </div>
  );
}
