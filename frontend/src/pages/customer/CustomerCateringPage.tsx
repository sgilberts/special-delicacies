import { useMemo, useState } from "react";
import { Link } from "react-router-dom";
import { AlertCircle, ArrowLeft, Plus, Search } from "lucide-react";
import { useCustomerDataset } from "@/app/providers/useCustomerDataset";
import { formatCedis, getOrderStatusMeta } from "@/lib/hospitality";
import type { CateringRequestRecord } from "@/types/api";
import PageHeader from "@/components/public/PageHeader";
import { MotionCard, MotionPage } from "@/components/ui/MotionPrimitives";

const PAGE_SIZE = 10;

const STATUS_OPTIONS = [
  { value: "", label: "All statuses" },
  { value: "received", label: "Received" },
  { value: "under_review", label: "Under review" },
  { value: "awaiting_clarification", label: "Awaiting your reply" },
  { value: "quotation_preparation", label: "Quotation in preparation" },
  { value: "quotation_issued", label: "Quotation issued" },
  { value: "awaiting_payment", label: "Awaiting payment" },
  { value: "confirmed", label: "Confirmed" },
  { value: "in_progress", label: "In progress" },
  { value: "completed", label: "Completed" },
  { value: "declined", label: "Declined" },
  { value: "cancelled", label: "Cancelled" },
];

function money(value: string | null | undefined): string {
  return value === null || value === undefined ? "—" : formatCedis(value);
}

/** The outstanding balance of a request's invoice, when one has been issued. */
function balanceOf(request: CateringRequestRecord): string {
  return request.invoice?.payment_summary?.outstanding_balance ?? request.invoice?.total ?? "";
}

export default function CustomerCateringPage() {
  const { data, status, error, restricted, refresh } = useCustomerDataset<CateringRequestRecord[]>("catering");
  const [query, setQuery] = useState("");
  const [statusFilter, setStatusFilter] = useState("");
  const [page, setPage] = useState(1);

  const requests = data ?? [];
  const loading = status === "loading" && data === undefined;

  const filtered = useMemo(() => {
    const needle = query.trim().toLowerCase();
    return requests.filter((request) => {
      if (statusFilter && request.status !== statusFilter) return false;
      if (!needle) return true;
      return [
        request.reference,
        request.event_name,
        request.event_type,
        request.venue_name,
        request.venue_address,
        request.contact_name,
      ]
        .filter(Boolean)
        .some((field) => String(field).toLowerCase().includes(needle));
    });
  }, [requests, query, statusFilter]);

  const lastPage = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const currentPage = Math.min(page, lastPage);
  const visible = filtered.slice((currentPage - 1) * PAGE_SIZE, currentPage * PAGE_SIZE);
  return (
    <div>
      <PageHeader
        eyebrow="Your account"
        title="Catering & bulk orders"
        subtitle="Every catering enquiry on your account, with its quotation, invoice and payment status."
        align="start"
        actions={
          <>
            <Link to="/catering" className="sd-btn sd-btn--primary sd-btn--sm">
              <Plus size={15} aria-hidden="true" /> New catering request
            </Link>
            <Link to="/account" className="sd-btn sd-btn--ghost sd-btn--sm">
              <ArrowLeft size={15} aria-hidden="true" /> Back to account
            </Link>
          </>
        }
      />

      <MotionPage className="sd-container grid gap-4 py-8 sm:py-10">
        {restricted && (
          <p role="status" className="sd-inset p-4 text-sm text-[var(--color-text-secondary)]">
            Verify both your email address and telephone number to see your catering requests and their financial details.{" "}
            <Link to="/account" className="font-semibold text-[var(--color-accent)]">Go to verification</Link>.
          </p>
        )}

        {error && !restricted && (
          <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">
            <span>{error}</span>
            <button type="button" onClick={() => void refresh()} className="sd-btn sd-btn--ghost sd-btn--sm">Retry</button>
          </div>
        )}

        {!restricted && requests.length > 0 && (
          <div className="flex flex-wrap gap-3">
            <label className="relative min-w-[220px] flex-1">
              <span className="sr-only">Search catering requests</span>
              <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--color-text-secondary)]" aria-hidden="true" />
              <input
                value={query}
                onChange={(event) => { setQuery(event.target.value); setPage(1); }}
                placeholder="Search by reference, event or venue"
                className="sd-input pl-9"
              />
            </label>
            <label>
              <span className="sr-only">Filter by status</span>
              <select
                value={statusFilter}
                onChange={(event) => { setStatusFilter(event.target.value); setPage(1); }}
                className="sd-select"
              >
                {STATUS_OPTIONS.map((option) => (
                  <option key={option.value} value={option.value}>{option.label}</option>
                ))}
              </select>
            </label>
          </div>
        )}

        {loading ? (
          <p role="status" className="text-sm text-[var(--color-text-secondary)]">Loading your catering requests…</p>
        ) : restricted || error ? null : requests.length === 0 ? (
          <div className="sd-panel space-y-3 text-center">
            <p className="sd-headline-md">No catering requests yet</p>
            <p className="sd-body text-[var(--color-text-secondary)]">When you send us a catering enquiry it will appear here with its quotation and payment status.</p>
            <Link to="/catering" className="sd-btn sd-btn--primary sm:justify-self-center">
              <Plus size={15} aria-hidden="true" /> Request catering
            </Link>
          </div>
        ) : filtered.length === 0 ? (
          <div className="sd-panel flex items-center gap-3 text-sm text-[var(--color-text-secondary)]">
            <AlertCircle size={18} className="shrink-0" aria-hidden="true" />
            <span>No catering requests match that search or status.</span>
          </div>
        ) : (
          <div className="grid gap-3">
            {visible.map((request) => {
              const meta = getOrderStatusMeta(request.status);
              const balance = balanceOf(request);
              return (
                <MotionCard key={request.reference}>
                  <Link
                    to={`/account/catering/${encodeURIComponent(request.reference)}`}
                    className="sd-card block p-4 text-[var(--color-text)] no-underline transition-colors hover:border-[var(--color-accent)] sm:p-5 h-full"
                  >
                  <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                      <p className="sd-headline-sm">
                        {request.reference} · {request.event_name || request.event_type || "Catering enquiry"}
                      </p>
                      <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
                        {[request.event_date, request.guest_count ? `${request.guest_count} guests` : null, request.venue_name || request.venue_address]
                          .filter(Boolean)
                          .join(" · ")}
                      </p>
                    </div>
                    <span className="sd-chip sd-chip--accent">{meta.label}</span>
                  </div>
                  <dl className="mt-4 grid grid-cols-2 gap-3 border-t border-[var(--color-border)] pt-3 text-xs sm:grid-cols-4">
                    <div>
                      <dt className="uppercase tracking-wider text-[var(--color-text-secondary)]">Quotation</dt>
                      <dd className="font-bold capitalize text-[var(--color-text)]">{request.quotation?.status ?? "—"}</dd>
                    </div>
                    <div>
                      <dt className="uppercase tracking-wider text-[var(--color-text-secondary)]">Invoice</dt>
                      <dd className="font-bold capitalize text-[var(--color-text)]">{request.invoice?.status ?? "—"}</dd>
                    </div>
                    <div>
                      <dt className="uppercase tracking-wider text-[var(--color-text-secondary)]">Payment</dt>
                      <dd className="font-bold capitalize text-[var(--color-text)]">
                        {request.invoice?.payment_summary?.payment_state?.replace(/_/g, " ") ?? "—"}
                      </dd>
                    </div>
                    <div>
                      <dt className="uppercase tracking-wider text-[var(--color-text-secondary)]">Balance</dt>
                      <dd className="font-bold tabular-nums text-[var(--color-text)]">{balance ? money(balance) : "—"}</dd>
                    </div>
                  </dl>
                  </Link>
                </MotionCard>
              );
            })}

            {lastPage > 1 && (
              <div className="flex items-center justify-between pt-2">
                <button
                  type="button"
                  onClick={() => setPage((value) => Math.max(1, value - 1))}
                  disabled={currentPage === 1}
                  className="sd-btn sd-btn--ghost sd-btn--sm disabled:opacity-40"
                >
                  Previous
                </button>
                <span className="text-xs font-semibold text-[var(--color-text-secondary)]">
                  Page {currentPage} of {lastPage}
                </span>
                <button
                  type="button"
                  onClick={() => setPage((value) => Math.min(lastPage, value + 1))}
                  disabled={currentPage === lastPage}
                  className="sd-btn sd-btn--ghost sd-btn--sm disabled:opacity-40"
                >
                  Next
                </button>
              </div>
            )}
          </div>
        )}
      </MotionPage>
    </div>
  );
}
