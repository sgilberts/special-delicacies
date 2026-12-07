import { useCallback, useState } from "react";
import { Link } from "react-router-dom";
import customerApi from "@/lib/customerApi";
import { useCustomerDataset } from "@/app/providers/useCustomerDataset";

type PaymentDocument = { commercial_document_id: number; document_number: string | null; document_status?: string | null; allocated_amount: string; document_total?: string | null; document_outstanding?: string | null; allocated_at?: string | null };
type Payment = {
  id: number; receipt_reference: string; transaction_reference: string; payment_date: string | null;
  amount: string; currency: string; provider: string | null; payment_method: string | null; status: string;
  allocated_amount: string; credit_amount: string; unallocated_amount: string;
  payer: { type: string; name: string | null }; documents: PaymentDocument[];
};

export default function CustomerPaymentsPage() {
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

  return <main className="mx-auto max-w-5xl space-y-5 px-4 py-8 sm:px-6">
    <style>{`@media print { body { background: #fff !important; color: #111 !important; } .payment-receipt-print, .payment-receipt-print * { color: #111 !important; background-color: #fff !important; border-color: #ddd !important; box-shadow: none !important; } }`}</style>
    <div className="print:hidden">
      <Link to="/account" className="text-sm font-semibold text-[var(--color-accent)] no-underline">← Your account</Link>
      <h1 className="mt-2 text-2xl font-bold text-[var(--color-text)]">Payments &amp; receipts</h1>
      <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Every verified payment on your account and the invoices it settled. A receipt is only listed once the payment has been confirmed by the payment provider.</p>
    </div>

    {restricted && <p role="status" className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4 text-sm text-[var(--color-text-secondary)] print:hidden">Verify both your email address and telephone number to view payment history. <Link to="/account" className="font-semibold text-[var(--color-accent)]">Go to verification</Link>.</p>}
    {error && (
      <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)] print:hidden">
        <span>{error}</span>
        <button type="button" onClick={() => void load(search)} className="rounded-lg border border-[var(--color-danger)]/40 px-3 py-1 text-xs font-bold">Retry</button>
      </div>
    )}

    <form onSubmit={event => { event.preventDefault(); void load(search); }} className="flex flex-wrap gap-2 print:hidden">
      <input aria-label="Search payments" value={search} onChange={event => setSearch(event.target.value)} placeholder="Search by payment reference" className="min-h-11 flex-1 rounded-xl border bg-[var(--color-input-background)] px-3 text-sm text-[var(--color-text)]" style={{ borderColor: "var(--color-border)" }} />
      <button disabled={busy} className="min-h-11 rounded-xl bg-[var(--color-accent)] px-5 text-sm font-bold text-white disabled:opacity-50">Search</button>
    </form>

    {loading
      ? <p className="rounded-xl border bg-[var(--color-surface)] p-5 text-sm text-[var(--color-text-secondary)]" style={{ borderColor: "var(--color-border)" }}>Loading payment history…</p>
      : restricted || error
        ? null
        : payments.length === 0
      ? <p className="rounded-xl border bg-[var(--color-surface)] p-5 text-sm text-[var(--color-text-secondary)]" style={{ borderColor: "var(--color-border)" }}>No verified payments are available yet.</p>
      : <ul className="space-y-3 print:hidden">{payments.map(payment => <li key={payment.id}>
          <button disabled={busy} onClick={() => void openReceipt(payment)} className={`grid w-full gap-2 rounded-xl border bg-[var(--color-surface)] p-4 text-left text-[var(--color-text)] disabled:opacity-60 ${receipt?.id === payment.id ? "border-[var(--color-accent)]" : "border-[var(--color-border)] hover:border-[var(--color-accent)]"}`}>
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div><p className="font-bold">{payment.receipt_reference}</p><p className="text-xs text-[var(--color-text-secondary)]">{payment.payment_date ? new Date(payment.payment_date).toLocaleString() : "—"} · {payment.provider ?? "payment"} {payment.payment_method ? `· ${payment.payment_method}` : ""}</p></div>
              <div className="text-right"><p className="font-bold">{payment.currency} {payment.amount}</p><p className="text-xs capitalize text-[var(--color-text-secondary)]">{payment.status} · {payment.documents.length} invoice{payment.documents.length === 1 ? "" : "s"}</p></div>
            </div>
            {payment.documents.length > 0 && <p className="text-xs text-[var(--color-text-secondary)]">Settled: {payment.documents.map(document => `${document.document_number ?? "invoice"} (${payment.currency} ${document.allocated_amount})`).join(", ")}</p>}
          </button>
        </li>)}</ul>}

    {receipt && <section className="payment-receipt-print rounded-2xl border bg-[var(--color-surface)] p-5 text-[var(--color-text)]" style={{ borderColor: "var(--color-border)" }}>
      <div className="mb-4 flex flex-wrap items-start justify-between gap-3 border-b pb-4" style={{ borderColor: "var(--color-border)" }}>
        <div><p className="text-xs font-bold uppercase tracking-wider text-[var(--color-accent)]">Payment receipt</p><h2 className="mt-1 text-xl font-black">{receipt.receipt_reference}</h2><p className="text-sm text-[var(--color-text-secondary)]">{receipt.payer.type === "organisation" ? receipt.payer.name : receipt.payer.name ?? "Your account"}</p></div>
        <div className="flex flex-wrap items-center gap-2 print:hidden">
          <button onClick={() => window.print()} className="min-h-10 rounded-lg border px-3 text-sm font-semibold text-[var(--color-text)]" style={{ borderColor: "var(--color-border)" }}>Print / Save PDF</button>
          <button onClick={() => setReceipt(null)} className="min-h-10 rounded-lg border px-3 text-sm font-semibold text-[var(--color-text)]" style={{ borderColor: "var(--color-border)" }}>Close</button>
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
        ].map(([label, value]) => <div key={label} className="rounded-xl bg-[var(--color-background)] p-3"><dt className="text-xs text-[var(--color-text-secondary)]">{label}</dt><dd className="mt-1 font-semibold capitalize">{value}</dd></div>)}
      </dl>
      <h3 className="mt-5 font-bold">Applied to</h3>
      {receipt.documents.length === 0
        ? <p className="mt-2 text-sm text-[var(--color-text-secondary)]">This payment has not been applied to an invoice yet. It is held on your account.</p>
        : <div className="mt-2 divide-y" style={{ borderColor: "var(--color-border)" }}>{receipt.documents.map(document => <div key={document.commercial_document_id} className="flex flex-wrap items-center justify-between gap-2 py-3 text-sm">
            <span><span className="font-semibold">{document.document_number ?? `Invoice #${document.commercial_document_id}`}</span>{document.document_status && <span className="ml-2 text-xs capitalize text-[var(--color-text-secondary)]">{document.document_status}</span>}</span>
            <span className="text-right"><span className="block font-bold">{receipt.currency} {document.allocated_amount}</span>{document.document_outstanding !== null && document.document_outstanding !== undefined && <span className="text-xs text-[var(--color-text-secondary)]">{receipt.currency} {document.document_outstanding} outstanding</span>}</span>
          </div>)}</div>}
      {Number(receipt.unallocated_amount) > 0 && <p className="mt-3 text-sm text-[var(--color-text-secondary)]">{receipt.currency} {receipt.unallocated_amount} of this payment is not yet applied.</p>}
    </section>}
  </main>;
}
