import { useCallback, useMemo, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, Calendar, LoaderCircle, Plus, Search } from "lucide-react";
import PageHeader from "@/components/public/PageHeader";
import customerApi from "@/lib/customerApi";
import { useCustomerDataset } from "@/app/providers/useCustomerDataset";
import CopyButton from "@/components/ui/CopyButton";
import { MotionCard, MotionPage } from "@/components/ui/MotionPrimitives";
import type { ReservationRecord, ReservationStatus } from "@/types/reservations";

type FilterKey = "all" | "upcoming" | "awaiting_payment" | "confirmed" | "completed" | "closed";

const FILTERS: Array<{ key: FilterKey; label: string }> = [
  { key: "all", label: "All" },
  { key: "upcoming", label: "Upcoming" },
  { key: "awaiting_payment", label: "Awaiting payment" },
  { key: "confirmed", label: "Confirmed" },
  { key: "completed", label: "Completed" },
  { key: "closed", label: "Cancelled" },
];

const CLOSED_STATUSES: ReservationStatus[] = ["cancelled", "declined", "expired"];


/** One readable interval, repeating the date only when the booking crosses midnight. */
function formatRange(record: ReservationRecord): string {
  const start = new Date(record.starts_at);
  const end = new Date(record.ends_at);
  const sameDay = start.toDateString() === end.toDateString();
  const startText = start.toLocaleString(undefined, { dateStyle: "medium", timeStyle: "short" });
  const endText = sameDay
    ? end.toLocaleTimeString(undefined, { timeStyle: "short" })
    : end.toLocaleString(undefined, { dateStyle: "medium", timeStyle: "short" });
  return `${startText} – ${endText}`;
}

function invoiceStateLabel(state: string): string {
  if (state === "fully_paid") return "Paid in full";
  if (state === "partially_paid") return "Part paid";
  return "Unpaid";
}

function resourcesFor(record: ReservationRecord): string {
  const names = record.resource_mode === "table"
    ? record.tables.map((table) => table.display_name)
    : record.seating_areas?.map((area) => area.name) ?? [];
  return names.filter(Boolean).join(", ");
}

export default function CustomerReservationsPage() {
  // The first page of reservations is preloaded at sign-in; extra pages are
  // fetched only when the customer asks for them.
  const cached = useCustomerDataset<ReservationRecord[]>("reservations");
  const [extra, setExtra] = useState<ReservationRecord[]>([]);
  const [lastPage, setLastPage] = useState(1);
  const [page, setPage] = useState(1);
  const [filter, setFilter] = useState<FilterKey>("all");
  const [search, setSearch] = useState("");
  const [loadingMore, setLoadingMore] = useState(false);
  const [pageError, setPageError] = useState("");

  const items = useMemo(() => {
    const seen = new Set<number>();
    return [...(cached.data ?? []), ...extra].filter((record) => {
      if (seen.has(record.id)) return false;
      seen.add(record.id);
      return true;
    });
  }, [cached.data, extra]);

  const loading = cached.status === "loading" && cached.data === undefined;
  const error = pageError || (cached.status === "error" && cached.data === undefined
    ? "We could not load your reservations. Check your connection and retry."
    : "");

  const loadMore = useCallback(async () => {
    const nextPage = page + 1;
    setLoadingMore(true);
    setPageError("");
    try {
      const response = await customerApi.get<{
        data: ReservationRecord[];
        meta?: { current_page: number; last_page: number; total: number };
      }>("/customer/reservations", { params: { per_page: 50, page: nextPage } });
      const rows = response.data.data || [];
      setExtra((previous) => [...previous, ...rows]);
      setPage(nextPage);
      setLastPage(response.data.meta?.last_page ?? nextPage);
    } catch {
      setPageError("We could not load more reservations. Please retry.");
    } finally {
      setLoadingMore(false);
    }
  }, [page]);

  const counts = useMemo(() => {
    const upcoming = items.filter((record) => new Date(record.ends_at).getTime() >= Date.now()).length;
    const byStatus = (status: ReservationStatus) => items.filter((record) => record.status === status).length;
    return {
      all: items.length,
      upcoming,
      awaiting_payment: byStatus("awaiting_payment"),
      confirmed: byStatus("confirmed"),
      completed: byStatus("completed"),
      closed: items.filter((record) => CLOSED_STATUSES.includes(record.status)).length,
    } as Record<FilterKey, number>;
  }, [items]);

  const visible = useMemo(() => {
    const term = search.trim().toLowerCase();
    const matchesSearch = (record: ReservationRecord) =>
      !term ||
      record.reference.toLowerCase().includes(term) ||
      (record.category.name || "").toLowerCase().includes(term) ||
      (record.invoice?.document_number || "").toLowerCase().includes(term);
    const byFilter = (record: ReservationRecord) => {
      if (filter === "all") return true;
      if (filter === "upcoming") return new Date(record.ends_at).getTime() >= Date.now();
      if (filter === "closed") return CLOSED_STATUSES.includes(record.status);
      return record.status === filter;
    };
    return items.filter((record) => byFilter(record) && matchesSearch(record));
  }, [items, filter, search]);

  return (
    <div>
      <PageHeader
        eyebrow="Your account"
        title="My reservations"
        subtitle="Every table, seating-area and venue booking made with this account."
        align="start"
        actions={
          <>
            <Link to="/reservations" className="sd-btn sd-btn--primary sd-btn--sm">
              <Plus size={15} aria-hidden="true" /> New reservation
            </Link>
            <Link to="/account" className="sd-btn sd-btn--ghost sd-btn--sm">
              <ArrowLeft size={15} aria-hidden="true" /> Back to account
            </Link>
          </>
        }
      />

      <MotionPage className="sd-container grid gap-4 py-8 sm:py-10">
      {error && (
        <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">
          <span>{error}</span>
          {error.includes("session") ? (
            <Link to="/account/login" className="font-semibold underline">Sign in again</Link>
          ) : (
            <button type="button" onClick={() => { setPageError(""); void cached.refresh(); }} className="sd-btn sd-btn--ghost sd-btn--sm">Retry</button>
          )}
        </div>
      )}

      <label className="relative block max-w-md">
        <span className="sr-only">Search reservations</span>
        <Search className="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--color-text-secondary)]" />
        <input
          value={search}
          onChange={(event) => setSearch(event.target.value)}
          placeholder="Search by reference, type or invoice"
          className="sd-input w-full pl-10"
        />
      </label>

      <div className="flex flex-wrap gap-2" role="tablist" aria-label="Reservation filters">
        {FILTERS.map((option) => (
          <button
            key={option.key}
            type="button"
            role="tab"
            aria-selected={filter === option.key}
            onClick={() => setFilter(option.key)}
            className={`sd-chip transition-colors ${filter === option.key ? "sd-chip--accent" : ""}`}
          >
            {option.label}
            {counts[option.key] > 0 && <span className="ml-1.5 opacity-80">{counts[option.key]}</span>}
          </button>
        ))}
      </div>

      {loading ? (
        <p className="text-sm text-[var(--color-text-secondary)]">Loading reservations…</p>
      ) : !error && visible.length === 0 ? (
        <div className="sd-panel text-center">
          <Calendar className="mx-auto h-9 w-9 text-[var(--color-accent)]" />
          <p className="sd-headline-sm mt-2">
            {search.trim()
              ? "No reservations match your search"
              : filter === "all"
                ? "No reservations yet"
                : `No ${FILTERS.find((option) => option.key === filter)?.label.toLowerCase()} reservations`}
          </p>
          <Link to="/reservations" className="mt-3 inline-block text-sm font-semibold text-[var(--color-accent)]">
            Book a table →
          </Link>
        </div>
      ) : (
        <div className="space-y-3">
          {visible.map((record) => {
            const resources = resourcesFor(record);
            return (
              <MotionCard key={record.id}>
                <article className="sd-card flex flex-wrap items-center justify-between gap-4 p-4 sm:p-5">
                <div className="min-w-0">
                  <div className="flex flex-wrap items-center gap-2">
                    <Link to={`/account/reservations/${encodeURIComponent(record.reference)}`} className="sd-headline-sm font-mono text-[var(--color-text)] no-underline hover:text-[var(--color-accent)]">
                      {record.reference}
                    </Link>
                    <CopyButton value={record.reference} label="Copy" />
                    <span className="sd-chip">{record.status_label}</span>
                  </div>
                  <p className="mt-1.5 text-sm font-semibold text-[var(--color-text)]">{formatRange(record)}</p>
                  <p className="mt-0.5 text-sm text-[var(--color-text-secondary)]">
                    {record.category.name} · {record.party_size} guests{resources ? ` · ${resources}` : ""}
                  </p>
                  {record.status === "awaiting_payment" && record.hold_expires_at && (
                    <p className="mt-1 text-xs font-bold text-amber-600 dark:text-amber-400">
                      Payment due by {new Date(record.hold_expires_at).toLocaleString()}
                    </p>
                  )}
                  {record.payment_status !== "not_required" && (
                    <p className="mt-0.5 text-xs text-[var(--color-text-secondary)]">Payment: {record.payment_status_label}</p>
                  )}
                  {record.invoice && (
                    <div className="sd-inset mt-2 p-3 text-xs text-[var(--color-text-secondary)]">
                      <p className="font-bold text-[var(--color-text)]">
                        Invoice {record.invoice.document_number} · {invoiceStateLabel(record.invoice.payment_state)}
                      </p>
                      <p className="mt-0.5 tabular-nums">
                        {record.invoice.currency} {record.invoice.total} · Paid {record.invoice.paid_amount} · Outstanding{" "}
                        {record.invoice.outstanding_amount}
                      </p>
                      {record.invoice.minimum_payment_outstanding !== "0.00" && (
                        <p className="mt-0.5">
                          Minimum confirmation payment: {record.invoice.currency} {record.invoice.minimum_payment_outstanding}
                        </p>
                      )}
                      {(record.invoice.can_accept || record.invoice.can_pay) && (
                        <Link
                          to={`/account/reservations/${encodeURIComponent(record.reference)}#invoice`}
                          className="mt-1 inline-block font-bold text-[var(--color-accent)] no-underline hover:underline"
                        >
                          {record.invoice.can_accept ? "Review and accept invoice" : "Make a payment"}
                        </Link>
                      )}
                    </div>
                  )}
                </div>
                <Link to={`/account/reservations/${encodeURIComponent(record.reference)}`} className="sd-btn sd-btn--ghost sd-btn--sm">
                  Open
                </Link>
              </article>
              </MotionCard>
            );
          })}
          {page < lastPage && !search.trim() && (
            <button
              type="button"
              onClick={() => void loadMore()}
              disabled={loadingMore}
              className="sd-btn sd-btn--secondary w-full justify-center"
            >
              {loadingMore ? <LoaderCircle className="h-4 w-4 animate-spin" /> : null}
              {loadingMore ? "Loading…" : "Load more reservations"}
            </button>
          )}
        </div>
      )}
      </MotionPage>
    </div>
  );
}
