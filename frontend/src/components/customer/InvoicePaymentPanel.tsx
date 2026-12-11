import { useState } from "react";
import { AnimatePresence, motion, useReducedMotion } from "framer-motion";
import customerApi from "@/lib/customerApi";
import { SD_EASE_OUT } from "@/components/ui/MotionPrimitives";

export type InvoiceReceipt = {
  transaction_reference: string;
  provider: string | null;
  payment_method: string;
  amount: string;
  currency: string;
  status: string;
  created_at: string | null;
  verified_at: string | null;
  received_at: string | null;
  confirmed_by: string | null;
};

export type InvoicePayment = {
  currency: string;
  invoice_total: string;
  paid_amount: string;
  outstanding_amount: string;
  payment_state: "unpaid" | "partially_paid" | "fully_paid";
  fully_paid: boolean;
  can_pay: boolean;
  online_payment_available: boolean;
  wallet_credit_available: string;
  wallet_available: boolean;
  pending_cash: { id: number; transaction_reference: string; amount: string; currency: string; status: string; requested_at: string | null }[];
  credit_applications: { operation_reference: string; amount: string; currency: string; reason: string; applied_by: string | null; applied_at: string | null }[];
  payments: InvoiceReceipt[];
};

type Method = "online" | "cash" | "credit";

function errorMessage(exception: unknown, fallback: string): string {
  return (exception as { response?: { data?: { message?: string } } }).response?.data?.message || fallback;
}

/**
 * "Pay Invoice" for an issued invoice. Online payment starts the existing
 * hosted checkout and is only credited after the backend verifies the charge;
 * cash only records a request that stays pending until staff confirm receipt.
 */
export default function InvoicePaymentPanel({
  invoiceId,
  invoiceNumber,
  payment,
  onChanged,
}: {
  invoiceId: number;
  invoiceNumber: string;
  payment: InvoicePayment;
  onChanged: () => Promise<void>;
}) {
  const [open, setOpen] = useState(false);
  const reduce = useReducedMotion();
  const [method, setMethod] = useState<Method>("online");
  const [amount, setAmount] = useState(payment.outstanding_amount);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const walletMinor = Number(payment.wallet_credit_available);

  /** Default amount for a method: credit never defaults above what is available. */
  function amountFor(next: Method): string {
    const outstanding = Number(payment.outstanding_amount);
    if (next === "credit" && walletMinor > 0 && walletMinor < outstanding) return walletMinor.toFixed(2);
    return payment.outstanding_amount;
  }

  function chooseMethod(next: Method) {
    setMethod(next);
    setAmount(amountFor(next));
  }

  function openDialog() {
    const initial: Method = payment.online_payment_available ? "online" : payment.wallet_available ? "credit" : "cash";
    setMethod(initial);
    setAmount(amountFor(initial));
    setError("");
    setNotice("");
    setOpen(true);
  }

  async function submit() {
    setBusy(true);
    setError("");
    setNotice("");
    try {
      if (method === "online") {
        const response = await customerApi.post<{ data: { checkout_url: string } }>(
          `/customer/invoices/${invoiceId}/payment`,
          { amount },
        );
        // The provider hosts the charge; the invoice is credited only after the
        // backend verifies it on return.
        window.location.assign(response.data.data.checkout_url);
        return;
      }

      if (method === "credit") {
        const response = await customerApi.post<{ message?: string }>(
          `/customer/invoices/${invoiceId}/credit-payment`,
          { amount },
        );
        setNotice(response.data.message || "Your available credit was applied to this invoice.");
        setOpen(false);
        await onChanged();
        return;
      }

      const response = await customerApi.post<{ message?: string }>(
        `/customer/invoices/${invoiceId}/cash-payment`,
        { amount },
      );
      setNotice(response.data.message || "Cash payment requested. It is not received until staff confirm it.");
      setOpen(false);
      await onChanged();
    } catch (exception: unknown) {
      setError(errorMessage(exception, method === "online"
        ? "We could not start the online payment. Please try again."
        : method === "credit"
          ? "We could not apply your credit to this invoice. Please try again."
          : "We could not record the cash payment request. Please try again."));
    } finally {
      setBusy(false);
    }
  }

  const canPay = payment.can_pay && !payment.fully_paid;

  return (
    <section className="rounded-2xl border bg-[var(--color-surface)] p-5 text-[var(--color-text)]" style={{ borderColor: "var(--color-border)" }}>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 className="font-bold">Payment</h2>
          <p className="text-sm text-[var(--color-text-secondary)]">Pay online, from your available credit, or in cash.</p>
        </div>
        <span className="rounded-full bg-[var(--color-accent)]/10 px-3 py-1.5 text-sm font-bold capitalize">
          {payment.payment_state.replaceAll("_", " ")}
        </span>
      </div>

      <div className="mt-4 grid gap-3 sm:grid-cols-3">
        {([
          ["Invoice total", payment.invoice_total],
          ["Amount paid", payment.paid_amount],
          ["Outstanding balance", payment.outstanding_amount],
        ] as const).map(([label, value]) => (
          <div key={label} className="rounded-xl bg-[var(--color-background)] p-3">
            <p className="text-xs text-[var(--color-text-secondary)]">{label}</p>
            <p className="mt-1 font-bold">{payment.currency} {value}</p>
          </div>
        ))}
      </div>

      {payment.pending_cash.length > 0 && (
        <div className="mt-4 rounded-xl border border-dashed p-3 text-sm" style={{ borderColor: "var(--color-border)" }}>
          <p className="font-semibold">Cash payment awaiting confirmation</p>
          {payment.pending_cash.map((cash) => (
            <p key={cash.id} className="mt-1 text-[var(--color-text-secondary)]">
              {cash.currency} {cash.amount} · requested {cash.requested_at ? new Date(cash.requested_at).toLocaleString() : "recently"}.
              The invoice is only updated once a staff member confirms the cash was received.
            </p>
          ))}
        </div>
      )}

      {payment.credit_applications.length > 0 && (
        <div className="mt-4 rounded-xl border border-dashed p-3 text-sm" style={{ borderColor: "var(--color-border)" }}>
          <p className="font-semibold">Credit applied</p>
          {payment.credit_applications.map((entry) => (
            <p key={entry.operation_reference} className="mt-1 text-[var(--color-text-secondary)]">
              {entry.currency} {entry.amount} applied {entry.applied_at ? new Date(entry.applied_at).toLocaleString() : "recently"}
              {entry.applied_by ? ` by ${entry.applied_by}` : ""}.
            </p>
          ))}
        </div>
      )}

      {canPay && (
        <button
          type="button"
          onClick={openDialog}
          className="mt-4 min-h-11 rounded-xl bg-[var(--color-accent)] px-5 font-bold text-white"
        >
          Pay Invoice
        </button>
      )}

      {notice && <p role="status" className="mt-3 rounded-lg bg-[var(--color-success)]/10 p-3 text-sm">{notice}</p>}

      <AnimatePresence>
        {open && (
          <motion.div
            initial={reduce ? false : { opacity: 0 }}
            animate={{ opacity: 1 }}
            exit={reduce ? undefined : { opacity: 0 }}
            transition={{ duration: reduce ? 0 : 0.16 }}
            className="fixed inset-0 z-50 flex items-end justify-center bg-black/55 backdrop-blur-xs p-4 sm:items-center"
            role="presentation"
            onClick={() => !busy && setOpen(false)}
          >
            <motion.div
              initial={reduce ? false : { opacity: 0, y: 16, scale: 0.98 }}
              animate={{ opacity: 1, y: 0, scale: 1 }}
              exit={reduce ? undefined : { opacity: 0, y: 16, scale: 0.98 }}
              transition={{ duration: reduce ? 0 : 0.2, ease: SD_EASE_OUT }}
              role="dialog"
              aria-modal="true"
              aria-labelledby="invoice-payment-title"
              className="w-full max-w-lg rounded-2xl border bg-[var(--color-surface)] p-5 text-[var(--color-text)] shadow-xl"
              style={{ borderColor: "var(--color-border)" }}
              onClick={(event) => event.stopPropagation()}
            >
            <div className="flex items-start justify-between gap-3">
              <div>
                <h3 id="invoice-payment-title" className="text-lg font-black">Pay invoice {invoiceNumber}</h3>
                <p className="text-sm text-[var(--color-text-secondary)]">
                  Outstanding balance {payment.currency} {payment.outstanding_amount}.
                </p>
              </div>
              <button type="button" onClick={() => setOpen(false)} disabled={busy} className="min-h-9 rounded-lg border px-3 text-sm font-semibold" style={{ borderColor: "var(--color-border)" }}>
                Close
              </button>
            </div>

            <fieldset className="mt-4 space-y-2">
              <legend className="text-sm font-semibold">Payment option</legend>
              <label className="flex cursor-pointer items-start gap-3 rounded-xl border p-3" style={{ borderColor: method === "online" ? "var(--color-accent)" : "var(--color-border)" }}>
                <input type="radio" name="invoice-payment-method" value="online" checked={method === "online"} onChange={() => chooseMethod("online")} disabled={!payment.online_payment_available} className="mt-1" />
                <span>
                  <span className="block font-semibold">Pay online</span>
                  <span className="block text-sm text-[var(--color-text-secondary)]">
                    {payment.online_payment_available
                      ? "Pay securely with card or mobile money. The invoice updates after the payment is verified."
                      : "Online payment is not configured. Please choose cash or contact the restaurant."}
                  </span>
                </span>
              </label>
              <label className="flex cursor-pointer items-start gap-3 rounded-xl border p-3" style={{ borderColor: method === "credit" ? "var(--color-accent)" : "var(--color-border)" }}>
                <input
                  type="radio"
                  name="invoice-payment-method"
                  value="credit"
                  checked={method === "credit"}
                  onChange={() => chooseMethod("credit")}
                  disabled={!payment.wallet_available}
                  className="mt-1"
                />
                <span>
                  <span className="block font-semibold">Use my credit</span>
                  <span className="block text-sm text-[var(--color-text-secondary)]">
                    {payment.wallet_available
                      ? `Apply your available credit of ${payment.currency} ${payment.wallet_credit_available}. It is applied to this invoice immediately.`
                      : `No available credit${Number(payment.wallet_credit_available) > 0 ? ` (${payment.currency} ${payment.wallet_credit_available} cannot cover a payment)` : ""}. Choose another option.`}
                  </span>
                </span>
              </label>
              <label className="flex cursor-pointer items-start gap-3 rounded-xl border p-3" style={{ borderColor: method === "cash" ? "var(--color-accent)" : "var(--color-border)" }}>
                <input type="radio" name="invoice-payment-method" value="cash" checked={method === "cash"} onChange={() => chooseMethod("cash")} className="mt-1" />
                <span>
                  <span className="block font-semibold">Pay cash</span>
                  <span className="block text-sm text-[var(--color-text-secondary)]">
                    Choose this to pay in cash to the restaurant or an authorised staff member. Selecting cash does not settle the invoice — it stays unpaid until a staff member confirms the cash was received.
                  </span>
                </span>
              </label>
            </fieldset>

            <label className="mt-4 block text-sm font-semibold">
              Amount to pay ({payment.currency})
              <input
                type="number"
                min="0.01"
                step="0.01"
                max={payment.outstanding_amount}
                value={amount}
                onChange={(event) => setAmount(event.target.value)}
                className="mt-1 min-h-11 w-full rounded-lg border bg-[var(--color-input-background)] px-3"
                style={{ borderColor: "var(--color-border)" }}
              />
              <span className="mt-1 block text-xs font-normal text-[var(--color-text-secondary)]">
                You can pay part of the balance now and the rest later, up to {payment.currency} {payment.outstanding_amount}.
              </span>
            </label>

            {error && <p role="alert" className="mt-3 rounded-lg bg-[var(--color-danger)]/10 p-3 text-sm text-[var(--color-danger)]">{error}</p>}

            <div className="mt-4 flex flex-wrap gap-2">
              <button type="button" onClick={() => void submit()} disabled={busy} className="min-h-11 rounded-xl bg-[var(--color-accent)] px-5 font-bold text-white disabled:opacity-50">
                {busy ? "Please wait…" : method === "online" ? "Continue to payment" : method === "credit" ? "Apply credit" : "Request cash payment"}
              </button>
              <button type="button" onClick={() => setOpen(false)} disabled={busy} className="min-h-11 rounded-xl border px-4 font-semibold" style={{ borderColor: "var(--color-border)" }}>
                Cancel
              </button>
            </div>
            </motion.div>
          </motion.div>
        )}
      </AnimatePresence>
    </section>
  );
}
