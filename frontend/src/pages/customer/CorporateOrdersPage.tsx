import { useEffect, useState } from "react";
import { Link, useParams, useSearchParams } from "react-router-dom";
import { ArrowLeft, Plus } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import { MotionCard, MotionPage } from "@/components/ui/MotionPrimitives";

type Order = {
  reference: string;
  status: string;
  approval_required: boolean;
  total: string;
  currency: string;
  days: { service_date: string; fulfilment_method: string; items: { item_name: string; quantity: number }[] }[];
  order: { order_number: string; status: string; payment_status: string } | null;
  invoice: { document_number: string; status: string; total: string } | null;
  financials: { outstanding_balance: string; payment_state: string };
  submitted_at: string | null;
  rejection_reason: string | null;
};

const corporateStatusLabels: Record<string, string> = {
  pending_approval: "Awaiting approval",
  approved: "Approved",
  rejected: "Rejected",
  cancelled: "Cancelled",
};

const paymentStateLabels: Record<string, string> = {
  unpaid: "Unpaid", partially_paid: "Part paid", fully_paid: "Paid",
};

export default function CorporateOrdersPage() {
  const { organisationId } = useParams();
  const [searchParams, setSearchParams] = useSearchParams();
  const status = searchParams.get("status") ?? "";
  const [orders, setOrders] = useState<Order[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    if (!organisationId) return;
    setLoading(true);
    customerApi.get<{ data: Order[] }>(`/customer/organisations/${organisationId}/corporate-orders`, { params: status ? { status } : {} })
      .then((response) => setOrders(response.data.data))
      .catch(() => setError("We could not load the corporate orders for this organisation."))
      .finally(() => setLoading(false));
  }, [organisationId, status]);

  return (
    <div>
      <PageHeader
        eyebrow="Corporate meals"
        title="Corporate orders"
        subtitle="Every meal order placed for this organisation, with its approval and payment state."
        align="start"
        actions={
          <>
            <Link to={`/account/corporate/${organisationId}/orders/new`} className="sd-btn sd-btn--primary">
              <Plus size={16} aria-hidden="true" /> New meal order
            </Link>
            <Link to="/account/corporate" className="sd-btn sd-btn--ghost sd-btn--sm">
              <ArrowLeft size={15} aria-hidden="true" /> Corporate meals
            </Link>
          </>
        }
      />

      <MotionPage className="sd-container grid max-w-5xl gap-5 py-8 sm:py-10">
        <div className="sd-tabs" role="tablist" aria-label="Order status">
          {["", "pending_approval", "approved", "rejected", "cancelled"].map((value) => (
            <button
              key={value || "all"}
              type="button"
              role="tab"
              aria-selected={status === value}
              onClick={() => setSearchParams(value ? { status: value } : {})}
              className="sd-tab"
            >
              {value ? corporateStatusLabels[value] : "All"}
            </button>
          ))}
        </div>

        {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error}</p>}
        {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading orders…</p>}
        {!loading && !error && orders.length === 0 && (
          <p className="sd-panel text-sm text-[var(--color-text-secondary)]">No corporate orders yet.</p>
        )}

        <div className="grid gap-3">
          {orders.map((order) => (
            <MotionCard key={order.reference}>
              <Link
                to={`/account/corporate/${organisationId}/orders/${order.reference}`}
                className="sd-card grid gap-3 p-4 text-[var(--color-text)] no-underline transition-colors hover:border-[var(--color-accent)] sm:grid-cols-[1fr_auto] sm:items-center sm:p-5"
              >
                <div className="min-w-0">
                  <p className="font-mono text-xs text-[var(--color-text-secondary)]">{order.reference}</p>
                  <p className="sd-headline-sm mt-1">{order.days.length} service date{order.days.length === 1 ? "" : "s"} · {order.days.reduce((sum, day) => sum + day.items.reduce((inner, item) => inner + item.quantity, 0), 0)} meals</p>
                  <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
                    {order.days[0]?.service_date ?? ""}{order.days.length > 1 ? ` – ${order.days[order.days.length - 1].service_date}` : ""} · {order.days[0]?.fulfilment_method === "delivery" ? "Delivery" : "Collection"}
                  </p>
                </div>
                <div className="flex flex-wrap items-center gap-3 sm:flex-col sm:items-end sm:gap-1.5">
                  <span className="sd-chip sd-chip--accent">{corporateStatusLabels[order.status] ?? order.status}</span>
                  <span className="text-xs text-[var(--color-text-secondary)]">{paymentStateLabels[order.financials.payment_state] ?? order.financials.payment_state}</span>
                  <span className="sd-label-lg font-bold">{order.currency === "GHS" ? "GH₵" : order.currency} {order.total}</span>
                </div>
              </Link>
            </MotionCard>
          ))}
        </div>
      </MotionPage>
    </div>
  );
}
