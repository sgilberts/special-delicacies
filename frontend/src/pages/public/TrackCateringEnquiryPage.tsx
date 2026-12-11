import { useCallback, useEffect, useRef, useState, type FormEvent } from "react";
import { Link, useSearchParams } from "react-router-dom";
import { AlertCircle, CalendarDays, CheckCircle2, Clock3, MapPin, RefreshCw, Users } from "lucide-react";
import api from "@/lib/api";
import type { TrackingTimelineEvent } from "@/types/tracking";
import TrackingTimeline from "@/components/customer/TrackingTimeline";
import PageHeader from "@/components/public/PageHeader";
import ThemeToggle from "@/components/public/ThemeToggle";
import CopyButton from "@/components/ui/CopyButton";
import { MotionPage } from "@/components/ui/MotionPrimitives";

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
  clarification_message: string | null;
  decline_reason: string | null;
  submitted_at: string | null;
  quotation: { document_number: string; status: string; revision?: number | null } | null;
  invoice: { document_number: string; status: string } | null;
  order: { order_number: string; status: string; payment_status: string } | null;
  items: { description: string; quantity: string }[];
  timeline?: TrackingTimelineEvent[];
  next_step?: string | null;
};

const statusLabels: Record<string, string> = {
  received: "Enquiry received",
  under_review: "Under restaurant review",
  awaiting_clarification: "Clarification requested",
  quotation_preparation: "Quotation being prepared",
  quotation_issued: "Quotation sent",
  awaiting_payment: "Awaiting payment",
  confirmed: "Confirmed",
  in_progress: "In production",
  completed: "Completed",
  declined: "Declined",
  cancelled: "Cancelled",
};

const statusOrder = [
  "received", "under_review", "awaiting_clarification", "quotation_preparation",
  "quotation_issued", "awaiting_payment", "confirmed", "in_progress", "completed",
];

function stageReached(status: string, stage: string): "done" | "current" | "pending" {
  if (status === stage) return "current";
  const current = statusOrder.indexOf(status);
  const target = statusOrder.indexOf(stage);
  if (current < 0 || target < 0) return "pending";
  return target < current ? "done" : "pending";
}

const formatDate = (value: string | null) => (value ? new Date(value).toLocaleString() : "—");

export default function TrackCateringEnquiryPage() {
  const [params] = useSearchParams();
  const [reference, setReference] = useState(params.get("reference") ?? "");
  const [phone, setPhone] = useState(params.get("phone") ?? "");
  const [request, setRequest] = useState<Request | null>(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const autoKey = useRef("");
  const inFlight = useRef(false);

  const track = useCallback(async (referenceValue: string, phoneValue: string) => {
    if (inFlight.current) return;
    inFlight.current = true;
    setBusy(true);
    setError("");
    try {
      const response = await api.post<{ data: Request }>("/catering/track", {
        reference: referenceValue.trim(),
        phone: phoneValue.trim(),
      });
      setRequest(response.data.data);
    } catch (exception: unknown) {
      const payload = (exception as { response?: { data?: { message?: string } } }).response?.data;
      setError(payload?.message || "We could not find that catering enquiry.");
      setRequest(null);
    } finally {
      inFlight.current = false;
      setBusy(false);
    }
  }, []);

  // The e-mail link carries both values, so a visitor never re-types them: the
  // form is populated from the URL and tracking starts on its own. A link that
  // changes to a different reference/phone pair is tracked again, while the same
  // pair never re-fires (no request loop).
  useEffect(() => {
    const urlReference = params.get("reference") ?? "";
    const urlPhone = params.get("phone") ?? "";
    if (!urlReference || !urlPhone) return;
    const key = `${urlReference}|${urlPhone}`;
    if (autoKey.current === key) return;
    autoKey.current = key;
    setReference(urlReference);
    setPhone(urlPhone);
    setRequest(null);
    void track(urlReference, urlPhone);
  }, [params, track]);

  function submit(event: FormEvent) {
    event.preventDefault();
    void track(reference, phone);
  }

  const hasLinkValues = Boolean(params.get("reference") && params.get("phone"));

  return (
    <div className="flex min-h-screen flex-col bg-[var(--color-background)] text-[var(--color-text)]">
      <PageHeader
        eyebrow="Catering follow-up"
        title="Track your catering enquiry"
        subtitle="Your enquiry reference and the phone number you gave us are all we need."
        align="start"
        actions={(
          <div className="flex flex-wrap items-center gap-2">
            <ThemeToggle />
            <Link to="/catering" className="sd-btn sd-btn--secondary">Start a new enquiry</Link>
          </div>
        )}
      />

      <MotionPage className="sd-section-tight flex-1">
        <div className="sd-container">
          <div className="mx-auto w-full max-w-4xl space-y-5">
            <form onSubmit={submit} className="sd-panel grid gap-3 sm:grid-cols-[1fr_1fr_auto]">
              <div>
                <label className="sd-field-label" htmlFor="reference">Enquiry reference</label>
                <input
                  id="reference"
                  className="sd-input mt-1 font-mono"
                  required
                  value={reference}
                  onChange={(event) => setReference(event.target.value)}
                  placeholder="CAT-…"
                />
              </div>
              <div>
                <label className="sd-field-label" htmlFor="phone">Phone number</label>
                <input
                  id="phone"
                  type="tel"
                  className="sd-input mt-1"
                  required
                  value={phone}
                  onChange={(event) => setPhone(event.target.value)}
                  placeholder="024 000 0000"
                />
              </div>
              <button type="submit" disabled={busy} className="sd-btn sd-btn--primary self-end">
                {busy ? "Tracking…" : "Track enquiry"}
              </button>
            </form>

            {hasLinkValues && (
              <p className="sd-body text-center text-[var(--color-text-secondary)]" role="status">
                We filled in your reference and phone number from your e-mail link.
              </p>
            )}

            {busy && !request && (
              <div className="sd-panel flex items-center gap-3" role="status" aria-live="polite">
                <RefreshCw size={18} className="animate-spin text-[var(--color-accent)]" aria-hidden="true" />
                <p className="sd-body text-[var(--color-text-secondary)]">Looking up your catering enquiry…</p>
              </div>
            )}

            {error && (
              <div role="alert" className="sd-panel border-[var(--color-danger)]">
                <p className="flex items-center gap-2 font-semibold text-[var(--color-danger)]">
                  <AlertCircle size={18} aria-hidden="true" /> We could not open that enquiry
                </p>
                <p className="sd-body mt-2 text-[var(--color-text-secondary)]">
                  Check that the reference and the phone number match the enquiry you sent us, then try again.
                </p>
                <div className="mt-3 flex flex-wrap gap-2">
                  <button type="button" onClick={() => void track(reference, phone)} className="sd-btn sd-btn--primary sd-btn--sm">
                    <RefreshCw size={15} aria-hidden="true" /> Try again
                  </button>
                  <Link to="/catering" className="sd-btn sd-btn--ghost sd-btn--sm">Send a new enquiry</Link>
                </div>
              </div>
            )}

            {request && (
              <div className="space-y-4">
                <section className="sd-panel">
                  <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                      <h2 className="sd-headline-md">{request.event_name}</h2>
                      <div className="mt-1 flex flex-wrap items-center gap-2">
                        <p className="font-mono text-xs text-[var(--color-text-secondary)]">{request.reference}</p>
                        <CopyButton value={request.reference} label="Copy" />
                      </div>
                    </div>
                    <span className="sd-chip sd-chip--accent">{statusLabels[request.status] ?? request.status}</span>
                  </div>
                  <div className="mt-4 grid gap-2 text-sm text-[var(--color-text)] sm:grid-cols-3">
                    <p className="flex items-center gap-2"><CalendarDays size={16} aria-hidden="true" /> {request.event_date}{request.service_time ? ` · ${request.service_time}` : ""}</p>
                    {request.guest_count ? <p className="flex items-center gap-2"><Users size={16} aria-hidden="true" /> {request.guest_count} guests</p> : null}
                    <p className="flex items-center gap-2">
                      <MapPin size={16} aria-hidden="true" />
                      {request.fulfilment_method === "delivery" ? request.venue_name || request.venue_address : "Collection"}
                    </p>
                  </div>
                  <p className="sd-body mt-3 text-[var(--color-text-secondary)]">Request received {formatDate(request.submitted_at)}</p>
                  {request.clarification_message && (
                    <p className="sd-inset mt-3 p-3 text-sm text-[var(--color-text)]">
                      The restaurant needs more information: {request.clarification_message}
                    </p>
                  )}
                  {request.decline_reason && <p className="sd-error mt-3">{request.decline_reason}</p>}
                  {request.next_step && (
                    <p className="sd-inset mt-3 p-3 text-sm text-[var(--color-text)]">
                      <strong>What happens next:</strong> {request.next_step}
                    </p>
                  )}
                </section>

                <section className="sd-panel">
                  <h2 className="sd-headline-sm">Progress</h2>
                  <ol className="mt-3 grid gap-2 sm:grid-cols-2">
                    {statusOrder.map((stage) => {
                      const reached = stageReached(request.status, stage);
                      return (
                        <li key={stage} className="flex items-center gap-2 text-sm">
                          <CheckCircle2
                            size={16}
                            aria-hidden="true"
                            className={reached === "pending" ? "text-[var(--color-border)]" : "text-[var(--color-accent)]"}
                          />
                          <span className={reached === "pending" ? "text-[var(--color-text-secondary)]" : "font-semibold text-[var(--color-text)]"}>
                            {statusLabels[stage]}
                          </span>
                          {reached === "current" && <span className="sd-chip">Now</span>}
                        </li>
                      );
                    })}
                  </ol>
                </section>

                <section className="sd-panel">
                  <h2 className="sd-headline-sm">Documents</h2>
                  <dl className="mt-3 grid gap-3 sm:grid-cols-3">
                    {[
                      ["Quotation", request.quotation ? `${request.quotation.document_number}${request.quotation.revision ? ` (v${request.quotation.revision})` : ""} · ${request.quotation.status}` : "Not prepared yet"],
                      ["Invoice", request.invoice ? `${request.invoice.document_number} · ${request.invoice.status}` : "Not issued yet"],
                      ["Payment", request.order ? request.order.payment_status.replace(/_/g, " ") : request.invoice ? "Awaiting payment" : "Not due yet"],
                    ].map(([label, value]) => (
                      <div key={label} className="sd-inset p-3">
                        <dt className="text-xs text-[var(--color-text-secondary)]">{label}</dt>
                        <dd className="mt-1 text-sm font-semibold capitalize">{value}</dd>
                      </div>
                    ))}
                  </dl>
                  {request.status === "awaiting_clarification" && (
                    <p className="sd-body mt-3 text-[var(--color-text-secondary)]">
                      Reply to the clarification from your customer account so we can verify you before answering.
                      <Link to="/account/login" className="sd-btn sd-btn--primary sd-btn--sm mt-3 w-full sm:w-auto">Sign in to reply</Link>
                    </p>
                  )}
                </section>

                <section className="sd-panel">
                  <h2 className="sd-headline-sm">Requested items</h2>
                  <ul className="mt-3 space-y-2 text-sm">
                    {request.items.map((item, index) => (
                      <li key={`${item.description}-${index}`} className="flex justify-between gap-3">
                        <span>{Number(item.quantity)} × {item.description}</span>
                      </li>
                    ))}
                  </ul>
                </section>

                <section className="sd-panel">
                  <h2 className="flex items-center gap-2 sd-headline-sm"><Clock3 size={18} aria-hidden="true" /> Activity</h2>
                  <div className="mt-3">
                    <TrackingTimeline events={request.timeline ?? []} />
                  </div>
                </section>
              </div>
            )}
          </div>
        </div>
      </MotionPage>
    </div>
  );
}
