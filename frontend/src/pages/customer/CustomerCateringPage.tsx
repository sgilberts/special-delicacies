import { useMemo, useState } from "react";
import { Link } from "react-router-dom";
import { AlertCircle, ArrowLeft, Plus, Search } from "lucide-react";
import { useCustomerDataset } from "@/app/providers/useCustomerDataset";
import { formatCedis, getOrderStatusMeta } from "@/lib/hospitality";
import type { CateringRequestRecord } from "@/types/api";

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
    <div className="mx-auto max-w-4xl space-y-6 px-4 py-8 md:py-10">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <Link to="/account" className="inline-flex items-center gap-2 text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
            <ArrowLeft className="h-4 w-4" /> Back to account
          </Link>
          <h1 className="font-display mt-2 text-2xl sm:text-3xl font-extrabold text-[var(--color-text)]">My Catering Requests</h1>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
            Every catering enquiry on your account, with its quotation, invoice and payment status.
          </p>
        </div>
        <Link to="/catering" className="btn-accent no-underline">
          <Plus className="h-4 w-4" /> Request Catering
        </Link>
      </div>

      {restricted && (
        <p role="status" className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4 text-sm text-[var(--color-text-secondary)]">
          Verify both your email address and telephone number to see your catering requests and their financial details.{" "}
          <Link to="/account" className="font-semibold text-[var(--color-accent)]">Go to verification</Link>.
        </p>
      )}

      {error && !restricted && (
        <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">
          <span>{error}</span>
          <button type="button" onClick={() => void refresh()} className="rounded-lg border border-[var(--color-danger)]/40 px-3 py-1 text-xs font-bold">
            Retry
          </button>
        </div>
      )}

      {!restricted && requests.length > 0 && (
        <div className="flex flex-wrap gap-3">
          <label className="relative flex-1 min-w-[220px]">
            <span className="sr-only">Search catering requests</span>
            <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--color-text-secondary)]" />
            <input
              value={query}
              onChange={(event) => { setQuery(event.target.value); setPage(1); }}
              placeholder="Search by reference, event or venue"
              className="min-h-11 w-full rounded-xl border bg-[var(--color-surface)] pl-9 pr-3 text-sm text-[var(--color-text)]"
              style={{ borderColor: "var(--color-border)" }}
            />
          </label>
          <label>
            <span className="sr-only">Filter by status</span>
            <select
              value={statusFilter}
              onChange={(event) => { setStatusFilter(event.target.value); setPage(1); }}
              className="min-h-11 rounded-xl border bg-[var(--color-surface)] px-3 text-sm font-semibold text-[var(--color-text)]"
              style={{ borderColor: "var(--color-border)" }}
            >
              {STATUS_OPTIONS.map((option) => (
                <option key={option.value} value={option.value}>{option.label}</option>
              ))}
            </select>
          </label>
        </div>
      )}

      {loading ? (
        <p className="text-sm text-[var(--color-text-secondary)]">Loading your catering requests…</p>
      ) : restricted || error ? null : requests.length === 0 ? (
        <div className="pub-card space-y-3 p-8 text-center">
          <p className="font-display text-lg font-bold text-[var(--color-text)]">No catering requests yet</p>
          <p className="text-sm text-[var(--color-text-secondary)]">
            When you send us a catering enquiry it will appear here with its quotation and payment status.
          </p>
          <Link to="/catering" className="btn-accent inline-flex no-underline">
            <Plus className="h-4 w-4" /> Request Catering
          </Link>
        </div>
      ) : filtered.length === 0 ? (
        <div className="pub-card flex items-center gap-3 p-6 text-sm text-[var(--color-text-secondary)]">
          <AlertCircle className="h-5 w-5 shrink-0" />
          <span>No catering requests match that search or status.</span>
        </div>
      ) : (
        <div className="space-y-3">
          {visible.map((request) => {
            const meta = getOrderStatusMeta(request.status);
            const balance = balanceOf(request);
            return (
              <Link
                key={request.reference}
                to={`/account/catering/${encodeURIComponent(request.reference)}`}
                className="pub-card pub-card-hover block p-5 no-underline"
              >
                <div className="flex flex-wrap items-start justify-between gap-3">
                  <div>
                    <p className="font-display font-bold text-[var(--color-text)]">
                      {request.reference} · {request.event_name || request.event_type || "Catering enquiry"}
                    </p>
                    <p className="mt-0.5 text-sm text-[var(--color-text-secondary)]">
                      {[request.event_date, request.guest_count ? `${request.guest_count} guests` : null, request.venue_name || request.venue_address]
                        .filter(Boolean)
                        .join(" · ")}
                    </p>
                  </div>
                  <span className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-bold uppercase ${meta.badgeClass}`}>
                    <span className="h-1.5 w-1.5 rounded-full" style={{ background: meta.dotColor }} />
                    {meta.label}
                  </span>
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
            );
          })}

          {lastPage > 1 && (
            <div className="flex items-center justify-between pt-2">
              <button
                type="button"
                onClick={() => setPage((value) => Math.max(1, value - 1))}
                disabled={currentPage === 1}
                className="btn-ghost !min-h-9 !px-3.5 !text-xs disabled:opacity-40"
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
                className="btn-ghost !min-h-9 !px-3.5 !text-xs disabled:opacity-40"
              >
                Next
              </button>
            </div>
          )}
        </div>
      )}
    </div>
  );
}
