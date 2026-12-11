import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { Link, useParams, useSearchParams } from "react-router-dom";
import { ArrowLeft, Printer } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { useCustomerAccount } from "@/app/providers/useCustomerAccount";
import { useCustomerDataset } from "@/app/providers/useCustomerDataset";
import { useCustomerFinancialRealtime, useCustomerId } from "@/hooks/useCustomerFinancialRealtime";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { assetUrl } from "@/lib/assetUrl";
import PageHeader from "@/components/public/PageHeader";
import { MotionPage } from "@/components/ui/MotionPrimitives";
import InvoicePaymentPanel, { type InvoicePayment } from "@/components/customer/InvoicePaymentPanel";

type Line = { id: number; description: string; detail: string | null; unit_of_measure: string; quantity: string; unit_price: string; discount_amount: string; line_subtotal: string; tax_amount: string; line_total: string };
type Document = { id: number; document_number: string; document_type: "quotation" | "invoice"; status: string; issue_date: string | null; expiry_date: string | null; currency: string; subtotal: string; discount_amount: string; tax_amount: string; total: string; discount_description: string | null; notes: string | null; terms: string | null; void_reason: string | null; customer: { name: string; email: string | null; phone: string } | null; organisation: { name: string; reference: string } | null; lines: Line[]; payment_summary?: { invoice_total: string; allocated_amount: string; outstanding_balance: string; payment_state: "unpaid" | "partially_paid" | "fully_paid"; payments: { amount: string; currency: string; transaction_reference: string | null; allocated_at: string; reversal: { reason: string; reversed_at: string } | null }[] }; invoice_payment?: InvoicePayment };
type History = { action: string; from_status: string | null; to_status: string | null; created_at: string; actor: { type: string; name: string | null } };
type ScheduleRow = { id: number; kind: string; due_date: string | null; percentage: string | null; amount: string; paid_amount: string; outstanding_amount: string; status: string };
type Schedule = { currency: string; total: string; scheduled_total: string; settled_amount: string; outstanding_balance: string; schedules: ScheduleRow[] };

export default function CustomerDocumentDetailPage() {
  const { content } = useRestaurantContent();
  const { documentType = "quotation", documentId = "" } = useParams();
  const [searchParams, setSearchParams] = useSearchParams();
  const isQuotation = documentType === "quotation";
  const resource = isQuotation ? "quotations" : "invoices";
  const account = useCustomerAccount();
  // The loader writes the refreshed detail back into the list cache. Reading
  // the account snapshot through a ref (and using the stable setter) keeps the
  // callback identity stable, so that cache write cannot retrigger the effect
  // that called it and refetch the document in a loop.
  const accountRef = useRef(account);
  accountRef.current = account;
  const setDataset = account.setDataset;
  const listState = useCustomerDataset<Document[]>(resource);
  const cachedDocument = useMemo(
    () => listState.data?.find((row) => String(row.id) === String(documentId)),
    [listState.data, documentId],
  );
  const [liveDocument, setLiveDocument] = useState<Document | null>(null);
  const [liveAt, setLiveAt] = useState(0);
  const [history, setHistory] = useState<History[]>([]);
  const [schedule, setSchedule] = useState<Schedule | null>(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  // The cached list record renders the invoice immediately; the authoritative
  // detail (which carries payment state) then replaces it in the background.
  // A newer cached record from a real-time refresh wins over an older detail.
  const document = useMemo<Document | null>(() => {
    if (cachedDocument && listState.updatedAt > liveAt) return cachedDocument;
    return liveDocument ?? cachedDocument ?? null;
  }, [cachedDocument, listState.updatedAt, liveAt, liveDocument]);

  const load = useCallback(async () => {
    try {
      const [docResponse, historyResponse] = await Promise.all([
        customerApi.get<{ data: Document }>(`/customer/${resource}/${documentId}`),
        customerApi.get<{ data: History[] }>(`/customer/${resource}/${documentId}/history`),
      ]);
      const detail = docResponse.data.data;
      setLiveDocument(detail);
      setLiveAt(Date.now());
      setHistory(historyResponse.data.data);
      // Keep the list cache in step so returning to the list is instant.
      const list = accountRef.current.datasets[resource].data as Document[] | undefined;
      if (list) {
        setDataset(resource, list.map((row) => (row.id === detail.id ? detail : row)));
      }
      if (!isQuotation) {
        const scheduleResponse = await customerApi.get<{ data: Schedule }>(`/customer/invoices/${documentId}/payment-schedule`).catch(() => null);
        setSchedule(scheduleResponse?.data.data ?? null);
      } else setSchedule(null);
    } catch { setError("This document is unavailable for your account."); }
  }, [documentId, isQuotation, resource, setDataset]);

  useEffect(() => { void load(); }, [load]);

  // A payment or credit application committed elsewhere re-reads only this
  // document (and its own schedule) and patches the open screen in place: the
  // customer stays where they are, with nothing reloaded or remounted.
  const customerId = useCustomerId();
  useCustomerFinancialRealtime(customerId, {
    onDocument: (event) => {
      if (event.document_id !== Number(documentId)) return;
      void load();
    },
  });

  // Returning from the hosted gateway: the backend verifies the charge before
  // anything shows as paid. A redirect parameter alone never settles an invoice.
  useEffect(() => {
    const reference = searchParams.get("invoice_reference");
    if (isQuotation || !reference) return;
    let cancelled = false;
    void (async () => {
      try {
        await customerApi.get(`/customer/invoices/${documentId}/payment/verify`, { params: { reference } });
      } catch {
        // The refreshed invoice state is the single source of the outcome.
      } finally {
        if (!cancelled) {
          const next = new URLSearchParams(searchParams);
          next.delete("invoice_reference");
          setSearchParams(next, { replace: true });
          await load();
        }
      }
    })();
    return () => { cancelled = true; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [documentId, isQuotation]);

  // Efficient fallback while a cash request awaits staff confirmation: re-read
  // the invoice every 20s. Nothing polls when no cash request is pending.
  const pendingCashCount = document?.invoice_payment?.pending_cash.length ?? 0;
  useEffect(() => {
    if (isQuotation || pendingCashCount === 0) return;
    const timer = window.setInterval(() => { void load(); }, 20_000);
    return () => window.clearInterval(timer);
  }, [isQuotation, pendingCashCount, load]);

  async function respond(action: "accept" | "decline") {
    setBusy(true); setError("");
    try { await customerApi.post(`/customer/quotations/${documentId}/${action}`); await load(); }
    catch (exception: unknown) { const message = (exception as { response?: { data?: { message?: string } } }).response?.data?.message; setError(message || "We could not update this quotation."); }
    finally { setBusy(false); }
  }

  if (!document) {
    return (
      <div className="sd-container py-8 sm:py-10">
        <Link to="/account/documents" className="sd-btn sd-btn--ghost sd-btn--sm">
          <ArrowLeft size={15} aria-hidden="true" /> Documents
        </Link>
        {error && <p role="alert" className="mt-4 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error}</p>}
      </div>
    );
  }

  return (
    <div>
      <style>{`@media print { body { background: #fff !important; color: #111 !important; } .commercial-document-print, .commercial-document-print * { color: #111 !important; background-color: #fff !important; border-color: #ddd !important; box-shadow: none !important; } }`}</style>

      <div className="print:hidden">
        <PageHeader
          eyebrow={isQuotation ? "Quotation" : "Invoice"}
          title={document.document_number}
          subtitle={`${isQuotation ? "Quotation" : "Invoice"} issued to ${document.organisation?.name || document.customer?.name || "your account"}.`}
          align="start"
          actions={
            <>
              <span className="sd-chip sd-chip--accent self-center px-3 py-1.5 capitalize">{document.status}</span>
              <button onClick={() => window.print()} className="sd-btn sd-btn--secondary sd-btn--sm">
                <Printer size={15} aria-hidden="true" /> Print / Save PDF
              </button>
              <Link to="/account/documents" className="sd-btn sd-btn--ghost sd-btn--sm">
                <ArrowLeft size={15} aria-hidden="true" /> Documents
              </Link>
            </>
          }
        />
      </div>

      <MotionPage className="sd-container grid max-w-4xl gap-5 py-8 sm:py-10">
        {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error}</p>}

        <section className="commercial-document-print sd-card p-5 text-[var(--color-text)] sm:p-6">
          <div className="mb-5 flex flex-wrap items-start justify-between gap-4 border-b border-[var(--color-border)] pb-4">
            <div className="flex items-center gap-3">
              {content.restaurant_logo && <img src={assetUrl(content.restaurant_logo) || undefined} alt="" className="h-12 w-12 rounded-lg object-contain" />}
              <div>
                <p className="sd-headline-sm">{content.restaurant_name}</p>
                <p className="sd-body text-[var(--color-text-secondary)]">{content.restaurant_address}</p>
              </div>
            </div>
            <div className="text-sm text-[var(--color-text-secondary)]">
              <p>{content.restaurant_phone}</p>
              <p>{content.restaurant_email}</p>
            </div>
            <div className="hidden print:block">
              <p className="text-xs font-bold uppercase">{isQuotation ? "Quotation" : "Invoice"}</p>
              <p className="font-bold">{document.document_number}</p>
            </div>
          </div>

          <div className="grid gap-4 sm:grid-cols-2">
            <div>
              <p className="sd-eyebrow">Prepared for</p>
              <p className="mt-1 font-semibold">{document.organisation?.name || document.customer?.name}</p>
              {document.organisation && <p className="text-sm text-[var(--color-text-secondary)]">{document.organisation.reference}</p>}
              {document.customer?.email && <p className="text-sm text-[var(--color-text-secondary)]">{document.customer.email}</p>}
            </div>
            <div className="sm:text-right">
              <p className="text-sm text-[var(--color-text-secondary)]">Issue date: {document.issue_date || "—"}</p>
              {isQuotation && <p className="text-sm text-[var(--color-text-secondary)]">Expiry date: {document.expiry_date || "No expiry date"}</p>}
            </div>
          </div>

          <div className="sd-table-wrap mt-5">
            <table className="sd-table">
              <thead>
                <tr>
                  <th>Description</th>
                  <th>Qty</th>
                  <th>Unit price</th>
                  <th>Discount</th>
                  <th className="text-right">Line total</th>
                </tr>
              </thead>
              <tbody>
                {document.lines.map(line => (
                  <tr key={line.id}>
                    <td data-card-title={line.description}>
                      <p className="font-semibold">{line.description}</p>
                      {line.detail && <p className="text-xs text-[var(--color-text-secondary)]">{line.detail}</p>}
                    </td>
                    <td data-label="Qty">{line.quantity} {line.unit_of_measure}</td>
                    <td data-label="Unit price">{document.currency} {line.unit_price}</td>
                    <td data-label="Discount">{document.currency} {line.discount_amount}</td>
                    <td data-label="Line total" className="font-semibold sm:text-right">{document.currency} {line.line_total}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          <div className="ml-auto mt-5 max-w-xs space-y-2 text-sm">
            <div className="flex justify-between"><span>Subtotal</span><span>{document.currency} {document.subtotal}</span></div>
            {Number(document.discount_amount) > 0 && <div className="flex justify-between"><span>Discount</span><span>− {document.currency} {document.discount_amount}</span></div>}
            {Number(document.tax_amount) > 0 && <div className="flex justify-between"><span>Tax</span><span>{document.currency} {document.tax_amount}</span></div>}
            <div className="flex justify-between border-t border-[var(--color-border)] pt-2 text-base font-bold"><span>Total</span><span>{document.currency} {document.total}</span></div>
          </div>

          {document.notes && (
            <div className="mt-5">
              <h2 className="sd-headline-sm">Notes</h2>
              <p className="sd-body mt-1 whitespace-pre-wrap text-[var(--color-text-secondary)]">{document.notes}</p>
            </div>
          )}
          {document.terms && (
            <div className="mt-4">
              <h2 className="sd-headline-sm">Terms</h2>
              <p className="sd-body mt-1 whitespace-pre-wrap text-[var(--color-text-secondary)]">{document.terms}</p>
            </div>
          )}
          {document.void_reason && <p className="mt-4 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm">Void reason: {document.void_reason}</p>}

          {isQuotation && document.status === "issued" && (
            <div className="mt-6 flex flex-wrap gap-3 border-t border-[var(--color-border)] pt-4">
              <button disabled={busy} onClick={() => void respond("accept")} className="sd-btn sd-btn--primary">Accept quotation</button>
              <button disabled={busy} onClick={() => void respond("decline")} className="sd-btn sd-btn--secondary">Decline</button>
            </div>
          )}
        </section>

        {document.document_type === "invoice" && document.payment_summary && (
          <section className="sd-panel text-[var(--color-text)]">
            <div className="flex flex-wrap items-center justify-between gap-3">
              <div>
                <h2 className="sd-headline-md">Payments</h2>
                <p className="sd-body text-[var(--color-text-secondary)]">Payments allocated to this invoice.</p>
              </div>
              <span className="sd-chip capitalize">{document.payment_summary.payment_state.replaceAll("_", " ")}</span>
            </div>
            <div className="mt-4 grid gap-3 sm:grid-cols-3">
              {[["Invoice amount", document.payment_summary.invoice_total], ["Allocated", document.payment_summary.allocated_amount], ["Balance", document.payment_summary.outstanding_balance]].map(([label, amount]) => (
                <div key={label} className="sd-inset p-3">
                  <p className="text-xs text-[var(--color-text-secondary)]">{label}</p>
                  <p className="mt-1 font-bold">{document.currency} {amount}</p>
                </div>
              ))}
            </div>
            {document.payment_summary.payments.length > 0 && (
              <div className="mt-3 divide-y divide-[var(--color-border)]">
                {document.payment_summary.payments.map((payment, index) => (
                  <div key={`${payment.transaction_reference}-${payment.allocated_at}-${index}`} className="flex flex-wrap items-center justify-between gap-2 py-3">
                    <div>
                      <p className="text-sm font-semibold">
                        {payment.transaction_reference || "Payment"}
                        {payment.reversal && <span className="ml-2 text-xs text-[var(--color-text-secondary)]">Reversed</span>}
                      </p>
                      <p className="text-xs text-[var(--color-text-secondary)]">
                        Allocated {new Date(payment.allocated_at).toLocaleString()}{payment.reversal ? ` · ${payment.reversal.reason}` : ""}
                      </p>
                    </div>
                    <p className="font-bold">{payment.currency} {payment.amount}</p>
                  </div>
                ))}
              </div>
            )}
          </section>
        )}

        {document.document_type === "invoice" && schedule && schedule.schedules.length > 0 && (
          <section className="sd-panel text-[var(--color-text)]">
            <div className="flex flex-wrap items-center justify-between gap-3">
              <div>
                <h2 className="sd-headline-md">Payment schedule</h2>
                <p className="sd-body text-[var(--color-text-secondary)]">Planned instalments for this invoice. An instalment shows as paid only when a real payment has been allocated.</p>
              </div>
              <span className="sd-chip">{schedule.currency} {schedule.outstanding_balance} outstanding</span>
            </div>
            <div className="mt-4 grid gap-3 sm:grid-cols-3">
              {[["Scheduled", schedule.scheduled_total], ["Settled", schedule.settled_amount], ["Outstanding", schedule.outstanding_balance]].map(([label, amount]) => (
                <div key={label} className="sd-inset p-3">
                  <p className="text-xs text-[var(--color-text-secondary)]">{label}</p>
                  <p className="mt-1 font-bold">{schedule.currency} {amount}</p>
                </div>
              ))}
            </div>
            <div className="mt-3 divide-y divide-[var(--color-border)]">
              {schedule.schedules.map(row => (
                <div key={row.id} className="flex flex-wrap items-center justify-between gap-2 py-3">
                  <div>
                    <p className="text-sm font-semibold capitalize">{row.kind}{row.percentage ? ` · ${Number(row.percentage)}%` : ""}</p>
                    <p className="text-xs text-[var(--color-text-secondary)]">{row.due_date ? `Due ${row.due_date}` : "No due date"}</p>
                  </div>
                  <div className="text-right">
                    <p className="font-bold">{schedule.currency} {row.amount}</p>
                    <p className="text-xs capitalize text-[var(--color-text-secondary)]">
                      {row.status.replaceAll("_", " ")}{Number(row.outstanding_amount) > 0 ? ` · ${schedule.currency} ${row.outstanding_amount} left` : ""}
                    </p>
                  </div>
                </div>
              ))}
            </div>
          </section>
        )}

        {document.document_type === "invoice" && document.invoice_payment && (
          <InvoicePaymentPanel
            invoiceId={document.id}
            invoiceNumber={document.document_number}
            payment={document.invoice_payment}
            onChanged={load}
          />
        )}

        <section className="sd-panel text-[var(--color-text)]">
          <h2 className="sd-eyebrow">Document history</h2>
          <ol className="mt-3 grid gap-3">
            {history.map((event, index) => (
              <li key={`${event.action}-${index}`} className="border-l-2 border-[var(--color-accent)] pl-3">
                <p className="text-sm font-semibold capitalize">{event.action.replaceAll("_", " ")}{event.to_status && ` · ${event.to_status}`}</p>
                <p className="text-xs text-[var(--color-text-secondary)]">{event.actor.name || "System"} · {new Date(event.created_at).toLocaleString()}</p>
              </li>
            ))}
          </ol>
        </section>
      </MotionPage>
    </div>
  );
}
