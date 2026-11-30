import { useCallback, useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { CalendarDays, CheckCircle2, Clock3, MapPin, Users } from "lucide-react";
import customerApi from "@/lib/customerApi";

type Line = { description: string; quantity: string; unit_price: string | null; line_total: string | null };
type Document = { document_number: string; status: string; revision?: number; expiry_date: string | null; currency: string; subtotal: string | null; discount_amount: string | null; tax_amount: string | null; total: string | null; terms: string | null; notes: string | null; lines: Line[] };
type ScheduleRow = { kind: string; due_date: string | null; amount: string; paid_amount: string; outstanding_amount: string; status: string };
type Request = {
  reference: string;
  status: string;
  event_name: string;
  event_date: string;
  service_time: string | null;
  guest_count: number | null;
  venue_name: string | null;
  venue_address: string | null;
  fulfilment_method: string;
  special_instructions: string | null;
  clarification_message: string | null;
  decline_reason: string | null;
  items: { description: string; quantity: string; unit_price: string | null }[];
  quotation: Document | null;
  invoice: Document | null;
  order: { order_number: string; status: string; payment_status: string } | null;
  fulfilment: { stage: string } | null;
  payment_schedule?: { total: string; settled_amount: string; outstanding_balance: string; schedules: ScheduleRow[] };
  history: { action: string; created_at: string }[];
};

const border = { borderColor: "var(--color-border)" } as const;
const statusLabels: Record<string, string> = {
  received: "Received", under_review: "Under review", awaiting_clarification: "Awaiting clarification",
  quotation_preparation: "Preparing quotation", quotation_issued: "Quotation awaiting your approval",
  awaiting_payment: "Awaiting payment", confirmed: "Confirmed", in_progress: "In production",
  completed: "Completed", declined: "Declined", cancelled: "Cancelled",
};
const stageLabels: Record<string, string> = {
  production_planning: "Production planning", scheduled_for_preparation: "Scheduled for preparation",
  preparing: "Preparing", quality_check: "Quality check", packed: "Packed", ready_for_collection: "Ready for collection",
  ready_for_dispatch: "Ready for dispatch", dispatched: "Dispatched", delivered: "Delivered", collected: "Collected",
  completed: "Completed", cancelled: "Cancelled",
};

function money(value: string | null, currency = "GHS"): string {
  return value === null ? "—" : `${currency} ${value}`;
}

export default function CustomerCateringDetailPage() {
  const { reference = "" } = useParams();
  const [request, setRequest] = useState<Request | null>(null);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [comment, setComment] = useState("");
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    try {
      const response = await customerApi.get<{ data: Request }>(`/customer/catering/${encodeURIComponent(reference)}`);
      setRequest(response.data.data);
    } catch {
      setError("This catering request is unavailable for your account.");
    }
  }, [reference]);

  useEffect(() => { void load(); }, [load]);

  async function respond(action: "approve" | "decline") {
    setBusy(true); setError(""); setNotice("");
    try {
      await customerApi.post(`/customer/catering/${encodeURIComponent(reference)}/${action}`, { comment: comment || undefined });
      setNotice(action === "approve" ? "Quotation approved. We will issue the invoice and payment schedule." : "Quotation declined.");
      setComment("");
      await load();
    } catch (exception: unknown) {
      setError((exception as { response?: { data?: { message?: string } } }).response?.data?.message || "We could not update this quotation.");
    } finally { setBusy(false); }
  }

  if (!request) {
    return <main className="mx-auto max-w-4xl px-4 py-8 sm:px-6"><Link to="/account/catering" className="text-sm font-semibold text-[var(--color-accent)]">← Catering requests</Link>{error && <p role="alert" className="mt-4 rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}</main>;
  }

  const canRespond = request.quotation?.status === "issued";

  return (
    <main className="mx-auto max-w-4xl space-y-5 px-4 py-8 sm:px-6">
      <div>
        <Link to="/account/catering" className="text-sm font-semibold text-[var(--color-accent)]">← Catering requests</Link>
        <div className="mt-2 flex flex-wrap items-start justify-between gap-3">
          <div>
            <h1 className="text-2xl font-bold text-[var(--color-text)]">{request.event_name}</h1>
            <p className="font-mono text-xs text-[var(--color-text-secondary)]">{request.reference}</p>
          </div>
          <span className="rounded-full bg-[var(--color-accent)]/10 px-3 py-1 text-xs font-bold text-[var(--color-accent)]">{statusLabels[request.status] ?? request.status}</span>
        </div>
      </div>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}
      {notice && <p role="status" className="rounded-xl bg-[var(--color-success)]/10 p-4 text-sm text-[var(--color-text)]">{notice}</p>}
      {request.clarification_message && <p className="rounded-xl bg-[var(--color-warning)]/10 p-4 text-sm text-[var(--color-text)]">We need more information: {request.clarification_message}</p>}
      {request.decline_reason && <p className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{request.decline_reason}</p>}

      <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={border}>
        <div className="grid gap-2 text-sm text-[var(--color-text)] sm:grid-cols-3">
          <p className="flex items-center gap-2"><CalendarDays size={16} /> {request.event_date}{request.service_time ? ` · ${request.service_time}` : ""}</p>
          {request.guest_count ? <p className="flex items-center gap-2"><Users size={16} /> {request.guest_count} guests</p> : null}
          <p className="flex items-center gap-2"><MapPin size={16} /> {request.fulfilment_method === "delivery" ? request.venue_name || request.venue_address : "Collection"}</p>
        </div>
        {request.special_instructions && <p className="mt-3 text-sm text-[var(--color-text-secondary)]">Instructions: {request.special_instructions}</p>}
      </section>

      <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={border}>
        <h2 className="text-lg font-bold text-[var(--color-text)]">Requested items</h2>
        <ul className="mt-3 space-y-2 text-sm">
          {request.items.map((item, index) => (
            <li key={`${item.description}-${index}`} className="flex justify-between gap-3"><span>{parseFloat(item.quantity)} × {item.description}</span>{item.unit_price && <span className="text-[var(--color-text-secondary)]">{money(item.unit_price)} each</span>}</li>
          ))}
        </ul>
      </section>

      {request.quotation && (
        <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={border}>
          <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 className="text-lg font-bold text-[var(--color-text)]">Quotation {request.quotation.document_number}</h2>
            <span className="rounded-full bg-[var(--color-surface-secondary)] px-3 py-1 text-xs font-bold capitalize">{request.quotation.status}{request.quotation.revision ? ` · revision ${request.quotation.revision}` : ""}</span>
          </div>
          <ul className="mt-3 space-y-2 text-sm">
            {request.quotation.lines.map((line, index) => (
              <li key={`${line.description}-${index}`} className="flex justify-between gap-3"><span>{parseFloat(line.quantity)} × {line.description}</span><span className="font-semibold">{money(line.line_total, request.quotation?.currency)}</span></li>
            ))}
          </ul>
          <div className="mt-3 space-y-1 border-t pt-3 text-sm" style={{ borderColor: "var(--color-border)" }}>
            <p className="flex justify-between"><span className="text-[var(--color-text-secondary)]">Subtotal</span><span>{money(request.quotation.subtotal, request.quotation.currency)}</span></p>
            {request.quotation.discount_amount && parseFloat(request.quotation.discount_amount) > 0 && <p className="flex justify-between"><span className="text-[var(--color-text-secondary)]">Discount</span><span>−{money(request.quotation.discount_amount, request.quotation.currency)}</span></p>}
            {request.quotation.tax_amount && parseFloat(request.quotation.tax_amount) > 0 && <p className="flex justify-between"><span className="text-[var(--color-text-secondary)]">Tax</span><span>{money(request.quotation.tax_amount, request.quotation.currency)}</span></p>}
            <p className="flex justify-between text-base font-bold"><span>Total</span><span>{money(request.quotation.total, request.quotation.currency)}</span></p>
          </div>
          {request.quotation.expiry_date && <p className="mt-2 text-xs text-[var(--color-text-secondary)]">Valid until {request.quotation.expiry_date}</p>}
          {request.quotation.terms && <p className="mt-2 whitespace-pre-line text-xs text-[var(--color-text-secondary)]">{request.quotation.terms}</p>}

          {canRespond && (
            <div className="mt-4 space-y-3 border-t pt-4" style={{ borderColor: "var(--color-border)" }}>
              <label className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]" htmlFor="comment">Comment (optional)</label>
              <textarea id="comment" className="min-h-16 w-full rounded-xl border bg-[var(--color-surface)] p-3 text-sm" style={border} maxLength={1000} value={comment} onChange={(e) => setComment(e.target.value)} />
              <div className="flex flex-wrap gap-2">
                <button type="button" disabled={busy} onClick={() => void respond("approve")} className="min-h-11 rounded-xl bg-[var(--color-accent)] px-5 text-sm font-bold text-white disabled:opacity-60">Approve quotation</button>
                <button type="button" disabled={busy} onClick={() => void respond("decline")} className="min-h-11 rounded-xl border px-5 text-sm font-semibold text-[var(--color-danger)]" style={border}>Decline</button>
              </div>
            </div>
          )}
        </section>
      )}

      {request.payment_schedule && (
        <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={border}>
          <h2 className="text-lg font-bold text-[var(--color-text)]">Payment schedule</h2>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Settled {money(request.payment_schedule.settled_amount)} of {money(request.payment_schedule.total)} · Outstanding {money(request.payment_schedule.outstanding_balance)}</p>
          <ul className="mt-3 space-y-2 text-sm">
            {request.payment_schedule.schedules.map((row, index) => (
              <li key={`${row.kind}-${index}`} className="flex flex-wrap items-center justify-between gap-2 rounded-xl border p-3" style={border}>
                <span className="font-semibold capitalize">{row.kind}{row.due_date ? ` · due ${row.due_date}` : ""}</span>
                <span className="text-[var(--color-text-secondary)]">{money(row.amount)} · <span className="capitalize">{row.status.replace("_", " ")}</span></span>
              </li>
            ))}
          </ul>
          {request.status === "awaiting_payment" && (
            <Link to="/account/deposits" className="mt-4 inline-flex min-h-11 items-center rounded-xl bg-[var(--color-accent)] px-4 text-sm font-semibold text-white no-underline">Make a deposit payment</Link>
          )}
        </section>
      )}

      {request.fulfilment && (
        <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={border}>
          <h2 className="flex items-center gap-2 text-lg font-bold text-[var(--color-text)]"><Clock3 size={18} /> Progress</h2>
          <p className="mt-2 text-sm font-semibold text-[var(--color-accent)]">{stageLabels[request.fulfilment.stage] ?? request.fulfilment.stage}</p>
          {request.order && <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Order {request.order.order_number} · {request.order.status.replace(/_/g, " ")} · payment {request.order.payment_status}</p>}
        </section>
      )}

      {request.order && request.status === "completed" && (
        <p className="flex items-center gap-2 rounded-xl bg-[var(--color-success)]/10 p-4 text-sm text-[var(--color-text)]"><CheckCircle2 size={18} /> This catering order is complete. Thank you for choosing us.</p>
      )}

      {request.history.length > 0 && (
        <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={border}>
          <h2 className="text-lg font-bold text-[var(--color-text)]">Activity</h2>
          <ul className="mt-3 space-y-2 text-sm">
            {request.history.map((event, index) => (
              <li key={`${event.action}-${index}`} className="flex justify-between gap-3 text-[var(--color-text-secondary)]"><span className="capitalize">{event.action.replace(/_/g, " ")}</span><span>{new Date(event.created_at).toLocaleString()}</span></li>
            ))}
          </ul>
        </section>
      )}
    </main>
  );
}
