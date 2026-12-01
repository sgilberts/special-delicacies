import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import customerApi from "@/lib/customerApi";

type Request = {
  reference: string;
  status: string;
  event_name: string;
  event_date: string;
  service_time: string | null;
  guest_count: number | null;
  fulfilment_method: string;
  quotation: { document_number: string; status: string; total: string | null; currency: string } | null;
  order: { order_number: string; status: string } | null;
};

const statusLabels: Record<string, string> = {
  received: "Received", under_review: "Under review", awaiting_clarification: "Awaiting clarification",
  quotation_preparation: "Preparing quotation", quotation_issued: "Quotation awaiting approval",
  awaiting_payment: "Awaiting payment", confirmed: "Confirmed", in_progress: "In production",
  completed: "Completed", declined: "Declined", cancelled: "Cancelled",
};

export default function CustomerCateringPage() {
  const [requests, setRequests] = useState<Request[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    customerApi.get<{ data: Request[] }>("/customer/catering")
      .then((response) => setRequests(response.data.data))
      .catch(() => setError("We could not load your catering requests. Please sign in again."))
      .finally(() => setLoading(false));
  }, []);

  return (
    <main className="mx-auto max-w-5xl space-y-5 px-4 py-8 sm:px-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <Link to="/account" className="text-sm font-semibold text-[var(--color-accent)]">← Your account</Link>
          <h1 className="mt-2 text-2xl font-bold text-[var(--color-text)]">Catering &amp; bulk orders</h1>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Track requests, approve quotations and follow your event orders.</p>
        </div>
        <Link to="/catering" className="inline-flex min-h-11 items-center rounded-xl bg-[var(--color-accent)] px-4 text-sm font-semibold text-white no-underline">New catering request</Link>
      </div>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}
      {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading your requests…</p>}
      {!loading && !error && requests.length === 0 && (
        <p className="rounded-xl border bg-[var(--color-surface)] p-5 text-sm text-[var(--color-text-secondary)]" style={{ borderColor: "var(--color-border)" }}>
          You have no catering requests yet. <Link to="/catering" className="font-semibold text-[var(--color-accent)]">Plan your first event</Link>.
        </p>
      )}

      <div className="space-y-3">
        {requests.map((request) => (
          <Link key={request.reference} to={`/account/catering/${request.reference}`} className="grid gap-2 rounded-xl border bg-[var(--color-surface)] p-4 text-[var(--color-text)] no-underline hover:border-[var(--color-accent)] sm:grid-cols-[1fr_auto] sm:items-center" style={{ borderColor: "var(--color-border)" }}>
            <div>
              <h2 className="font-bold">{request.event_name}</h2>
              <p className="text-sm text-[var(--color-text-secondary)]">
                {request.event_date}{request.service_time ? ` · ${request.service_time}` : ""}{request.guest_count ? ` · ${request.guest_count} guests` : ""} · {request.fulfilment_method === "delivery" ? "Delivery" : "Collection"}
              </p>
              <p className="font-mono text-xs text-[var(--color-text-secondary)]">{request.reference}</p>
            </div>
            <div className="flex items-center justify-between gap-4 sm:justify-end">
              <span className="rounded-full bg-[var(--color-accent)]/10 px-3 py-1 text-xs font-bold text-[var(--color-accent)]">{statusLabels[request.status] ?? request.status}</span>
              {request.quotation?.total && <span className="font-bold">{request.quotation.currency} {request.quotation.total}</span>}
            </div>
          </Link>
        ))}
      </div>
    </main>
  );
}
