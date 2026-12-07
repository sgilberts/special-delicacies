import { useCallback, useEffect, useState } from "react";
import { Link, useParams, useSearchParams } from "react-router-dom";
import { ArrowLeft, CheckCircle2, CreditCard, FileText, LoaderCircle, RefreshCw, ShieldAlert } from "lucide-react";
import customerApi from "@/lib/customerApi";
import CopyButton from "@/components/ui/CopyButton";
import { formatTimestamp } from "@/lib/reservationDetail";
import type { ReservationInvoice, ReservationRecord } from "@/types/reservations";

function statusTone(status: string): string {
  if (["confirmed", "completed"].includes(status)) return "border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300";
  if (["cancelled", "declined", "expired"].includes(status)) return "border-rose-500/30 bg-rose-500/10 text-rose-700 dark:text-rose-300";
  return "border-amber-500/30 bg-amber-500/10 text-amber-700 dark:text-amber-300";
}

/** Repeat the date on the end only when the booking runs into another day. */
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

function actionLabel(action: string | null | undefined): string {
  const labels: Record<string, string> = {
    created: "Invoice created",
    updated: "Draft revised",
    reservation_invoice_prepared: "Invoice prepared",
    issued: "Invoice sent",
    accepted: "Invoice accepted",
    voided: "Invoice voided",
    cancelled: "Invoice cancelled",
    payment_initiated: "Payment initiated",
    payment_verified: "Payment verified",
    payment_allocated: "Payment applied to invoice",
    payment_failed: "Payment failed",
    payment_cancelled: "Payment cancelled",
    invoice_sent: "Invoice sent",
    invoice_accepted: "Invoice accepted",
    invoice_payment_received: "Payment received",
    invoice_paid: "Invoice paid in full",
    confirmed: "Reservation confirmed",
    completed: "Reservation completed",
    deposit_verified: "Deposit verified",
  };
  const key = action ?? "event";
  return labels[key] ?? key.replace(/[._]/g, " ").replace(/\b\w/g, (letter) => letter.toUpperCase());
}

export default function CustomerReservationDetailPage() {
  const { reference } = useParams();
  const [searchParams] = useSearchParams();
  const [record, setRecord] = useState<ReservationRecord | null>(null);
  const [invoice, setInvoice] = useState<ReservationInvoice | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [invoiceLoading, setInvoiceLoading] = useState(true);
  const [invoiceError, setInvoiceError] = useState("");
  const [cancelling, setCancelling] = useState(false);
  const [accepting, setAccepting] = useState(false);
  const [paying, setPaying] = useState(false);
  const [payAmount, setPayAmount] = useState("");
  const [notice, setNotice] = useState("");

  const loadInvoice = useCallback(async () => {
    if (!reference) return;
    setInvoiceLoading(true);
    setInvoiceError("");
    try {
      const response = await customerApi.get<{ data: ReservationInvoice }>(
        `/customer/reservations/${encodeURIComponent(reference)}/invoice`,
      );
      setInvoice(response.data.data);
    } catch (cause) {
      const status = (cause as { response?: { status?: number } })?.response?.status;
      if (status === 404) setInvoice(null);
      else setInvoiceError("The invoice for this reservation could not be loaded.");
    } finally {
      setInvoiceLoading(false);
    }
  }, [reference]);

  const load = useCallback(async () => {
    if (!reference) return;
    setLoading(true);
    setError("");
    try {
      const response = await customerApi.get<{ data: ReservationRecord }>(
        `/customer/reservations/${encodeURIComponent(reference)}`,
      );
      setRecord(response.data.data);
    } catch (cause) {
      const status = (cause as { response?: { status?: number } })?.response?.status;
      setError(
        status === 401
          ? "Your session has expired. Sign in again to view this reservation."
          : "This reservation could not be loaded.",
      );
    } finally {
      setLoading(false);
    }
    await loadInvoice();
  }, [reference, loadInvoice]);

  useEffect(() => {
    void load();
  }, [load]);

  // The gateway returns here with its reference; ask the server to verify it
  // before showing a success. A redirect alone never confirms a payment.
  useEffect(() => {
    const returned = searchParams.get("invoice_reference");
    if (!reference || !returned) return;
    customerApi
      .get(`/customer/reservations/${encodeURIComponent(reference)}/invoice/payment/verify`, {
        params: { reference: returned },
      })
      .then(() => {
        setNotice("Payment status refreshed from the payment provider.");
        void load();
      })
      .catch(() => {
        setInvoiceError("We could not verify the returned payment yet. Use refresh to check again.");
      });
  }, [reference, searchParams, load]);

  const cancelBooking = async () => {
    if (!record) return;
    setError("");
    setCancelling(true);
    try {
      const res = await customerApi.post<{ data: ReservationRecord }>(`/customer/reservations/${encodeURIComponent(record.reference)}/cancel`);
      setRecord(res.data.data);
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(message || "This reservation could not be cancelled online.");
    } finally {
      setCancelling(false);
    }
  };

  const acceptInvoice = async () => {
    if (!reference) return;
    setAccepting(true);
    setInvoiceError("");
    try {
      const response = await customerApi.post<{ data: ReservationInvoice }>(
        `/customer/reservations/${encodeURIComponent(reference)}/invoice/accept`,
      );
      setInvoice(response.data.data);
      setNotice("Invoice accepted. You can now make the confirmation payment.");
    } catch (cause) {
      const message = (cause as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setInvoiceError(message || "The invoice could not be accepted.");
    } finally {
      setAccepting(false);
    }
  };

  const payInvoice = async () => {
    if (!reference || !invoice) return;
    setPaying(true);
    setInvoiceError("");
    try {
      const response = await customerApi.post<{ data: { checkout_url: string } }>(
        `/customer/reservations/${encodeURIComponent(reference)}/invoice/payment`,
        payAmount.trim() ? { amount: payAmount.trim() } : {},
      );
      const checkoutUrl = response.data.data?.checkout_url;
      if (!checkoutUrl) throw new Error("No checkout URL returned");
      window.location.assign(checkoutUrl);
    } catch (cause) {
      const message = (cause as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setInvoiceError(message || "The payment could not be started.");
    } finally {
      setPaying(false);
    }
  };

  const resources = record?.resource_mode === "table"
    ? record.tables.map((table) => table.display_name).filter(Boolean).join(", ")
    : record?.seating_areas?.map((area) => area.name).filter(Boolean).join(", ");

  return (
    <div className="mx-auto max-w-3xl space-y-6 px-4 py-8 md:py-10">
      <Link to="/account/reservations" className="inline-flex items-center gap-2 text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
        <ArrowLeft className="h-4 w-4" /> Back to reservations
      </Link>

      {error && (
        <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-700 dark:text-rose-300">
          <span>{error}</span>
          {!error.includes("session") && (
            <button type="button" onClick={() => void load()} className="rounded-lg border border-rose-500/40 px-3 py-1 text-xs font-bold">
              Retry
            </button>
          )}
        </div>
      )}
      {notice && (
        <p role="status" className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm font-medium text-emerald-700 dark:text-emerald-300">
          {notice}
        </p>
      )}

      {loading ? (
        <p className="flex items-center gap-2 text-sm text-[var(--color-text-secondary)]">
          <LoaderCircle className="h-4 w-4 animate-spin" /> Loading reservation…
        </p>
      ) : !record ? (
        <p className="text-sm text-rose-500">Reservation not found.</p>
      ) : (
        <div className="pub-card space-y-5 p-6 sm:p-7">
          <div className="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--color-border)] pb-4">
            <div className="flex flex-wrap items-center gap-2.5">
              <h1 className="font-display tabular-nums text-2xl font-extrabold text-[var(--color-text)]">{record.reference}</h1>
              <CopyButton value={record.reference} label="Copy Reference" />
            </div>
            <span className={`inline-flex items-center rounded-full border px-3 py-1 text-xs font-bold uppercase ${statusTone(record.status)}`}>
              {record.status_label}
            </span>
          </div>
          <div className="grid gap-3 text-sm sm:grid-cols-2 text-[var(--color-text-secondary)]">
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <strong className="block text-[11px] uppercase tracking-wider">Category</strong>
              <span className="font-bold text-[var(--color-text)]">{record.category.name}</span>
            </div>
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <strong className="block text-[11px] uppercase tracking-wider">{record.resource_mode === "venue" ? "Booking" : "Seating"}</strong>
              <span className="font-bold text-[var(--color-text)]">{record.resource_mode === "venue" ? "Whole venue" : resources || "Allocated by the restaurant"}</span>
            </div>
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <strong className="block text-[11px] uppercase tracking-wider">Party Size</strong>
              <span className="font-bold text-[var(--color-text)]">{record.party_size} guests</span>
            </div>
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <strong className="block text-[11px] uppercase tracking-wider">Date &amp; Time</strong>
              <span className="font-bold text-[var(--color-text)]">{formatRange(record)}</span>
            </div>
          </div>
          <p className="rounded-xl border border-[var(--color-border)] p-3.5 text-sm">
            <strong className="font-bold">Payment:</strong> {record.payment_status_label}
            {record.status === "awaiting_payment" && record.hold_expires_at && (
              <span className="mt-1 block text-xs font-bold text-amber-600 dark:text-amber-400">
                This booking is held until {new Date(record.hold_expires_at).toLocaleString()}.
              </span>
            )}
          </p>
          {record.special_requests && (
            <p className="rounded-xl bg-[var(--color-surface-secondary)] p-3.5 text-sm text-[var(--color-text)]">
              Requests: {record.special_requests}
            </p>
          )}
          {record.can_cancel && (
            <button
              type="button"
              onClick={() => void cancelBooking()}
              disabled={cancelling}
              className="btn-ghost !text-rose-500 !border-rose-500/40"
            >
              {cancelling ? "Cancelling…" : "Cancel Reservation"}
            </button>
          )}
        </div>
      )}

      {record && (
        <section id="invoice" className="pub-card space-y-4 p-6 sm:p-7" aria-labelledby="invoice-heading">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <div className="flex items-center gap-2">
              <FileText className="h-5 w-5 text-[var(--color-accent)]" />
              <h2 id="invoice-heading" className="font-display text-xl font-extrabold text-[var(--color-text)]">
                Reservation invoice
              </h2>
            </div>
            <button
              type="button"
              onClick={() => void loadInvoice()}
              disabled={invoiceLoading}
              className="btn-ghost !min-h-9 !px-3 !text-xs"
            >
              <RefreshCw className={`h-4 w-4 ${invoiceLoading ? "animate-spin" : ""}`} /> Refresh
            </button>
          </div>

          {invoiceError && (
            <p role="alert" className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-700 dark:text-rose-300">
              {invoiceError}
            </p>
          )}

          {invoiceLoading && !invoice ? (
            <p className="text-sm text-[var(--color-text-secondary)]">Loading invoice…</p>
          ) : !invoice ? (
            <p className="rounded-xl border border-dashed border-[var(--color-border)] p-4 text-sm text-[var(--color-text-secondary)]">
              No invoice has been issued for this reservation yet. The restaurant will prepare one after reviewing your booking.
            </p>
          ) : (
            <div className="space-y-4">
              <div className="flex flex-wrap items-start justify-between gap-2 rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-4">
                <div>
                  <p className="font-mono text-sm font-bold text-[var(--color-text)]">{invoice.document_number}</p>
                  <p className="mt-0.5 text-xs text-[var(--color-text-secondary)]">
                    Issued {invoice.issue_date ? new Date(invoice.issue_date).toLocaleDateString() : "—"} ·{" "}
                    {invoice.accepted_at ? `Accepted ${formatTimestamp(invoice.accepted_at)}` : "Not yet accepted"}
                  </p>
                </div>
                <span className={`inline-flex items-center rounded-full border px-3 py-1 text-xs font-bold uppercase ${invoice.payment_state === "fully_paid" ? "border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300" : "border-amber-500/30 bg-amber-500/10 text-amber-700 dark:text-amber-300"}`}>
                  {invoiceStateLabel(invoice.payment_state)}
                </span>
              </div>

              {invoice.non_refundable_notice && (
                <div className="flex gap-2 rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-800 dark:text-amber-300">
                  <ShieldAlert className="mt-0.5 h-4 w-4 shrink-0" />
                  <p>{invoice.non_refundable_notice}</p>
                </div>
              )}

              <div className="divide-y divide-[var(--color-border)] rounded-xl border border-[var(--color-border)]">
                {invoice.lines.map((line) => (
                  <div key={line.id} className="flex justify-between gap-3 p-3 text-sm">
                    <span className="text-[var(--color-text)]">
                      {line.description}
                      <span className="block text-xs text-[var(--color-text-secondary)]">
                        {line.quantity} {line.unit_of_measure} × {invoice.currency} {line.unit_price}
                      </span>
                    </span>
                    <span className="font-semibold tabular-nums text-[var(--color-text)]">
                      {invoice.currency} {line.line_total}
                    </span>
                  </div>
                ))}
              </div>

              <dl className="grid gap-2 text-sm sm:grid-cols-2">
                <div className="rounded-xl border border-[var(--color-border)] p-3">
                  <dt className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Invoice total</dt>
                  <dd className="font-extrabold tabular-nums text-[var(--color-text)]">{invoice.currency} {invoice.total}</dd>
                </div>
                <div className="rounded-xl border border-[var(--color-border)] p-3">
                  <dt className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Minimum confirmation payment</dt>
                  <dd className="font-extrabold tabular-nums text-[var(--color-text)]">
                    {invoice.minimum_payment_percentage}% · {invoice.currency} {invoice.minimum_payment_amount}
                  </dd>
                </div>
                <div className="rounded-xl border border-[var(--color-border)] p-3">
                  <dt className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Amount paid</dt>
                  <dd className="font-extrabold tabular-nums text-[var(--color-text)]">{invoice.currency} {invoice.paid_amount}</dd>
                </div>
                <div className="rounded-xl border border-[var(--color-border)] p-3">
                  <dt className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Outstanding balance</dt>
                  <dd className="font-extrabold tabular-nums text-[var(--color-text)]">{invoice.currency} {invoice.outstanding_amount}</dd>
                </div>
              </dl>

              {invoice.terms && (
                <p className="rounded-xl bg-[var(--color-surface-secondary)] p-3 text-sm text-[var(--color-text)]">
                  <strong className="font-bold">Terms:</strong> {invoice.terms}
                </p>
              )}

              <div className="flex flex-wrap gap-2">
                {invoice.can_accept && (
                  <button type="button" onClick={() => void acceptInvoice()} disabled={accepting} className="btn-accent">
                    {accepting ? <LoaderCircle className="h-4 w-4 animate-spin" /> : <CheckCircle2 className="h-4 w-4" />}
                    {accepting ? "Accepting…" : "Accept Invoice"}
                  </button>
                )}
                {invoice.can_pay && (
                  <div className="flex w-full flex-wrap items-end gap-2 rounded-xl border border-[var(--color-border)] p-3">
                    <label className="min-w-[180px] flex-1 text-xs font-bold text-[var(--color-text-secondary)]">
                      Payment amount ({invoice.currency})
                      <input
                        type="number"
                        min="0.01"
                        step="0.01"
                        value={payAmount}
                        onChange={(event) => setPayAmount(event.target.value)}
                        placeholder={`Minimum ${invoice.minimum_payment_outstanding}`}
                        className="pub-input mt-1 w-full"
                      />
                    </label>
                    <button type="button" onClick={() => void payInvoice()} disabled={paying} className="btn-accent">
                      {paying ? <LoaderCircle className="h-4 w-4 animate-spin" /> : <CreditCard className="h-4 w-4" />}
                      {paying ? "Starting…" : "Make Payment"}
                    </button>
                    <button
                      type="button"
                      onClick={() => setPayAmount(invoice.outstanding_amount)}
                      className="btn-ghost !min-h-10 !px-3 !text-xs"
                    >
                      Pay full balance
                    </button>
                  </div>
                )}
              </div>

              {invoice.payments.length > 0 && (
                <div className="space-y-2">
                  <h3 className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Payments</h3>
                  <ul className="space-y-2">
                    {invoice.payments.map((payment) => (
                      <li key={payment.transaction_reference} className="rounded-xl border border-[var(--color-border)] p-3 text-sm">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                          <span className="font-mono text-xs font-bold text-[var(--color-text)]">{payment.transaction_reference}</span>
                          <span className="text-xs font-bold capitalize text-[var(--color-text-secondary)]">{payment.status}</span>
                        </div>
                        <p className="mt-1 font-semibold tabular-nums text-[var(--color-text)]">
                          {payment.currency} {payment.amount}
                        </p>
                        <p className="text-[11px] text-[var(--color-text-secondary)]">
                          {payment.verified_at ? `Verified ${formatTimestamp(payment.verified_at)}` : `Created ${formatTimestamp(payment.created_at)}`}
                        </p>
                      </li>
                    ))}
                  </ul>
                </div>
              )}

              {invoice.history.length > 0 && (
                <div className="space-y-2">
                  <h3 className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Invoice history</h3>
                  <ol className="space-y-2">
                    {invoice.history.map((entry, index) => (
                      <li key={`${entry.event}-${entry.timestamp ?? "unknown"}-${index}`} className="rounded-xl border border-[var(--color-border)] p-3 text-sm">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                          <span className="font-bold text-[var(--color-text)]">{actionLabel(entry.event)}</span>
                          <span className="text-[11px] text-[var(--color-text-secondary)]">{formatTimestamp(entry.timestamp)}</span>
                        </div>
                        <p className="text-[11px] font-semibold text-[var(--color-text-secondary)]">
                          {entry.actor.type === "staff" ? entry.actor.name || "Staff" : entry.actor.type === "customer" ? entry.actor.name || "Customer" : "System"}
                        </p>
                        {entry.notes && <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{entry.notes}</p>}
                      </li>
                    ))}
                  </ol>
                </div>
              )}
            </div>
          )}
        </section>
      )}
    </div>
  );
}
