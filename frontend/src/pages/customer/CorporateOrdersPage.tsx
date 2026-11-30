import { useEffect, useState } from "react";
import { Link, useParams, useSearchParams } from "react-router-dom";
import customerApi from "@/lib/customerApi";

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
    <main className="mx-auto max-w-5xl space-y-5 px-4 py-8 sm:px-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <Link to="/account/corporate" className="text-sm font-semibold text-[var(--color-accent)]">← Corporate meals</Link>
          <h1 className="mt-2 text-2xl font-bold text-[var(--color-text)]">Corporate orders</h1>
        </div>
        <Link to={`/account/corporate/${organisationId}/orders/new`} className="inline-flex min-h-11 items-center rounded-xl bg-[var(--color-accent)] px-4 text-sm font-semibold text-white no-underline">New meal order</Link>
      </div>

      <div className="flex flex-wrap gap-2">
        {["", "pending_approval", "approved", "rejected", "cancelled"].map((value) => (
          <button key={value || "all"} type="button"
            onClick={() => setSearchParams(value ? { status: value } : {})}
            className={`min-h-11 rounded-xl border px-4 text-sm font-semibold ${status === value ? "bg-[var(--color-accent)] text-white" : "bg-[var(--color-surface)] text-[var(--color-text)]"}`}
            style={{ borderColor: "var(--color-border)" }}>
            {value ? corporateStatusLabels[value] : "All"}
          </button>
        ))}
      </div>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}
      {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading orders…</p>}
      {!loading && !error && orders.length === 0 && (
        <p className="rounded-xl border bg-[var(--color-surface)] p-5 text-sm text-[var(--color-text-secondary)]" style={{ borderColor: "var(--color-border)" }}>No corporate orders yet.</p>
      )}

      <div className="space-y-3">
        {orders.map((order) => (
          <Link key={order.reference} to={`/account/corporate/${organisationId}/orders/${order.reference}`}
            className="grid gap-2 rounded-xl border bg-[var(--color-surface)] p-4 text-[var(--color-text)] no-underline hover:border-[var(--color-accent)] sm:grid-cols-[1fr_auto] sm:items-center"
            style={{ borderColor: "var(--color-border)" }}>
            <div>
              <p className="font-mono text-xs text-[var(--color-text-secondary)]">{order.reference}</p>
              <p className="font-bold">{order.days.length} service date{order.days.length === 1 ? "" : "s"} · {order.days.reduce((sum, day) => sum + day.items.reduce((inner, item) => inner + item.quantity, 0), 0)} meals</p>
              <p className="text-sm text-[var(--color-text-secondary)]">
                {order.days[0]?.service_date ?? ""}{order.days.length > 1 ? ` – ${order.days[order.days.length - 1].service_date}` : ""} · {order.days[0]?.fulfilment_method === "delivery" ? "Delivery" : "Collection"}
              </p>
            </div>
            <div className="flex flex-wrap items-center gap-3 sm:justify-end">
              <span className="rounded-full bg-[var(--color-accent)]/10 px-3 py-1 text-xs font-bold text-[var(--color-accent)]">{corporateStatusLabels[order.status] ?? order.status}</span>
              <span className="text-xs text-[var(--color-text-secondary)]">{paymentStateLabels[order.financials.payment_state] ?? order.financials.payment_state}</span>
              <span className="font-bold">{order.currency === "GHS" ? "GH₵" : order.currency} {order.total}</span>
            </div>
          </Link>
        ))}
      </div>
    </main>
  );
}
