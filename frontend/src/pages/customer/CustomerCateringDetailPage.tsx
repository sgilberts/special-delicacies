import { useCallback, useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { AlertCircle, ArrowLeft, MessageSquare, Send } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import CopyButton from "@/components/ui/CopyButton";
import { MotionPage } from "@/components/ui/MotionPrimitives";
import { useCustomerDataset } from "@/app/providers/useCustomerDataset";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import { formatCedis, getOrderStatusMeta } from "@/lib/hospitality";
import { verificationGate } from "@/lib/verificationGate";
import InvoicePaymentPanel from "@/components/customer/InvoicePaymentPanel";
import type { CateringDocument, CateringRequestRecord } from "@/types/api";

function money(value: string | null | undefined): string {
  return value === null || value === undefined || value === "" ? "—" : formatCedis(value);
}

function dateLabel(value: string | null | undefined): string {
  if (!value) return "—";
  const parsed = new Date(value);
  return Number.isNaN(parsed.getTime()) ? value : parsed.toLocaleDateString(undefined, { day: "2-digit", month: "short", year: "numeric" });
}

function Field({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="sd-inset p-3.5">
      <strong className="block text-[11px] uppercase tracking-wider text-[var(--color-text-secondary)]">{label}</strong>
      <span className="font-bold text-[var(--color-text)]">{children}</span>
    </div>
  );
}

function DocumentCard({ title, document }: { title: string; document: CateringDocument }) {
  const summary = document.payment_summary;
  return (
    <section className="sd-panel space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="sd-headline-md">
          {title} · {document.document_number}
        </h2>
        <span className="sd-chip">
          {document.status.replace(/_/g, " ")}
        </span>
      </div>
      {document.issue_date && (
        <p className="text-xs text-[var(--color-text-secondary)]">
          Issued {dateLabel(document.issue_date)}{document.expiry_date ? ` · Valid until ${dateLabel(document.expiry_date)}` : ""}
        </p>
      )}
      <ul className="space-y-2 text-sm text-[var(--color-text)]">
        {document.lines.map((line, index) => (
          <li key={`${document.document_number}-${index}`} className="flex justify-between gap-3 border-b border-[var(--color-border)] pb-2 last:border-0">
            <span>
              {line.description}
              <span className="block text-xs text-[var(--color-text-secondary)]">
                {line.quantity} × {money(line.unit_price)}
              </span>
            </span>
            <span className="font-bold tabular-nums">{money(line.line_total)}</span>
          </li>
        ))}
      </ul>
      <div className="grid gap-2 text-sm sm:grid-cols-2">
        <p className="flex justify-between gap-3"><span className="text-[var(--color-text-secondary)]">Total</span><strong className="tabular-nums">{money(document.total)}</strong></p>
        {summary && (
          <>
            <p className="flex justify-between gap-3"><span className="text-[var(--color-text-secondary)]">Paid</span><strong className="tabular-nums">{money(summary.settled_amount)}</strong></p>
            <p className="flex justify-between gap-3"><span className="text-[var(--color-text-secondary)]">Balance due</span><strong className="tabular-nums text-[var(--color-accent)]">{money(summary.outstanding_balance)}</strong></p>
            <p className="flex justify-between gap-3"><span className="text-[var(--color-text-secondary)]">Payment status</span><strong className="capitalize">{summary.payment_state.replace(/_/g, " ")}</strong></p>
          </>
        )}
      </div>
      {summary && summary.payments.length > 0 && (
        <div>
          <h3 className="mb-2 text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Payment history</h3>
          <ul className="space-y-1.5 text-sm">
            {summary.payments.map((payment, index) => (
              <li key={`${document.document_number}-payment-${index}`} className="sd-inset flex flex-wrap justify-between gap-2 px-3 py-2">
                <span className="font-semibold text-[var(--color-text)]">{money(payment.amount)}</span>
                <span className="text-xs text-[var(--color-text-secondary)]">
                  {payment.reference || payment.operation_reference || "Payment"} · {dateLabel(payment.allocated_at)}
                  {payment.reversal ? " · reversed" : ""}
                </span>
              </li>
            ))}
          </ul>
        </div>
      )}
      {document.terms && <p className="text-xs text-[var(--color-text-secondary)]">{document.terms}</p>}
    </section>
  );
}

export default function CustomerCateringDetailPage() {
  const { reference = "" } = useParams();
  const restaurantName = useRestaurantName();
  const [record, setRecord] = useState<CateringRequestRecord | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [restricted, setRestricted] = useState(false);
  const [reply, setReply] = useState("");
  const [sending, setSending] = useState(false);
  const [acting, setActing] = useState<"" | "approve" | "decline">("");
  const [replyError, setReplyError] = useState("");
  const [notice, setNotice] = useState("");

  // The catering dataset is refreshed by the account's real-time channel, so a
  // staff message or status change reaches this open page without a reload.
  const cateringList = useCustomerDataset<CateringRequestRecord[]>("catering");
  const listUpdatedAt = cateringList.updatedAt;

  const load = useCallback(async (silent = false) => {
    if (!silent) setLoading(true);
    setError("");
    setRestricted(false);
    try {
      const res = await customerApi.get<{ data: CateringRequestRecord }>(`/customer/catering/${encodeURIComponent(reference)}`);
      setRecord(res.data.data);
    } catch (err: unknown) {
      if (verificationGate(err)) { setRestricted(true); return; }
      const status = (err as { response?: { status?: number } })?.response?.status;
      setError(status === 404
        ? "This catering request could not be found on your account."
        : "We could not load this catering request. Please retry.");
    } finally {
      if (!silent) setLoading(false);
    }
  }, [reference]);

  useEffect(() => { void load(); }, [load]);

  useEffect(() => {
    if (listUpdatedAt) void load(true);
  }, [listUpdatedAt]); // eslint-disable-line react-hooks/exhaustive-deps

  async function respond(action: "approve" | "decline") {
    if (!record) return;
    setActing(action);
    setReplyError("");
    setNotice("");
    try {
      const res = await customerApi.post<{ data: CateringRequestRecord }>(
        `/customer/catering/${encodeURIComponent(record.reference)}/${action}`,
      );
      setRecord(res.data.data);
      setNotice(action === "approve"
        ? "Quotation approved. The restaurant will issue your invoice for payment."
        : "Quotation declined. The restaurant has been told.");
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setReplyError(message || "Your decision could not be recorded. Please retry.");
    } finally {
      setActing("");
    }
  }

  async function sendReply(event: React.FormEvent) {
    event.preventDefault();
    if (!record) return;
    const body = reply.trim();
    if (body.length < 2) { setReplyError("Enter your reply before sending."); return; }

    setSending(true);
    setReplyError("");
    setNotice("");
    try {
      const res = await customerApi.post<{ data: CateringRequestRecord }>(
        `/customer/catering/${encodeURIComponent(record.reference)}/clarifications`,
        { message: body },
      );
      setRecord(res.data.data);
      setReply("");
      setNotice("Your reply has been sent to the restaurant.");
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setReplyError(message || "Your reply could not be sent. Please retry.");
    } finally {
      setSending(false);
    }
  }

  const meta = getOrderStatusMeta(record?.status);
  const closed = record ? ["declined", "cancelled", "completed"].includes(record.status) : false;

  return (
    <div>
      <PageHeader
        eyebrow="Catering request"
        title={record?.event_name || record?.event_type || "Catering request"}
        subtitle={record ? `${record.reference} · ${dateLabel(record.event_date)}` : "Loading your catering request…"}
        align="start"
        actions={
          <Link to="/account/catering" className="sd-btn sd-btn--ghost sd-btn--sm">
            <ArrowLeft size={15} aria-hidden="true" /> All requests
          </Link>
        }
      />

      <MotionPage className="sd-container grid max-w-3xl gap-5 py-8 sm:py-10">

      {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading catering details…</p>}

      {!loading && restricted && (
        <div className="sd-panel space-y-2">
          <p className="font-bold text-[var(--color-text)]">Verify your account to see this request</p>
          <p className="text-sm text-[var(--color-text-secondary)]">
            Verify both your email address and telephone number to view your catering request and its financial details.{" "}
            <Link to="/account" className="font-semibold text-[var(--color-accent)]">Go to verification</Link>.
          </p>
        </div>
      )}

      {!loading && !restricted && error && (
        <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">
          <span>{error}</span>
          <Link to="/account/catering" className="sd-btn sd-btn--ghost sd-btn--sm">Back to list</Link>
        </div>
      )}

      {record && (
        <>
          <section className="sd-panel space-y-5">
            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--color-border)] pb-4">
              <div>
                <div className="flex flex-wrap items-center gap-2.5">
                  <h2 className="sd-headline-md font-mono tabular-nums">{record.reference}</h2>
                  <CopyButton value={record.reference} label="Copy" />
                </div>
                <p className="mt-1 text-sm text-[var(--color-text-secondary)]">{record.event_name || record.event_type || "Catering request"}</p>
              </div>
              <span className="sd-chip sd-chip--accent">{meta.label}</span>
            </div>

            {record.next_step && (
              <p className="sd-inset p-3.5 text-sm text-[var(--color-text)]">{record.next_step}</p>
            )}
            {record.decline_reason && (
              <p className="flex items-start gap-2 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3.5 text-sm text-[var(--color-danger)]">
                <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" /> {record.decline_reason}
              </p>
            )}

            <div className="grid gap-3 text-sm sm:grid-cols-2">
              <Field label="Event date">{dateLabel(record.event_date)}</Field>
              <Field label="Guests">{record.guest_count ?? "—"}</Field>
              <Field label="Service time">{record.service_time || "—"}</Field>
              <Field label="Fulfilment">{record.fulfilment_method || "—"}</Field>
              <Field label="Venue">{record.venue_name || record.venue_address || "—"}</Field>
              <Field label="Contact">{record.contact_name}</Field>
              <Field label="Submitted">{dateLabel(record.submitted_at)}</Field>
              <Field label="Last updated">{dateLabel(record.quoted_at || record.submitted_at)}</Field>
            </div>

            {record.additional_info && (
              <p className="sd-inset p-3.5 text-sm text-[var(--color-text)]">{record.additional_info}</p>
            )}

            {record.items.length > 0 && (
              <div>
                <h2 className="sd-eyebrow mb-2">Requested items</h2>
                <ul className="space-y-1.5 text-sm">
                  {record.items.map((item, index) => (
                    <li key={`item-${index}`} className="flex justify-between gap-3">
                      <span className="text-[var(--color-text)]">{item.description} × {item.quantity}</span>
                      <span className="tabular-nums text-[var(--color-text-secondary)]">{money(item.unit_price)}</span>
                    </li>
                  ))}
                </ul>
              </div>
            )}
          </section>

          {record.status === "quotation_issued" && record.quotation?.status === "issued" && (
            <section className="sd-panel space-y-3">
              <h2 className="sd-headline-md">
                Quotation {record.quotation.document_number} awaits your decision
              </h2>
              <p className="text-sm text-[var(--color-text-secondary)]">
                Approving moves your request to payment; the restaurant issues the invoice you pay.
              </p>
              {replyError && <p role="alert" className="text-sm text-[var(--color-danger)]">{replyError}</p>}
              {notice && <p role="status" className="text-sm text-[var(--color-accent)]">{notice}</p>}
              <div className="flex flex-wrap gap-2">
                <button
                  type="button"
                  onClick={() => void respond("approve")}
                  disabled={acting !== ""}
                  className="sd-btn sd-btn--primary disabled:opacity-50"
                >
                  {acting === "approve" ? "Approving…" : "Approve quotation"}
                </button>
                <button
                  type="button"
                  onClick={() => void respond("decline")}
                  disabled={acting !== ""}
                  className="sd-btn sd-btn--secondary disabled:opacity-50"
                >
                  {acting === "decline" ? "Declining…" : "Decline quotation"}
                </button>
              </div>
            </section>
          )}

          {/* Clarification conversation */}
          <section className="sd-panel space-y-4">
            <h2 className="sd-headline-md flex items-center gap-2">
              <MessageSquare size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Clarifications
            </h2>

            {record.clarifications.length === 0 ? (
              <p className="text-sm text-[var(--color-text-secondary)]">
                The restaurant has not asked for clarification on this request.
              </p>
            ) : (
              <ul className="space-y-2.5">
                {record.clarifications.map((message) => {
                  const fromRestaurant = message.author_type !== "customer";
                  return (
                    <li
                      key={message.id}
                      className={`rounded-[var(--radius-md)] p-3.5 text-sm ${fromRestaurant ? "sd-inset" : "ml-6 bg-[color-mix(in_srgb,var(--color-accent)_10%,transparent)]"}`}
                    >
                      <p className="mb-1 text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                        {fromRestaurant ? restaurantName : "You"} · {dateLabel(message.created_at)}
                      </p>
                      <p className="whitespace-pre-line text-[var(--color-text)]">{message.body}</p>
                    </li>
                  );
                })}
              </ul>
            )}

            {closed ? (
              <p className="text-xs text-[var(--color-text-secondary)]">This request is closed and can no longer receive replies.</p>
            ) : (
              <form onSubmit={sendReply} className="space-y-2 border-t border-[var(--color-border)] pt-4">
                <label htmlFor="clarification-reply" className="block text-sm font-semibold text-[var(--color-text)]">
                  Reply to the restaurant
                </label>
                <textarea
                  id="clarification-reply"
                  value={reply}
                  onChange={(event) => setReply(event.target.value)}
                  rows={3}
                  maxLength={3000}
                  placeholder="Add the information the restaurant asked for…"
                  className="sd-textarea w-full"
                />
                {replyError && <p role="alert" className="text-sm text-[var(--color-danger)]">{replyError}</p>}
                {notice && <p role="status" className="text-sm text-[var(--color-accent)]">{notice}</p>}
                <button type="submit" disabled={sending} className="sd-btn sd-btn--primary disabled:opacity-50">
                  <Send size={15} aria-hidden="true" /> {sending ? "Sending…" : "Send reply"}
                </button>
              </form>
            )}
          </section>

          {record.quotation && <DocumentCard title="Quotation" document={record.quotation} />}
          {record.invoice && <DocumentCard title="Invoice" document={record.invoice} />}

          {record.invoice?.invoice_payment && record.invoice.id && (
            <>
              {record.invoice.invoice_payment.fully_paid && (
                <p role="status" className="rounded-[var(--radius-md)] border border-emerald-500/30 bg-emerald-500/10 p-3.5 text-sm font-semibold text-emerald-700 dark:text-emerald-300">
                  This invoice has been settled in full. Thank you for booking with {restaurantName}.
                </p>
              )}
              <InvoicePaymentPanel
                invoiceId={record.invoice.id}
                invoiceNumber={record.invoice.document_number}
                payment={record.invoice.invoice_payment}
                onChanged={() => load(true)}
              />
            </>
          )}

          {record.timeline.length > 0 && (
            <section className="sd-panel space-y-3">
              <h2 className="sd-headline-md">Activity</h2>
              <ol className="space-y-2 text-sm">
                {record.timeline.map((event, index) => (
                  <li key={`timeline-${index}`} className="flex justify-between gap-3 border-b border-[var(--color-border)] pb-2 last:border-0">
                    <span className="text-[var(--color-text)]">{event.label}</span>
                    <span className="text-xs text-[var(--color-text-secondary)]">{dateLabel(event.at)}</span>
                  </li>
                ))}
              </ol>
            </section>
          )}
        </>
      )}
      </MotionPage>
    </div>
  );
}
