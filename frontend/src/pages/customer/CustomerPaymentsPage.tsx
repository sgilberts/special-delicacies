import { useCallback, useState } from "react";
import { Link } from "react-router-dom";
import { AnimatePresence, motion, useReducedMotion } from "framer-motion";
import { ArrowLeft, Printer, Search, X } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { useCustomerDataset } from "@/app/providers/useCustomerDataset";
import PageHeader from "@/components/public/PageHeader";
import { MotionPage, SD_EASE_OUT } from "@/components/ui/MotionPrimitives";

type PaymentDocument = { commercial_document_id: number; document_number: string | null; document_status?: string | null; allocated_amount: string; document_total?: string | null; document_outstanding?: string | null; allocated_at?: string | null };
type Payment = {
  id: number; receipt_reference: string; transaction_reference: string; payment_date: string | null;
  amount: string; currency: string; provider: string | null; payment_method: string | null; status: string;
  allocated_amount: string; credit_amount: string; unallocated_amount: string;
  payer: { type: string; name: string | null }; documents: PaymentDocument[];
};

export default function CustomerPaymentsPage() {
  const reduce = useReducedMotion();
  // The verified payment history is preloaded at sign-in. A search narrows it
  // on the server and is shown instead of the cached list until it is cleared.
  const cached = useCustomerDataset<Payment[]>("payments");
  const refreshPayments = cached.refresh;
  const [searchResults, setSearchResults] = useState<Payment[] | null>(null);
  const [search, setSearch] = useState("");
  const [receipt, setReceipt] = useState<Payment | null>(null);
  const [busy, setBusy] = useState(false);
  const [searchError, setSearchError] = useState("");
  const payments = searchResults ?? cached.data ?? [];
  const loading = cached.status === "loading" && cached.data === undefined && searchResults === null;
  const restricted = cached.restricted;
  const error = searchError || cached.error;

  const load = useCallback(async (term: string) => {
    setSearchError("");
    if (!term.trim()) {
      setSearchResults(null);
      await refreshPayments();
      return;
    }
    setBusy(true);
    try {
      const response = await customerApi.get<{ data: Payment[] }>(`/customer/payments?search=${encodeURIComponent(term.trim())}`);
      setSearchResults(response.data.data || []);
    } catch {
      setSearchError("We could not load your payments. Check your connection and retry.");
    } finally {
      setBusy(false);
    }
  }, [refreshPayments]);

  async function openReceipt(payment: Payment) {
    setBusy(true); setSearchError("");
    try {
      const response = await customerApi.get<{ data: Payment }>(`/customer/payments/${payment.id}/receipt`);
      setReceipt(response.data.data);
      window.scrollTo({ top: 0, behavior: "smooth" });
    } catch {
      setSearchError("We could not load that receipt.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <div>
      <style>{`@media print { body { background: #fff !important; color: #111 !important; } .payment-receipt-print, .payment-receipt-print * { color: #111 !important; background-color: #fff !important; border-color: #ddd !important; box-shadow: none !important; } }`}</style>

      <div className="print:hidden">
        <PageHeader
          eyebrow="Your account"
          title="Payments & receipts"
          subtitle="Every verified payment on your account and the invoices it settled. A receipt is only listed once the payment has been confirmed by the payment provider."
          align="start"
          actions={
            <Link to="/account" className="sd-btn sd-btn--ghost sd-btn--sm">
              <ArrowLeft size={15} aria-hidden="true" /> Back to account
            </Link>
          }
        />
      </div>

      <MotionPage className="sd-container grid gap-5 py-8 sm:py-10">
        {restricted && (
          <p role="status" className="sd-inset p-4 text-sm text-[var(--color-text-secondary)] print:hidden">
            Verify both your email address and telephone number to view payment history.{" "}
            <Link to="/account" className="font-semibold text-[var(--color-accent)]">Go to verification</Link>.
          </p>
        )}
        {error && (
          <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)] print:hidden">
            <span>{error}</span>
            <button type="button" onClick={() => void load(search)} className="sd-btn sd-btn--ghost sd-btn--sm">Retry</button>
          </div>
        )}

        <form onSubmit={event => { event.preventDefault(); void load(search); }} className="flex flex-wrap gap-2 print:hidden">
          <div className="relative min-w-0 flex-1">
            <Search size={16} className="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]" aria-hidden="true" />
            <input
              aria-label="Search payments"
              value={search}
              onChange={event => setSearch(event.target.value)}
              placeholder="Search by payment reference"
              className="sd-input sd-input--icon"
            />
          </div>
          <button disabled={busy} className="sd-btn sd-btn--primary">Search</button>
        </form>

        {loading ? (
          <p className="sd-panel text-sm text-[var(--color-text-secondary)] print:hidden">Loading payment history…</p>
        ) : restricted || error ? null : payments.length === 0 ? (
          <p className="sd-panel text-sm text-[var(--color-text-secondary)] print:hidden">No verified payments are available yet.</p>
        ) : (
          <ul className="grid gap-3 print:hidden">
            {payments.map(payment => (
              <li key={payment.id}>
                <button
                  disabled={busy}
                  onClick={() => void openReceipt(payment)}
                  aria-pressed={receipt?.id === payment.id}
                  className={`sd-card grid w-full gap-2 p-4 text-left text-[var(--color-text)] transition-colors disabled:opacity-60 sm:p-5 ${
                    receipt?.id === payment.id ? "border-[var(--color-accent)]" : "hover:border-[var(--color-accent)]"
                  }`}
                >
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="min-w-0">
                      <p className="sd-headline-sm">{payment.receipt_reference}</p>
                      <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                        {payment.payment_date ? new Date(payment.payment_date).toLocaleString() : "—"} · {payment.provider ?? "payment"} {payment.payment_method ? `· ${payment.payment_method}` : ""}
                      </p>
                    </div>
                    <div className="text-right">
                      <p className="sd-label-lg font-bold">{payment.currency} {payment.amount}</p>
                      <p className="text-xs capitalize text-[var(--color-text-secondary)]">{payment.status} · {payment.documents.length} invoice{payment.documents.length === 1 ? "" : "s"}</p>
                    </div>
                  </div>
                  {payment.documents.length > 0 && (
                    <p className="text-xs text-[var(--color-text-secondary)]">
                      Settled: {payment.documents.map(document => `${document.document_number ?? "invoice"} (${payment.currency} ${document.allocated_amount})`).join(", ")}
                    </p>
                  )}
                </button>
              </li>
            ))}
          </ul>
        )}

        <AnimatePresence>
          {receipt && (
            <motion.section
              key={receipt.id}
              initial={reduce ? false : { opacity: 0, y: 10 }}
              animate={{ opacity: 1, y: 0 }}
              exit={reduce ? undefined : { opacity: 0, y: 8 }}
              transition={{ duration: reduce ? 0 : 0.2, ease: SD_EASE_OUT }}
              className="payment-receipt-print sd-card p-5 text-[var(--color-text)] sm:p-6"
            >
              <div className="mb-4 flex flex-wrap items-start justify-between gap-3 border-b border-[var(--color-border)] pb-4">
                <div>
                  <p className="sd-eyebrow">Payment receipt</p>
                  <h2 className="sd-headline-md mt-1">{receipt.receipt_reference}</h2>
                  <p className="sd-body text-[var(--color-text-secondary)]">{receipt.payer.type === "organisation" ? receipt.payer.name : receipt.payer.name ?? "Your account"}</p>
                </div>
                <div className="flex flex-wrap items-center gap-2 print:hidden">
                  <button onClick={() => window.print()} className="sd-btn sd-btn--secondary sd-btn--sm">
                    <Printer size={15} aria-hidden="true" /> Print / Save PDF
                  </button>
                  <button onClick={() => setReceipt(null)} className="sd-btn sd-btn--ghost sd-btn--sm">
                    <X size={15} aria-hidden="true" /> Close
                  </button>
                </div>
              </div>

              <dl className="grid gap-3 sm:grid-cols-2">
                {[
                  ["Payment reference", receipt.transaction_reference],
                  ["Payment date", receipt.payment_date ? new Date(receipt.payment_date).toLocaleString() : "—"],
                  ["Amount", `${receipt.currency} ${receipt.amount}`],
                  ["Status", "Verified"],
                  ["Provider", receipt.provider ?? "—"],
                  ["Method", receipt.payment_method ?? "—"],
                  ["Allocated", `${receipt.currency} ${receipt.allocated_amount}`],
                  ["Held as credit", `${receipt.currency} ${receipt.credit_amount}`],
                ].map(([label, value]) => (
                  <div key={label} className="sd-inset p-3">
                    <dt className="text-xs text-[var(--color-text-secondary)]">{label}</dt>
                    <dd className="mt-1 font-semibold capitalize">{value}</dd>
                  </div>
                ))}
              </dl>

              <h3 className="sd-headline-sm mt-5">Applied to</h3>
              {receipt.documents.length === 0 ? (
                <p className="sd-body mt-2 text-[var(--color-text-secondary)]">This payment has not been applied to an invoice yet. It is held on your account.</p>
              ) : (
                <div className="mt-2 divide-y divide-[var(--color-border)]">
                  {receipt.documents.map(document => (
                    <div key={document.commercial_document_id} className="flex flex-wrap items-center justify-between gap-2 py-3 text-sm">
                      <span>
                        <span className="font-semibold">{document.document_number ?? `Invoice #${document.commercial_document_id}`}</span>
                        {document.document_status && <span className="ml-2 text-xs capitalize text-[var(--color-text-secondary)]">{document.document_status}</span>}
                      </span>
                      <span className="text-right">
                        <span className="block font-bold">{receipt.currency} {document.allocated_amount}</span>
                        {document.document_outstanding !== null && document.document_outstanding !== undefined && (
                          <span className="text-xs text-[var(--color-text-secondary)]">{receipt.currency} {document.document_outstanding} outstanding</span>
                        )}
                      </span>
                    </div>
                  ))}
                </div>
              )}
              {Number(receipt.unallocated_amount) > 0 && (
                <p className="sd-hint mt-3">{receipt.currency} {receipt.unallocated_amount} of this payment is not yet applied.</p>
              )}
            </motion.section>
          )}
        </AnimatePresence>
      </MotionPage>
    </div>
  );
}
