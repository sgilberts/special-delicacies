import { useState, type FormEvent } from "react";
import { Link, useNavigate, useSearchParams } from "react-router-dom";
import { CalendarDays, CheckCircle2, Clock3, MapPin, Users } from "lucide-react";
import api from "@/lib/api";
import customerApi from "@/lib/customerApi";
import type { TrackingTimelineEvent } from "@/types/tracking";
import TrackingTimeline from "@/components/customer/TrackingTimeline";

type Line = { description: string; quantity: string; unit_price: string | null; line_total: string | null };
type Document = { document_number: string; status: string; revision?: number; expiry_date: string | null; total: string | null; currency: string; terms: string | null; lines: Line[] };
type ScheduleRow = { kind: string; due_date: string | null; amount: string; paid_amount: string; outstanding_amount: string; status: string };
type Request = {
  reference: string;
  status: string;
  event_name: string;
  event_type: string | null;
  event_date: string;
  service_time: string | null;
  guest_count: number | null;
  venue_name: string | null;
  venue_address: string | null;
  fulfilment_method: string;
  contact_email: string;
  decline_reason: string | null;
  clarification_message: string | null;
  items: { description: string; quantity: string; unit_price: string | null }[];
  quotation: Document | null;
  invoice: Document | null;
  order: { order_number: string; status: string } | null;
  fulfilment: { stage: string; next_stages?: string[] } | null;
  payment_schedule?: { total: string; settled_amount: string; outstanding_balance: string; schedules: ScheduleRow[] };
  history: { action: string; created_at: string }[];
  // Phase 18: authoritative milestone timeline and the customer's next step.
  timeline?: TrackingTimelineEvent[];
  next_step?: string | null;
};

const field = "min-h-11 w-full rounded-xl border bg-[var(--color-surface)] px-3 text-sm text-[var(--color-text)] outline-none focus:border-[var(--color-accent)]";
const border = { borderColor: "var(--color-border)" } as const;

const statusLabels: Record<string, string> = {
  received: "Received", under_review: "Under review", awaiting_clarification: "Awaiting clarification",
  quotation_preparation: "Quotation preparation", quotation_issued: "Quotation issued — awaiting your approval",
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

export default function CateringTrackPage() {
  const [params] = useSearchParams();
  const navigate = useNavigate();
  const [reference, setReference] = useState(params.get("reference") ?? "");
  const [email, setEmail] = useState("");
  const [request, setRequest] = useState<Request | null>(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const [claimOpen, setClaimOpen] = useState(false);
  const [claim, setClaim] = useState({ name: "", password: "", password_confirmation: "" });

  async function lookup(event: FormEvent) {
    event.preventDefault();
    setError(""); setBusy(true);
    try {
      const response = await api.post<{ data: Request }>("/catering/lookup", { reference, email });
      setRequest(response.data.data);
      setClaim((current) => ({ ...current, name: current.name || response.data.data.event_name }));
    } catch (exception: unknown) {
      setError((exception as { response?: { data?: { message?: string } } }).response?.data?.message || "We could not find that request.");
      setRequest(null);
    } finally { setBusy(false); }
  }

  async function claimAccount(event: FormEvent) {
    event.preventDefault();
    setError(""); setBusy(true);
    try {
      const response = await customerApi.post<{ data: { token: string } }>(`/catering/requests/${encodeURIComponent(reference)}/claim`, {
        email, ...claim,
      });
      sessionStorage.setItem("special_delicacies_customer_token", response.data.data.token);
      navigate(`/account/catering/${encodeURIComponent(reference)}`);
    } catch (exception: unknown) {
      setError((exception as { response?: { data?: { message?: string } } }).response?.data?.message || "We could not create your account.");
    } finally { setBusy(false); }
  }

  return (
    <main className="mx-auto max-w-4xl space-y-5 px-4 py-8 sm:px-6">
      <header>
        <p className="text-xs font-bold uppercase tracking-[0.2em] text-[var(--color-accent)]">Catering follow-up</p>
        <h1 className="mt-2 text-2xl font-bold text-[var(--color-text)]">Track your catering request</h1>
        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Enter your reference and the email address used on the request.</p>
      </header>

      <form onSubmit={lookup} className="grid gap-3 rounded-2xl border bg-[var(--color-surface)] p-5 sm:grid-cols-[1fr_1fr_auto]" style={border}>
        <div>
          <label className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]" htmlFor="reference">Reference</label>
          <input id="reference" className={`${field} mt-1 font-mono`} style={border} required value={reference} onChange={(e) => setReference(e.target.value)} placeholder="CAT-…" />
        </div>
        <div>
          <label className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]" htmlFor="email">Email</label>
          <input id="email" type="email" className={`${field} mt-1`} style={border} required value={email} onChange={(e) => setEmail(e.target.value)} />
        </div>
        <button type="submit" disabled={busy} className="min-h-11 self-end rounded-xl bg-[var(--color-accent)] px-5 text-sm font-bold text-white disabled:opacity-60">{busy ? "Looking up…" : "Find request"}</button>
      </form>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}

      {request && (
        <div className="space-y-4">
          <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={border}>
            <div className="flex flex-wrap items-start justify-between gap-3">
              <div>
                <h2 className="text-xl font-bold text-[var(--color-text)]">{request.event_name}</h2>
                <p className="font-mono text-xs text-[var(--color-text-secondary)]">{request.reference}</p>
              </div>
              <span className="rounded-full bg-[var(--color-accent)]/10 px-3 py-1 text-xs font-bold text-[var(--color-accent)]">{statusLabels[request.status] ?? request.status}</span>
            </div>
            <div className="mt-4 grid gap-2 text-sm text-[var(--color-text)] sm:grid-cols-3">
              <p className="flex items-center gap-2"><CalendarDays size={16} /> {request.event_date}{request.service_time ? ` · ${request.service_time}` : ""}</p>
              {request.guest_count ? <p className="flex items-center gap-2"><Users size={16} /> {request.guest_count} guests</p> : null}
              <p className="flex items-center gap-2"><MapPin size={16} /> {request.fulfilment_method === "delivery" ? request.venue_name || request.venue_address : "Collection"}</p>
            </div>
            {request.clarification_message && <p className="mt-3 rounded-xl bg-[var(--color-warning)]/10 p-3 text-sm text-[var(--color-text)]">We need more information: {request.clarification_message}</p>}
            {request.decline_reason && <p className="mt-3 rounded-xl bg-[var(--color-danger)]/10 p-3 text-sm text-[var(--color-danger)]">{request.decline_reason}</p>}
          </section>

          <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={border}>
            <h3 className="text-lg font-bold text-[var(--color-text)]">Requested items</h3>
            <ul className="mt-3 space-y-2 text-sm">
              {request.items.map((item, index) => (
                <li key={`${item.description}-${index}`} className="flex justify-between gap-3">
                  <span className="text-[var(--color-text)]">{parseFloat(item.quantity)} × {item.description}</span>
                  {item.unit_price && <span className="text-[var(--color-text-secondary)]">{money(item.unit_price)} each</span>}
                </li>
              ))}
            </ul>
          </section>

          {request.quotation && (
            <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={border}>
              <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="text-lg font-bold text-[var(--color-text)]">Quotation {request.quotation.document_number}</h3>
                <span className="rounded-full bg-[var(--color-surface-secondary)] px-3 py-1 text-xs font-bold capitalize">{request.quotation.status}{request.quotation.revision ? ` · revision ${request.quotation.revision}` : ""}</span>
              </div>
              <ul className="mt-3 space-y-2 text-sm">
                {request.quotation.lines.map((line, index) => (
                  <li key={`${line.description}-${index}`} className="flex justify-between gap-3">
                    <span className="text-[var(--color-text)]">{parseFloat(line.quantity)} × {line.description}</span>
                    <span className="font-semibold text-[var(--color-text)]">{money(line.line_total, request.quotation?.currency)}</span>
                  </li>
                ))}
              </ul>
              <div className="mt-3 flex justify-between border-t pt-3 text-base font-bold" style={{ borderColor: "var(--color-border)" }}>
                <span>Total</span><span>{money(request.quotation.total, request.quotation.currency)}</span>
              </div>
              {request.quotation.expiry_date && <p className="mt-2 text-xs text-[var(--color-text-secondary)]">Valid until {request.quotation.expiry_date}</p>}
              {request.quotation.terms && <p className="mt-2 whitespace-pre-line text-xs text-[var(--color-text-secondary)]">{request.quotation.terms}</p>}
            </section>
          )}

          {request.payment_schedule && (
            <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={border}>
              <h3 className="text-lg font-bold text-[var(--color-text)]">Payment schedule</h3>
              <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Settled {money(request.payment_schedule.settled_amount)} of {money(request.payment_schedule.total)} · Outstanding {money(request.payment_schedule.outstanding_balance)}</p>
              <ul className="mt-3 space-y-2 text-sm">
                {request.payment_schedule.schedules.map((row, index) => (
                  <li key={`${row.kind}-${index}`} className="flex flex-wrap items-center justify-between gap-2 rounded-xl border p-3" style={border}>
                    <span className="font-semibold capitalize text-[var(--color-text)]">{row.kind}{row.due_date ? ` · due ${row.due_date}` : ""}</span>
                    <span className="text-[var(--color-text-secondary)]">{money(row.amount)} · <span className="capitalize">{row.status.replace("_", " ")}</span></span>
                  </li>
                ))}
              </ul>
            </section>
          )}

          {request.fulfilment && (
            <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={border}>
              <h3 className="flex items-center gap-2 text-lg font-bold text-[var(--color-text)]"><Clock3 size={18} /> Progress</h3>
              <p className="mt-2 text-sm font-semibold text-[var(--color-accent)]">{stageLabels[request.fulfilment.stage] ?? request.fulfilment.stage}</p>
              {request.order && <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Order {request.order.order_number} · {request.order.status.replace(/_/g, " ")}</p>}
            </section>
          )}

          {request.status === "awaiting_payment" && !request.order && (
            <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={border}>
              <h3 className="flex items-center gap-2 text-lg font-bold text-[var(--color-text)]"><CheckCircle2 size={18} /> Next step</h3>
              <p className="mt-2 text-sm text-[var(--color-text-secondary)]">Your quotation is approved. Sign in to your customer account to pay the required deposit and track confirmation.</p>
              <Link to="/account/login" className="mt-3 inline-flex min-h-11 items-center rounded-xl bg-[var(--color-accent)] px-4 text-sm font-semibold text-white no-underline">Sign in to continue</Link>
            </section>
          )}

          {request.quotation?.status === "issued" && (
            <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={border}>
              <h3 className="text-lg font-bold text-[var(--color-text)]">Approve your quotation</h3>
              <p className="mt-1 text-sm text-[var(--color-text-secondary)]">For your security, approving a quotation needs a customer account so we can verify you.</p>
              {!claimOpen ? (
                <button type="button" onClick={() => setClaimOpen(true)} className="mt-3 min-h-11 rounded-xl bg-[var(--color-accent)] px-4 text-sm font-semibold text-white">Create my account to approve</button>
              ) : (
                <form onSubmit={claimAccount} className="mt-3 grid gap-3 sm:grid-cols-2">
                  <input className={`${field} sm:col-span-2`} style={border} required minLength={2} placeholder="Your name" value={claim.name} onChange={(e) => setClaim({ ...claim, name: e.target.value })} />
                  <input className={field} style={border} type="password" required minLength={10} placeholder="Choose a password" value={claim.password} onChange={(e) => setClaim({ ...claim, password: e.target.value })} />
                  <input className={field} style={border} type="password" required minLength={10} placeholder="Confirm password" value={claim.password_confirmation} onChange={(e) => setClaim({ ...claim, password_confirmation: e.target.value })} />
                  <button type="submit" disabled={busy} className="min-h-11 rounded-xl bg-[var(--color-accent)] px-4 text-sm font-bold text-white disabled:opacity-60 sm:col-span-2">{busy ? "Creating account…" : "Create account and continue"}</button>
                </form>
              )}
            </section>
          )}

          <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={border}>
            <h3 className="text-lg font-bold text-[var(--color-text)]">Activity</h3>
            {request.next_step && <p className="mt-1 text-sm text-[var(--color-text-secondary)]">{request.next_step}</p>}
            <div className="mt-3">
              <TrackingTimeline
                events={request.timeline ?? request.history.map((event, index) => ({ key: `${event.action}-${index}`, at: event.created_at, label: event.action.replace(/_/g, " ") }))}
              />
            </div>
          </section>
        </div>
      )}
    </main>
  );
}
