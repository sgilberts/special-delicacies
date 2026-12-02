import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, CalendarPlus, Loader2 } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";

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
    <div>
      <PageHeader
        eyebrow="Your account"
        title="Catering & bulk orders"
        subtitle="Track requests, approve quotations and follow your event orders."
        align="start"
        actions={
          <>
            <Link to="/catering" className="sd-btn sd-btn--primary">
              <CalendarPlus size={16} aria-hidden="true" /> New catering request
            </Link>
            <Link to="/account" className="sd-btn sd-btn--ghost">
              <ArrowLeft size={15} aria-hidden="true" /> Back to account
            </Link>
          </>
        }
      />

      <div className="sd-container py-8 sm:py-10">
        {error && <p role="alert" className="mb-4 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error}</p>}
        {loading && (
          <p role="status" className="flex items-center gap-2 text-sm text-[var(--color-text-secondary)]">
            <Loader2 size={16} className="animate-spin" aria-hidden="true" /> Loading your requests…
          </p>
        )}
        {!loading && !error && requests.length === 0 && (
          <div className="sd-panel text-sm text-[var(--color-text-secondary)]">
            You have no catering requests yet.{" "}
            <Link to="/catering" className="font-semibold text-[var(--color-accent)]">Plan your first event</Link>.
          </div>
        )}

        <div className="grid gap-3">
          {requests.map((request) => (
            <Link
              key={request.reference}
              to={`/account/catering/${request.reference}`}
              className="sd-card grid gap-3 p-4 text-[var(--color-text)] no-underline transition-colors hover:border-[var(--color-accent)] sm:grid-cols-[1fr_auto] sm:items-center sm:p-5"
            >
              <div className="min-w-0">
                <h2 className="sd-headline-sm">{request.event_name}</h2>
                <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
                  {request.event_date}{request.service_time ? ` · ${request.service_time}` : ""}{request.guest_count ? ` · ${request.guest_count} guests` : ""} · {request.fulfilment_method === "delivery" ? "Delivery" : "Collection"}
                </p>
                <p className="mt-1 font-mono text-xs text-[var(--color-text-secondary)]">{request.reference}</p>
              </div>
              <div className="flex items-center justify-between gap-3 sm:flex-col sm:items-end sm:gap-1.5">
                <span className="sd-chip sd-chip--accent">{statusLabels[request.status] ?? request.status}</span>
                {request.quotation?.total && <span className="sd-label-lg font-bold">{request.quotation.currency} {request.quotation.total}</span>}
              </div>
            </Link>
          ))}
        </div>
      </div>
    </div>
  );
}
