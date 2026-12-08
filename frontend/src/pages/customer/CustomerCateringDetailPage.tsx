import { useCallback, useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { AlertCircle, ArrowLeft, MessageSquare, Send } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { useCustomerDataset } from "@/app/providers/useCustomerDataset";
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
    <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
      <strong className="block text-[11px] uppercase tracking-wider text-[var(--color-text-secondary)]">{label}</strong>
      <span className="font-bold text-[var(--color-text)]">{children}</span>
    </div>
  );
}

function DocumentCard({ title, document }: { title: string; document: CateringDocument }) {
  const summary = document.payment_summary;
  return (
    <section className="pub-card space-y-4 p-5">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="font-display text-lg font-extrabold text-[var(--color-text)]">
          {title} · {document.document_number}
        </h2>
        <span className="rounded-full border border-[var(--color-border)] px-3 py-1 text-xs font-bold uppercase text-[var(--color-text-secondary)]">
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
              <li key={`${document.document_number}-payment-${index}`} className="flex flex-wrap justify-between gap-2 rounded-lg bg-[var(--color-surface-secondary)] px-3 py-2">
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
    <div className="mx-auto max-w-3xl space-y-6 px-4 py-8 md:py-10">
      <Link to="/account/catering" className="inline-flex items-center gap-2 text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
        <ArrowLeft className="h-4 w-4" /> Back to catering
      </Link>

      {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading catering details…</p>}

      {!loading && restricted && (
        <div className="pub-card space-y-2 p-6">
          <p className="font-bold text-[var(--color-text)]">Verify your account to see this request</p>
          <p className="text-sm text-[var(--color-text-secondary)]">
            Verify both your email address and telephone number to view your catering request and its financial details.{" "}
            <Link to="/account" className="font-semibold text-[var(--color-accent)]">Go to verification</Link>.
          </p>
        </div>
      )}

      {!loading && !restricted && error && (
        <div role="alert" className="pub-card flex flex-wrap items-center justify-between gap-3 p-5 text-sm text-[var(--color-danger)]">
          <span>{error}</span>
          <Link to="/account/catering" className="rounded-lg border border-[var(--color-danger)]/40 px-3 py-1 text-xs font-bold no-underline">Back to list</Link>
        </div>
      )}

      {record && (
        <>
          <div className="pub-card space-y-5 p-6 sm:p-7">
            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--color-border)] pb-4">
              <div>
                <h1 className="font-display tabular-nums text-2xl font-extrabold text-[var(--color-text)]">{record.reference}</h1>
                <p className="mt-1 text-sm text-[var(--color-text-secondary)]">{record.event_name || record.event_type || "Catering request"}</p>
              </div>
              <span className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-bold uppercase ${meta.badgeClass}`}>
                <span className="h-1.5 w-1.5 rounded-full" style={{ background: meta.dotColor }} />
                {meta.label}
              </span>
            </div>

            {record.next_step && (
              <p className="rounded-xl bg-[var(--color-surface-secondary)] p-3.5 text-sm text-[var(--color-text)]">{record.next_step}</p>
            )}
            {record.decline_reason && (
              <p className="flex items-start gap-2 rounded-xl bg-[var(--color-danger)]/10 p-3.5 text-sm text-[var(--color-danger)]">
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
              <p className="rounded-xl bg-[var(--color-surface-secondary)] p-3.5 text-sm text-[var(--color-text)]">{record.additional_info}</p>
            )}

            {record.items.length > 0 && (
              <div>
                <h2 className="mb-2 text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Requested items</h2>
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
          </div>

          {record.status === "quotation_issued" && record.quotation?.status === "issued" && (
            <section className="pub-card space-y-3 p-5">
              <h2 className="font-display text-lg font-extrabold text-[var(--color-text)]">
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
                  className="btn-accent disabled:opacity-50"
                >
                  {acting === "approve" ? "Approving…" : "Approve quotation"}
                </button>
                <button
                  type="button"
                  onClick={() => void respond("decline")}
                  disabled={acting !== ""}
                  className="btn-ghost !min-h-11 disabled:opacity-50"
                >
                  {acting === "decline" ? "Declining…" : "Decline quotation"}
                </button>
              </div>
            </section>
          )}

          {/* Clarification conversation */}
          <section className="pub-card space-y-4 p-5">
            <h2 className="flex items-center gap-2 font-display text-lg font-extrabold text-[var(--color-text)]">
              <MessageSquare className="h-4 w-4" /> Clarifications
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
                      className={`rounded-xl p-3.5 text-sm ${fromRestaurant ? "bg-[var(--color-surface-secondary)]" : "ml-6 bg-[var(--accent-bg)]"}`}
                    >
                      <p className="mb-1 text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                        {fromRestaurant ? "Special Delicacies" : "You"} · {dateLabel(message.created_at)}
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
                  className="w-full rounded-xl border bg-[var(--color-surface)] p-3 text-sm text-[var(--color-text)]"
                  style={{ borderColor: "var(--color-border)" }}
                />
                {replyError && <p role="alert" className="text-sm text-[var(--color-danger)]">{replyError}</p>}
                {notice && <p role="status" className="text-sm text-[var(--color-accent)]">{notice}</p>}
                <button type="submit" disabled={sending} className="btn-accent inline-flex no-underline disabled:opacity-50">
                  <Send className="h-4 w-4" /> {sending ? "Sending…" : "Send reply"}
                </button>
              </form>
            )}
          </section>

          {record.quotation && <DocumentCard title="Quotation" document={record.quotation} />}
          {record.invoice && <DocumentCard title="Invoice" document={record.invoice} />}

          {record.invoice?.invoice_payment && record.invoice.id && (
            <InvoicePaymentPanel
              invoiceId={record.invoice.id}
              invoiceNumber={record.invoice.document_number}
              payment={record.invoice.invoice_payment}
              onChanged={() => load(true)}
            />
          )}

          {record.timeline.length > 0 && (
            <section className="pub-card space-y-3 p-5">
              <h2 className="font-display text-lg font-extrabold text-[var(--color-text)]">Activity</h2>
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
    </div>
  );
}
