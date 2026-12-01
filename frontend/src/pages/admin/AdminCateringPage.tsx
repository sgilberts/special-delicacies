import { useCallback, useEffect, useMemo, useState } from "react";
import { Link } from "react-router-dom";
import { AlertTriangle, CheckCircle2, ChefHat, FileText, Search, Users } from "lucide-react";
import api from "@/lib/api";

type QuotationLine = { description: string; quantity: string; unit_price: string; line_total: string };
type Document = { id: number; document_number: string; status: string; revision: number; total: string; currency: string; issue_date: string | null; expiry_date: string | null; terms: string | null; lines: QuotationLine[] };
type ScheduleRow = { kind: string; due_date: string | null; amount: string; paid_amount: string; outstanding_amount: string; status: string };
type Request = {
  id: number;
  reference: string;
  status: string;
  request_type: string;
  event_name: string;
  event_type: string | null;
  event_date: string;
  service_time: string | null;
  guest_count: number | null;
  venue_name: string | null;
  venue_address: string | null;
  fulfilment_method: string;
  contact_name: string;
  contact_phone: string;
  contact_email: string;
  additional_info: string | null;
  special_instructions: string | null;
  internal_notes: string | null;
  clarification_message: string | null;
  decline_reason: string | null;
  customer: { name: string } | null;
  organisation: { name: string; reference: string } | null;
  assigned_staff: { id: number; name: string } | null;
  items: { description: string; quantity: string; unit_price: string }[];
  quotation: Document | null;
  invoice: Document | null;
  quotations: { id: number; document_number: string; status: string; revision: number; total: string }[];
  order: { order_number: string; status: string; payment_status: string } | null;
  readiness: { ready: boolean; required_amount: string; settled_amount: string; outstanding_balance: string; invoice_total: string; currency: string; reasons: string[] };
  payment_schedule?: { total: string; settled_amount: string; outstanding_balance: string; schedules: ScheduleRow[] };
  history: { action: string; from_status: string | null; to_status: string | null; actor: { type: string; name: string | null }; created_at: string }[];
};
type Summary = { counts: Record<string, number>; upcoming_events: { reference: string; event_name: string; event_date: string; status: string; customer: string | null }[]; production_queue: { reference: string; event_name: string; event_date: string; stage: string }[]; verified_settled_amount: string; currency: string };
type Staff = { id: number; name: string; email: string; roles: string[] };

const border = { borderColor: "var(--color-border)" } as const;
const field = "min-h-11 w-full rounded-xl border bg-[var(--color-surface)] px-3 text-sm text-[var(--color-text)] outline-none focus:border-[var(--color-accent)]";
const label = "text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]";
const card = "rounded-2xl border bg-[var(--color-surface)] p-4";

const statusLabels: Record<string, string> = {
  received: "Received", under_review: "Under review", awaiting_clarification: "Awaiting clarification",
  quotation_preparation: "Quotation preparation", quotation_issued: "Quotation issued", awaiting_payment: "Awaiting payment",
  confirmed: "Confirmed", in_progress: "In progress", completed: "Completed", declined: "Declined", cancelled: "Cancelled",
};

function money(value: string | number | null, currency = "GHS"): string {
  if (value === null) return "—";
  return `${currency} ${Number(value).toFixed(2)}`;
}

export default function AdminCateringPage() {
  const [summary, setSummary] = useState<Summary | null>(null);
  const [requests, setRequests] = useState<Request[]>([]);
  const [staff, setStaff] = useState<Staff[]>([]);
  const [selected, setSelected] = useState<Request | null>(null);
  const [status, setStatus] = useState("");
  const [search, setSearch] = useState("");
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [busy, setBusy] = useState(false);
  const [form, setForm] = useState({
    internal_notes: "", assigned_staff_id: "", clarify: "", decline: "", linkEmail: "",
    expiry: "", discount: "", terms: "", quotationNotes: "", mode: "fixed", deposit: "", depositDue: "", balanceDue: "", cancelReason: "",
  });

  const loadList = useCallback(async () => {
    const params: Record<string, string> = {};
    if (status) params.status = status;
    if (search) params.search = search;
    const [list, summaryResponse, staffResponse] = await Promise.all([
      api.get<{ data: Request[] }>("/admin/catering", { params }),
      api.get<{ data: Summary }>("/admin/catering/summary").catch(() => null),
      api.get<{ data: Staff[] }>("/admin/catering/staff").catch(() => null),
    ]);
    setRequests(list.data.data);
    if (summaryResponse) setSummary(summaryResponse.data.data);
    if (staffResponse) setStaff(staffResponse.data.data);
  }, [status, search]);

  const loadSelected = useCallback(async (id: number) => {
    const response = await api.get<{ data: Request }>(`/admin/catering/${id}`);
    setSelected(response.data.data);
    setForm((current) => ({
      ...current,
      internal_notes: response.data.data.internal_notes ?? "",
      assigned_staff_id: response.data.data.assigned_staff?.id ? String(response.data.data.assigned_staff.id) : "",
    }));
  }, []);

  useEffect(() => { void loadList().catch(() => setError("We could not load catering requests.")); }, [loadList]);

  async function open(request: Request) {
    setError(""); setNotice("");
    try { await loadSelected(request.id); } catch { setError("We could not open that request."); }
  }

  async function refresh() {
    await loadList();
    if (selected) await loadSelected(selected.id);
  }

  async function run(path: string, body: Record<string, unknown> = {}, method: "post" | "put" | "patch" = "post", successMessage = "Saved.") {
    if (!selected) return;
    setBusy(true); setError(""); setNotice("");
    try {
      await api[method](`/admin/catering/${selected.id}${path}`, body);
      setNotice(successMessage);
      await refresh();
    } catch (exception: unknown) {
      setError((exception as { response?: { data?: { message?: string } } }).response?.data?.message || "That action could not be completed.");
    } finally { setBusy(false); }
  }

  const totalMinor = useMemo(() => Math.round(Number(selected?.invoice?.total ?? selected?.quotation?.total ?? 0) * 100), [selected]);

  function scheduleRows(): { kind: string; due_date?: string; amount?: string; percentage?: string }[] {
    const total = totalMinor / 100;
    if (form.mode === "full") return [{ kind: "balance", amount: total.toFixed(2), due_date: form.depositDue || undefined }];
    if (form.mode === "percentage") {
      const percent = Math.min(100, Math.max(0, Number(form.deposit) || 0));
      const depositCents = Math.round((totalMinor * percent) / 100);
      return [
        { kind: "deposit", percentage: String(percent), due_date: form.depositDue || undefined },
        { kind: "balance", amount: ((totalMinor - depositCents) / 100).toFixed(2), due_date: form.balanceDue || undefined },
      ];
    }
    const depositCents = Math.min(totalMinor, Math.round((Number(form.deposit) || 0) * 100));
    if (depositCents >= totalMinor) return [{ kind: "balance", amount: total.toFixed(2), due_date: form.depositDue || undefined }];
    return [
      { kind: "deposit", amount: (depositCents / 100).toFixed(2), due_date: form.depositDue || undefined },
      { kind: "balance", amount: ((totalMinor - depositCents) / 100).toFixed(2), due_date: form.balanceDue || undefined },
    ];
  }

  return (
    <div className="space-y-5 p-4 sm:p-6">
      <header className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-[var(--color-text)]">Event catering &amp; bulk orders</h1>
          <p className="text-sm text-[var(--color-text-secondary)]">Review requests, issue quotations, configure deposits and confirm production orders.</p>
        </div>
        <div className="flex gap-2">
          <Link to="/admin/catering/production" className="inline-flex min-h-11 items-center gap-2 rounded-xl border px-4 text-sm font-semibold text-[var(--color-text)] no-underline" style={border}><ChefHat size={16} /> Production board</Link>
        </div>
      </header>

      {summary && (
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-6">
          {[
            ["New enquiries", summary.counts.new_enquiries], ["Awaiting review", summary.counts.awaiting_review],
            ["Quotes to approve", summary.counts.quotations_awaiting_approval], ["Awaiting payment", summary.counts.approved_awaiting_payment],
            ["In production", (summary.counts.confirmed_orders ?? 0) + (summary.counts.in_progress ?? 0)], ["Completed", summary.counts.completed],
          ].map(([title, value]) => (
            <div key={String(title)} className={card} style={border}>
              <p className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">{title}</p>
              <p className="mt-1 text-2xl font-bold text-[var(--color-text)]">{Number(value ?? 0)}</p>
            </div>
          ))}
        </div>
      )}

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-3 text-sm text-[var(--color-danger)]">{error}</p>}
      {notice && <p role="status" className="rounded-xl bg-[var(--color-success)]/10 p-3 text-sm text-[var(--color-text)]">{notice}</p>}

      <div className="grid gap-4 xl:grid-cols-[minmax(0,0.9fr)_minmax(0,1.4fr)]">
        <section className="space-y-3">
          <div className="flex flex-wrap gap-2">
            <div className="relative flex-1">
              <Search size={16} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]" />
              <input className={`${field} pl-9`} style={border} placeholder="Search reference, event, customer…" value={search} onChange={(e) => setSearch(e.target.value)} />
            </div>
            <select className={`${field} w-auto`} style={border} value={status} onChange={(e) => setStatus(e.target.value)} aria-label="Filter by status">
              <option value="">All statuses</option>
              {Object.entries(statusLabels).map(([value, text]) => <option key={value} value={value}>{text}</option>)}
            </select>
          </div>

          <div className="space-y-2">
            {requests.map((request) => (
              <button key={request.id} type="button" onClick={() => void open(request)} className={`w-full rounded-xl border p-3 text-left ${selected?.id === request.id ? "border-[var(--color-accent)]" : ""}`} style={border}>
                <div className="flex items-start justify-between gap-2">
                  <div>
                    <p className="font-semibold text-[var(--color-text)]">{request.event_name}</p>
                    <p className="text-xs text-[var(--color-text-secondary)]">{request.event_date} · {request.guest_count ?? "—"} guests · {request.customer?.name ?? request.organisation?.name ?? request.contact_name}</p>
                    <p className="font-mono text-[11px] text-[var(--color-text-secondary)]">{request.reference}</p>
                  </div>
                  <span className="rounded-full bg-[var(--color-surface-secondary)] px-2 py-1 text-[10px] font-bold">{statusLabels[request.status] ?? request.status}</span>
                </div>
              </button>
            ))}
            {requests.length === 0 && <p className={card} style={border}>No catering requests match those filters.</p>}
          </div>
        </section>

        <section className="space-y-4">
          {!selected && <p className={`${card} text-sm text-[var(--color-text-secondary)]`} style={border}>Select a request to review it.</p>}
          {selected && (
            <>
              <div className={card} style={border}>
                <div className="flex flex-wrap items-start justify-between gap-2">
                  <div>
                    <h2 className="text-xl font-bold text-[var(--color-text)]">{selected.event_name}</h2>
                    <p className="font-mono text-xs text-[var(--color-text-secondary)]">{selected.reference} · {selected.request_type}</p>
                  </div>
                  <span className="rounded-full bg-[var(--color-accent)]/10 px-3 py-1 text-xs font-bold text-[var(--color-accent)]">{statusLabels[selected.status] ?? selected.status}</span>
                </div>
                <div className="mt-3 grid gap-2 text-sm sm:grid-cols-2">
                  <p><span className={label}>Event</span><br />{selected.event_date}{selected.service_time ? ` · ${selected.service_time}` : ""}</p>
                  <p><span className={label}>Guests</span><br />{selected.guest_count ?? "—"}</p>
                  <p><span className={label}>Contact</span><br />{selected.contact_name} · {selected.contact_phone} · {selected.contact_email}</p>
                  <p><span className={label}>Fulfilment</span><br />{selected.fulfilment_method === "delivery" ? `${selected.venue_name ?? ""} ${selected.venue_address ?? ""}` : "Collection"}</p>
                  <p><span className={label}>Customer</span><br />{selected.customer?.name ?? "Guest (not linked)"}{selected.organisation ? ` · ${selected.organisation.name}` : ""}</p>
                  <p><span className={label}>Assigned</span><br />{selected.assigned_staff?.name ?? "Unassigned"}</p>
                </div>
                {selected.additional_info && <p className="mt-3 text-sm text-[var(--color-text-secondary)]">Customer notes: {selected.additional_info}</p>}
                {selected.special_instructions && <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Special instructions: {selected.special_instructions}</p>}
                {selected.clarification_message && <p className="mt-2 rounded-lg bg-[var(--color-warning)]/10 p-2 text-sm">Clarification requested: {selected.clarification_message}</p>}
                {selected.decline_reason && <p className="mt-2 rounded-lg bg-[var(--color-danger)]/10 p-2 text-sm text-[var(--color-danger)]">Reason: {selected.decline_reason}</p>}

                <ul className="mt-3 space-y-1 border-t pt-3 text-sm" style={{ borderColor: "var(--color-border)" }}>
                  {selected.items.map((item, index) => <li key={`${item.description}-${index}`} className="flex justify-between gap-3"><span>{parseFloat(item.quantity)} × {item.description}</span><span className="text-[var(--color-text-secondary)]">{money(item.unit_price)} each</span></li>)}
                </ul>
              </div>

              <div className={card} style={border}>
                <h3 className="font-bold text-[var(--color-text)]">Request actions</h3>
                <div className="mt-3 flex flex-wrap gap-2">
                  {selected.status === "received" && <button disabled={busy} onClick={() => void run("/review", {}, "post", "Request marked under review.")} className="min-h-10 rounded-lg bg-[var(--color-accent)] px-3 text-xs font-bold text-white">Mark under review</button>}
                  {selected.status !== "declined" && selected.status !== "cancelled" && <button disabled={busy} onClick={() => void run("/clarify", { message: form.clarify }, "post", "Clarification requested.")} className="min-h-10 rounded-lg border px-3 text-xs font-semibold" style={border}>Request clarification</button>}
                  {!selected.customer && <button disabled={busy} onClick={() => void run("/link-customer", { email: form.linkEmail }, "post", "Customer linked.")} className="min-h-10 rounded-lg border px-3 text-xs font-semibold" style={border}>Link customer</button>}
                  {["under_review", "awaiting_clarification", "quotation_preparation", "quotation_issued", "awaiting_payment"].includes(selected.status) && <button disabled={busy} onClick={() => void run("/decline", { reason: form.decline }, "post", "Request declined.")} className="min-h-10 rounded-lg border px-3 text-xs font-semibold text-[var(--color-danger)]" style={border}>Decline</button>}
                  {["confirmed", "in_progress"].includes(selected.status) && <button disabled={busy} onClick={() => void run("/cancel", { reason: form.cancelReason }, "post", "Catering order cancelled.")} className="min-h-10 rounded-lg border px-3 text-xs font-semibold text-[var(--color-danger)]" style={border}>Cancel order</button>}
                </div>
                <div className="mt-3 grid gap-2 sm:grid-cols-2">
                  <input className={field} style={border} placeholder="Clarification message" value={form.clarify} onChange={(e) => setForm({ ...form, clarify: e.target.value })} />
                  <input className={field} style={border} placeholder="Decline / cancel reason" value={form.decline} onChange={(e) => setForm({ ...form, decline: e.target.value, cancelReason: e.target.value })} />
                  {!selected.customer && <input className={field} style={border} placeholder="Customer email to link" value={form.linkEmail} onChange={(e) => setForm({ ...form, linkEmail: e.target.value })} />}
                </div>
                <div className="mt-3 grid gap-2 sm:grid-cols-[1fr_auto]">
                  <textarea className="min-h-16 w-full rounded-xl border bg-[var(--color-surface)] p-3 text-sm" style={border} placeholder="Internal notes (never shown to customers)" value={form.internal_notes} onChange={(e) => setForm({ ...form, internal_notes: e.target.value })} />
                  <div className="space-y-2">
                    <select className={field} style={border} value={form.assigned_staff_id} onChange={(e) => setForm({ ...form, assigned_staff_id: e.target.value })} aria-label="Assign staff">
                      <option value="">Unassigned</option>
                      {staff.map((member) => <option key={member.id} value={member.id}>{member.name}</option>)}
                    </select>
                    <button disabled={busy} onClick={() => void run("/internal", { internal_notes: form.internal_notes, assigned_staff_id: form.assigned_staff_id ? Number(form.assigned_staff_id) : null }, "patch", "Internal planning saved.")} className="min-h-10 w-full rounded-lg border px-3 text-xs font-semibold" style={border}>Save internal planning</button>
                  </div>
                </div>
              </div>

              <div className={card} style={border}>
                <h3 className="flex items-center gap-2 font-bold text-[var(--color-text)]"><FileText size={16} /> Quotation</h3>
                {selected.quotation ? (
                  <div className="mt-2 space-y-1 text-sm">
                    <p className="flex justify-between"><span>{selected.quotation.document_number}</span><span className="font-bold">{money(selected.quotation.total, selected.quotation.currency)}</span></p>
                    <p className="text-xs text-[var(--color-text-secondary)]">Status: {selected.quotation.status} · revision {selected.quotation.revision}{selected.quotation.expiry_date ? ` · valid until ${selected.quotation.expiry_date}` : ""}</p>
                    <ul className="mt-2 space-y-1 border-t pt-2" style={{ borderColor: "var(--color-border)" }}>
                      {selected.quotation.lines.map((line, index) => <li key={`${line.description}-${index}`} className="flex justify-between gap-3 text-xs"><span>{parseFloat(line.quantity)} × {line.description}</span><span>{money(line.line_total, selected.quotation?.currency)}</span></li>)}
                    </ul>
                  </div>
                ) : <p className="mt-2 text-sm text-[var(--color-text-secondary)]">No quotation yet.</p>}
                {selected.quotations.length > 1 && <p className="mt-2 text-xs text-[var(--color-text-secondary)]">Revisions: {selected.quotations.map((quotation) => `${quotation.revision} (${quotation.status})`).join(", ")}</p>}

                {(!selected.quotation || selected.quotation.status === "draft" || selected.quotation.status === "issued") && selected.customer && (
                  <div className="mt-3 grid gap-2 border-t pt-3 sm:grid-cols-2" style={{ borderColor: "var(--color-border)" }}>
                    <input type="date" className={field} style={border} aria-label="Quotation expiry" value={form.expiry} onChange={(e) => setForm({ ...form, expiry: e.target.value })} />
                    <input type="number" step="0.01" min={0} className={field} style={border} placeholder="Discount amount (GHS)" value={form.discount} onChange={(e) => setForm({ ...form, discount: e.target.value })} />
                    <textarea className="min-h-16 w-full rounded-xl border bg-[var(--color-surface)] p-3 text-sm sm:col-span-2" style={border} placeholder="Terms and conditions shown to the customer" value={form.terms} onChange={(e) => setForm({ ...form, terms: e.target.value })} />
                    <div className="flex flex-wrap gap-2 sm:col-span-2">
                      <button disabled={busy} onClick={() => void run("/quotation", { expiry_date: form.expiry || undefined, discount_amount: form.discount || "0", terms: form.terms || undefined }, "post", "Quotation prepared.")} className="min-h-10 rounded-lg bg-[var(--color-accent)] px-3 text-xs font-bold text-white">Prepare quotation</button>
                      {selected.quotation && <button disabled={busy} onClick={() => void run("/quotation/issue", {}, "post", "Quotation issued.")} className="min-h-10 rounded-lg border px-3 text-xs font-semibold" style={border}>Issue quotation</button>}
                    </div>
                  </div>
                )}
                {selected.quotation?.status === "accepted" && (!selected.invoice || selected.invoice.status === "draft") && (
                  <button disabled={busy} onClick={() => void run("/invoice/issue", {}, "post", "Invoice issued.")} className="mt-3 min-h-10 rounded-lg bg-[var(--color-accent)] px-3 text-xs font-bold text-white">Issue invoice</button>
                )}
              </div>

              {selected.invoice && selected.invoice.status === "issued" && (
                <div className={card} style={border}>
                  <h3 className="font-bold text-[var(--color-text)]">Deposit &amp; payment schedule</h3>
                  <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Invoice {selected.invoice.document_number} · total {money(selected.invoice.total, selected.invoice.currency)}</p>
                  {selected.payment_schedule && (
                    <ul className="mt-2 space-y-1 text-sm">
                      {selected.payment_schedule.schedules.map((row, index) => <li key={`${row.kind}-${index}`} className="flex justify-between gap-2"><span className="capitalize">{row.kind}{row.due_date ? ` · ${row.due_date}` : ""}</span><span>{money(row.amount)} · {row.status.replace("_", " ")}</span></li>)}
                    </ul>
                  )}
                  <div className="mt-3 grid gap-2 sm:grid-cols-2">
                    <select className={field} style={border} value={form.mode} onChange={(e) => setForm({ ...form, mode: e.target.value })} aria-label="Deposit mode">
                      <option value="fixed">Fixed deposit</option>
                      <option value="percentage">Percentage deposit</option>
                      <option value="full">Full payment</option>
                    </select>
                    {form.mode !== "full" && <input type="number" step="0.01" min={0} className={field} style={border} placeholder={form.mode === "percentage" ? "Deposit %" : "Deposit amount (GHS)"} value={form.deposit} onChange={(e) => setForm({ ...form, deposit: e.target.value })} />}
                    <input type="date" className={field} style={border} aria-label="Deposit due date" value={form.depositDue} onChange={(e) => setForm({ ...form, depositDue: e.target.value })} />
                    {form.mode !== "full" && <input type="date" className={field} style={border} aria-label="Balance due date" value={form.balanceDue} onChange={(e) => setForm({ ...form, balanceDue: e.target.value })} />}
                  </div>
                  <button disabled={busy} onClick={() => void run("/payment-schedule", { schedules: scheduleRows() }, "put", "Payment schedule saved.")} className="mt-3 min-h-10 rounded-lg bg-[var(--color-accent)] px-3 text-xs font-bold text-white">Set payment schedule</button>
                </div>
              )}

              <div className={card} style={border}>
                <h3 className="flex items-center gap-2 font-bold text-[var(--color-text)]">{selected.readiness.ready ? <CheckCircle2 size={16} className="text-[var(--color-success)]" /> : <AlertTriangle size={16} className="text-[var(--color-warning)]" />} Order confirmation</h3>
                <div className="mt-2 grid grid-cols-2 gap-2 text-sm sm:grid-cols-4">
                  <p><span className={label}>Required</span><br />{money(selected.readiness.required_amount, selected.readiness.currency)}</p>
                  <p><span className={label}>Settled</span><br />{money(selected.readiness.settled_amount, selected.readiness.currency)}</p>
                  <p><span className={label}>Outstanding</span><br />{money(selected.readiness.outstanding_balance, selected.readiness.currency)}</p>
                  <p><span className={label}>Invoice</span><br />{selected.readiness.invoice_total ? money(selected.readiness.invoice_total, selected.readiness.currency) : "—"}</p>
                </div>
                {!selected.readiness.ready && selected.readiness.reasons.length > 0 && <ul className="mt-2 list-disc space-y-1 pl-5 text-xs text-[var(--color-text-secondary)]">{selected.readiness.reasons.map((reason) => <li key={reason}>{reason}</li>)}</ul>}
                {selected.readiness.ready && <button disabled={busy} onClick={() => void run("/confirm", {}, "post", "Catering order confirmed.")} className="mt-3 min-h-10 rounded-lg bg-[var(--color-accent)] px-3 text-xs font-bold text-white">Confirm production order</button>}
                {selected.order && <p className="mt-2 text-xs text-[var(--color-text-secondary)]">Order {selected.order.order_number} · {selected.order.status} · payment {selected.order.payment_status}</p>}
              </div>

              <div className={card} style={border}>
                <h3 className="flex items-center gap-2 font-bold text-[var(--color-text)]"><Users size={16} /> History</h3>
                <ul className="mt-2 space-y-1 text-xs text-[var(--color-text-secondary)]">
                  {selected.history.map((event, index) => <li key={`${event.action}-${index}`} className="flex justify-between gap-3"><span>{event.action.replace(/_/g, " ")}{event.actor.name ? ` · ${event.actor.name}` : ""}</span><span>{new Date(event.created_at).toLocaleString()}</span></li>)}
                </ul>
              </div>
            </>
          )}
        </section>
      </div>
    </div>
  );
}
