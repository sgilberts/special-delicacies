import { useCallback, useEffect, useRef, useState } from "react";
import { Link } from "react-router-dom";
import api from "@/lib/api";
import { STAFF_NOTIFICATIONS_UPDATED_EVENT } from "@/lib/notifications";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { PageHeader, StatusPill, buttonPrimary, buttonSecondary, inputClass } from "@/components/inventory/InventoryUi";
import { DEFAULT_PAGE_SIZE, serverSortParams, type PageSizeOption, type SortState } from "@/lib/tableModel";
import PaymentHistoryDialog from "@/components/services/PaymentHistoryDialog";
import ServiceFinancialCard from "@/components/services/ServiceFinancialCard";
import type { ServiceFinancials } from "@/types/services";
import { focusRowClass, useFocusHighlight } from "@/hooks/useFocusHighlight";

type CateringRow = {
  id: number;
  reference: string;
  request_type: "event" | "bulk";
  status: string;
  event_name: string | null;
  event_type: string | null;
  event_date: string | null;
  service_time: string | null;
  guest_count: number | null;
  venue_name: string | null;
  venue_address: string | null;
  area: string | null;
  fulfilment_method: string;
  contact_name: string;
  contact_phone: string;
  contact_email: string;
  additional_info: string | null;
  special_instructions: string | null;
  clarification_message: string | null;
  decline_reason: string | null;
  submitted_at: string | null;
  created_at?: string | null;
  updated_at?: string | null;
  customer: { name: string } | null;
  organisation: { name: string; reference: string } | null;
  items: Array<{ description: string; quantity: number; notes: string | null }>;
  history: Array<{ action: string; from_status: string | null; to_status: string | null; actor: { type: string; name: string | null }; created_at: string }>;
  clarifications?: Array<{ id: number; author_type: string; author_name: string | null; body: string; created_at: string }>;
  internal_notes?: string | null;
  invoice?: { id: number; document_number: string } | null;
  financial_summary?: ServiceFinancials | null;
};

type Meta = { current_page: number; last_page: number; total: number };

const STATUSES = [
  "received", "under_review", "awaiting_clarification", "quotation_preparation",
  "quotation_issued", "awaiting_payment", "confirmed", "in_progress", "completed", "declined", "cancelled",
];

const toneFor = (status: string) =>
  ["confirmed", "in_progress", "completed"].includes(status) ? "success" as const
    : ["declined", "cancelled"].includes(status) ? "danger" as const
      : "warning" as const;

const label = (value: string | null | undefined) => (value ? value.replace(/_/g, " ") : "—");
const dateLabel = (value: string | null | undefined) => (value ? new Date(value).toLocaleString() : "—");

export default function AdminCateringPage() {
  const [rows, setRows] = useState<CateringRow[]>([]);
  const [meta, setMeta] = useState<Meta | null>(null);
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState("all");
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState<PageSizeOption>(DEFAULT_PAGE_SIZE);
  const [sort, setSort] = useState<SortState>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [selected, setSelected] = useState<CateringRow | null>(null);
  const [showPayments, setShowPayments] = useState(false);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState("");
  const [notes, setNotes] = useState("");
  const [clarificationReply, setClarificationReply] = useState("");
  const focusedId = useFocusHighlight("request");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const params: Record<string, string | number> = { page, per_page: pageSize, ...serverSortParams(sort) };
      if (status !== "all") params.status = status;
      if (search.trim()) params.search = search.trim();
      const response = await api.get<{ data: CateringRow[]; meta: Meta }>("/admin/catering", { params });
      setRows(response.data.data || []);
      setMeta(response.data.meta ?? null);
    } catch (err: unknown) {
      const response = (err as { response?: { status?: number; data?: { message?: string } } })?.response;
      setError(response?.status === 403
        ? "Your role does not have permission to view catering enquiries."
        : "Catering enquiries could not be loaded. Please retry.");
    } finally {
      setLoading(false);
    }
  }, [page, pageSize, sort, status, search]);

  useEffect(() => {
    void load();
  }, [load]);

  // A customer reply reaches the desk as a staff notification over the socket.
  // Refresh the list and the open request so the conversation is live.
  const selectedRef = useRef<CateringRow | null>(null);
  selectedRef.current = selected;

  useEffect(() => {
    const onStaffNotification = () => {
      void load();
      const current = selectedRef.current;
      if (current) {
        api.get<{ data: CateringRow }>(`/admin/catering/${current.id}`)
          .then((response) => setSelected(response.data.data))
          .catch(() => undefined);
      }
    };
    window.addEventListener(STAFF_NOTIFICATIONS_UPDATED_EVENT, onStaffNotification);
    return () => window.removeEventListener(STAFF_NOTIFICATIONS_UPDATED_EVENT, onStaffNotification);
  }, [load]);

  const openById = useCallback(async (id: number) => {
    setMessage("");
    setClarificationReply("");
    try {
      const response = await api.get<{ data: CateringRow }>(`/admin/catering/${id}`);
      setSelected(response.data.data);
      setNotes(response.data.data.internal_notes ?? "");
    } catch {
      setError("Full enquiry details could not be loaded.");
    }
  }, []);

  function openDetail(row: CateringRow) {
    setSelected(row);
    setNotes(row.internal_notes ?? "");
    return openById(row.id);
  }

  // A notification or dashboard link names one order, which may not be on the
  // first page of this list; open that record itself.
  useEffect(() => {
    if (focusedId) void openById(focusedId);
  }, [focusedId, openById]);

  async function act(kind: "review" | "clarify" | "decline") {
    if (!selected) return;
    setBusy(true);
    setError("");
    setNotice("");
    try {
      const body = kind === "decline" ? { reason: message.trim() || undefined } : { message: message.trim() || undefined };
      const response = await api.post<{ data: CateringRow }>(`/admin/catering/${selected.id}/${kind}`, body);
      setSelected(response.data.data);
      setMessage("");
      setNotice(`Enquiry ${selected.reference} ${kind === "review" ? "moved to review" : kind === "clarify" ? "sent for clarification" : "declined"}.`);
      await load();
    } catch (err: unknown) {
      const detail = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(detail || "That enquiry action could not be completed.");
    } finally {
      setBusy(false);
    }
  }

  async function sendClarificationReply() {
    if (!selected) return;
    const body = clarificationReply.trim();
    if (body.length < 2) { setError("Enter a message before sending."); return; }
    setBusy(true);
    setError("");
    setNotice("");
    try {
      const response = await api.post<{ data: CateringRow }>(`/admin/catering/${selected.id}/clarifications`, { message: body });
      setSelected(response.data.data);
      setClarificationReply("");
      setNotice(`Message sent to the customer on ${selected.reference}.`);
    } catch (err: unknown) {
      const detail = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(detail || "That message could not be sent.");
    } finally {
      setBusy(false);
    }
  }

  async function saveNotes() {
    if (!selected) return;
    setBusy(true);
    setError("");
    try {
      const response = await api.patch<{ data: CateringRow }>(`/admin/catering/${selected.id}/internal`, { internal_notes: notes.trim() || null });
      setSelected(response.data.data);
      setNotice("Internal notes saved.");
    } catch (err: unknown) {
      const detail = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(detail || "Internal notes could not be saved.");
    } finally {
      setBusy(false);
    }
  }

  const canReview = selected?.status === "received";
  const canClarify = selected ? ["under_review", "awaiting_clarification"].includes(selected.status) : false;
  const canDecline = selected
    ? ["under_review", "awaiting_clarification", "quotation_preparation", "quotation_issued", "awaiting_payment"].includes(selected.status)
    : false;

  // The API sorts and paginates; `sortValue` only marks the headers it accepts as sort keys.
  const columns: DataTableColumn<CateringRow>[] = [
    {
      key: "reference",
      label: "Reference",
      cardTitle: true,
      sortValue: (row) => row.reference,
      sortType: "reference",
      render: (row) => (
        <span data-focus-record={row.id} className="font-mono text-xs font-bold text-[var(--color-accent)]">{row.reference}</span>
      ),
    },
    {
      key: "contact",
      label: "Contact",
      sortValue: (row) => row.contact_name,
      sortType: "text",
      render: (row) => (
        <>
          <p className="font-semibold">{row.contact_name}</p>
          <p className="text-xs text-[var(--color-text-secondary)]">{row.contact_phone}</p>
          <p className="text-xs text-[var(--color-text-secondary)]">{row.contact_email}</p>
        </>
      ),
    },
    {
      key: "event",
      label: "Event",
      render: (row) => (
        <>
          <p className="font-medium">{row.event_name || row.event_type || "Catering enquiry"}</p>
          <p className="text-xs capitalize text-[var(--color-text-secondary)]">{label(row.event_type)} · {row.fulfilment_method}</p>
        </>
      ),
    },
    {
      key: "schedule",
      label: "Date / Guests",
      sortValue: (row) => row.event_date,
      sortType: "date",
      render: (row) => (
        <span className="whitespace-nowrap text-xs">
          {row.event_date || "—"} · <strong className="tabular-nums">{row.guest_count ?? "—"}</strong> guests
        </span>
      ),
    },
    {
      key: "request_type",
      label: "Type",
      hideBelow: "lg",
      sortValue: (row) => row.request_type,
      sortType: "text",
      render: (row) => <span className="text-xs capitalize">{row.request_type}</span>,
    },
    {
      key: "status",
      label: "Status",
      sortValue: (row) => row.status,
      sortType: "status",
      render: (row) => <StatusPill label={label(row.status)} tone={toneFor(row.status)} />,
    },
    {
      key: "actions",
      label: "Actions",
      align: "right",
      cardActions: true,
      render: (row) => (
        <Tooltip label={`View catering enquiry ${row.reference}`}>
          <button type="button" onClick={() => void openDetail(row)} className="rounded-lg border border-[var(--color-border)] px-2.5 py-1 text-[11px] font-bold text-[var(--color-text)]">View</button>
        </Tooltip>
      ),
    },
  ];

  return (
    <div className="space-y-6">
      <PageHeader title="Catering Enquiries & Quotes" subtitle="Review incoming event requests, guest counts, requirements and service style." />

      {error && (
        <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-[var(--color-danger)]/30 bg-[var(--color-danger)]/10 p-3 text-sm font-semibold text-[var(--color-danger)]">
          <span>{error}</span>
          <button type="button" onClick={() => void load()} className={buttonSecondary}>Retry</button>
        </div>
      )}
      {notice && <p role="status" className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm font-semibold text-emerald-700 dark:text-emerald-300">{notice}</p>}

      <DataTable
        columns={columns}
        rows={rows}
        rowKey={(row) => row.id}
        caption="Catering enquiries in this view"
        loading={loading}
        emptyLabel="No catering enquiries match the current view."
        rowClassName={(row) => focusRowClass(focusedId, row.id)}
        toolbar={
          <div className="flex w-full flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
            <div className="flex gap-2 overflow-x-auto no-scrollbar pb-1 sm:flex-wrap">
              {["all", ...STATUSES].map((value) => (
                <button
                  key={value}
                  type="button"
                  onClick={() => { setStatus(value); setPage(1); }}
                  className={`shrink-0 rounded-full border px-3 py-1.5 text-[11px] font-bold uppercase tracking-wider ${
                    status === value
                      ? "border-[var(--color-accent)] bg-[var(--color-accent)] text-[var(--color-on-accent)]"
                      : "border-[var(--color-border)] text-[var(--color-text-secondary)] hover:border-[var(--color-accent)]"
                  }`}
                >
                  {label(value)}
                </button>
              ))}
            </div>
            <input
              value={search}
              onChange={(e) => { setSearch(e.target.value); setPage(1); }}
              placeholder="Reference, guest, email"
              className={`${inputClass} sm:w-56`}
              aria-label="Search catering enquiries"
            />
          </div>
        }
        server={{
          page,
          pageCount: Math.max(1, meta?.last_page ?? 1),
          total: meta?.total ?? rows.length,
          pageSize,
          sort,
          onPage: setPage,
          onPageSizeChange: (size) => { setPageSize(size); setPage(1); },
          onSort: (next) => { setSort(next); setPage(1); },
          busy: loading,
        }}
      />

      {selected && (
        <div className="fixed inset-0 z-50 flex items-end justify-center overflow-y-auto bg-black/55 p-0 sm:items-center sm:p-4" role="dialog" aria-modal="true" aria-label={`Catering enquiry ${selected.reference}`}>
          <div className="relative z-10 max-h-[92vh] w-full overflow-y-auto rounded-t-3xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5 shadow-2xl sm:max-w-3xl sm:rounded-2xl">
            <div className="flex items-start justify-between gap-3 border-b border-[var(--color-border)] pb-3">
              <div>
                <p className="text-xs font-bold uppercase tracking-wider text-[var(--color-accent)]">Catering enquiry</p>
                <h2 className="font-display text-xl font-extrabold text-[var(--color-text)]">{selected.reference}</h2>
                <p className="text-xs text-[var(--color-text-secondary)]">Submitted {dateLabel(selected.submitted_at)}</p>
              </div>
              <div className="flex items-center gap-2">
                <StatusPill label={label(selected.status)} tone={toneFor(selected.status)} />
                <Tooltip label="Close this catering enquiry">
                  <button type="button" onClick={() => setSelected(null)} className="rounded-lg border border-[var(--color-border)] px-2.5 py-1 text-xs font-bold">Close</button>
                </Tooltip>
              </div>
            </div>

            {selected.financial_summary && (
              <div className="mt-4 space-y-2">
                <ServiceFinancialCard serviceStatus={label(selected.status)} financials={selected.financial_summary} />
                <div className="flex flex-wrap gap-2">
                  {selected.invoice && <Link to={`/admin/commercial-documents?document=${selected.invoice.id}`} className={`${buttonSecondary} no-underline`}>Invoice {selected.invoice.document_number}</Link>}
                  <Tooltip label="View the payments received on this enquiry">
                    <button type="button" onClick={() => setShowPayments(true)} className={buttonSecondary}>Payment history</button>
                  </Tooltip>
                </div>
              </div>
            )}

            <dl className="mt-4 grid gap-3 text-sm sm:grid-cols-2">
              {[
                ["Customer", selected.customer?.name || selected.organisation?.name || "Guest"],
                ["Contact", `${selected.contact_name} · ${selected.contact_phone}`],
                ["Email", selected.contact_email],
                ["Event", selected.event_name || selected.event_type || "—"],
                ["Event date", selected.event_date || "—"],
                ["Service time", selected.service_time || "—"],
                ["Guests", selected.guest_count != null ? String(selected.guest_count) : "—"],
                ["Fulfilment", selected.fulfilment_method],
                ["Venue", selected.venue_name || selected.venue_address || selected.area || "—"],
                ["Request type", selected.request_type],
              ].map(([term, value]) => (
                <div key={term} className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3">
                  <dt className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">{term}</dt>
                  <dd className="mt-0.5 font-semibold text-[var(--color-text)]">{value}</dd>
                </div>
              ))}
            </dl>

            {(selected.additional_info || selected.special_instructions) && (
              <div className="mt-3 rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3 text-sm">
                <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Catering requirements</p>
                <p className="mt-1 text-[var(--color-text)]">{selected.additional_info || selected.special_instructions}</p>
              </div>
            )}

            {selected.items.length > 0 && (
              <div className="mt-3 rounded-xl border border-[var(--color-border)] p-3 text-sm">
                <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Requested items</p>
                <ul className="mt-1 list-disc pl-5 text-[var(--color-text)]">
                  {selected.items.map((item, index) => (
                    <li key={`${item.description}-${index}`}>{item.quantity} × {item.description}{item.notes ? ` — ${item.notes}` : ""}</li>
                  ))}
                </ul>
              </div>
            )}

            <div className="mt-4 rounded-xl border border-[var(--color-border)] p-3">
              <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Status history</p>
              {selected.history.length === 0 ? (
                <p className="mt-1 text-xs text-[var(--color-text-secondary)]">No status changes recorded yet.</p>
              ) : (
                <ul className="mt-2 space-y-1.5 text-xs text-[var(--color-text)]">
                  {selected.history.map((event, index) => (
                    <li key={`${event.action}-${index}`}>
                      <strong className="capitalize">{label(event.action)}</strong>
                      {event.to_status ? ` → ${label(event.to_status)}` : ""}
                      <span className="text-[var(--color-text-secondary)]"> · {event.actor.name || event.actor.type} · {dateLabel(event.created_at)}</span>
                    </li>
                  ))}
                </ul>
              )}
            </div>

            <div className="mt-4 rounded-xl border border-[var(--color-border)] p-3">
              <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Clarification conversation</p>
              {(selected.clarifications ?? []).length === 0 ? (
                <p className="mt-1 text-xs text-[var(--color-text-secondary)]">No clarification has been exchanged on this enquiry yet.</p>
              ) : (
                <ul className="mt-2 space-y-2 text-xs">
                  {(selected.clarifications ?? []).map((entry) => (
                    <li key={entry.id} className={`rounded-lg p-2.5 ${entry.author_type === "customer" ? "bg-[var(--accent-bg)]" : "bg-[var(--color-surface-secondary)]"}`}>
                      <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                        {entry.author_type === "customer" ? `Customer · ${entry.author_name ?? "Customer"}` : `Restaurant · ${entry.author_name ?? "Staff"}`} · {dateLabel(entry.created_at)}
                      </p>
                      <p className="mt-0.5 whitespace-pre-line text-[var(--color-text)]">{entry.body}</p>
                    </li>
                  ))}
                </ul>
              )}
              <textarea
                value={clarificationReply}
                onChange={(e) => setClarificationReply(e.target.value)}
                rows={2}
                className={`${inputClass} mt-2`}
                placeholder="Reply to the customer in this thread"
                aria-label="Reply to the customer"
              />
              <button type="button" disabled={busy} onClick={() => void sendClarificationReply()} className={`${buttonSecondary} mt-2`}>
                Send message
              </button>
            </div>

            <div className="mt-4 space-y-2">
              <label className="block text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                {canDecline && !canClarify ? "Decline reason" : "Message / internal note"}
              </label>
              <textarea value={message} onChange={(e) => setMessage(e.target.value)} rows={2} className={inputClass} placeholder="Optional note for the customer" />
            </div>

            <div className="mt-4 flex flex-wrap gap-2">
              {canReview && <button type="button" disabled={busy} onClick={() => void act("review")} className={buttonPrimary}>Move to review</button>}
              {canClarify && <button type="button" disabled={busy} onClick={() => void act("clarify")} className={buttonPrimary}>Request clarification</button>}
              {canDecline && <button type="button" disabled={busy} onClick={() => void act("decline")} className={buttonSecondary}>Decline enquiry</button>}
            </div>

            <div className="mt-5 border-t border-[var(--color-border)] pt-4">
              <label className="block text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Internal staff notes</label>
              <textarea value={notes} onChange={(e) => setNotes(e.target.value)} rows={3} className={`${inputClass} mt-1`} placeholder="Not shown to the customer" />
              <button type="button" disabled={busy} onClick={() => void saveNotes()} className={`${buttonSecondary} mt-2`}>Save internal notes</button>
            </div>
          </div>
        </div>
      )}
      {selected && showPayments && <PaymentHistoryDialog row={{ source: "catering", id: selected.id, reference: selected.reference }} onClose={() => setShowPayments(false)} />}
    </div>
  );
}
