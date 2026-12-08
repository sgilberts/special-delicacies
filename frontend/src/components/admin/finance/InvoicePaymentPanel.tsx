import { useState } from "react";

export type AdminInvoiceReceipt = {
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

export type AdminInvoicePayment = {
  currency: string;
  invoice_total: string;
  paid_amount: string;
  outstanding_amount: string;
  payment_state: string;
  fully_paid: boolean;
  wallet_credit_available?: string;
  wallet_available?: boolean;
  payments: AdminInvoiceReceipt[];
  credit_applications?: { operation_reference: string; amount: string; currency: string; reason: string; applied_by: string | null; applied_at: string | null }[];
  pending_cash: { id: number; transaction_reference: string; amount: string; currency: string; status: string; requested_at: string | null }[];
};

/**
 * Staff view of one invoice's payment state, read from the canonical allocation
 * ledger. Pending cash is confirmed here only by staff holding the existing
 * `financials.payments.confirm_cash` permission; credit is applied only with
 * `financials.customer_credit.manage`; the customer can never do either.
 */
export default function InvoicePaymentPanel({
  payment,
  canConfirmCash,
  canManageCredit,
  busy,
  onConfirmCash,
  onRecordCash,
  onApplyCredit,
}: {
  payment: AdminInvoicePayment;
  canConfirmCash: boolean;
  canManageCredit: boolean;
  busy: boolean;
  onConfirmCash: (paymentId: number) => Promise<void>;
  onRecordCash: (amount: string) => Promise<void>;
  onApplyCredit: (amount: string) => Promise<void>;
}) {
  const latest = payment.payments[0];
  const [cashAmount, setCashAmount] = useState(payment.outstanding_amount);
  const [creditAmount, setCreditAmount] = useState(payment.outstanding_amount);
  const wallet = payment.wallet_credit_available ?? "0.00";

  return (
    <div className="mt-5 border-t pt-4" style={{ borderColor: "var(--color-border)" }}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h3 className="font-bold">Payments</h3>
        <span className="rounded-full bg-[var(--color-accent)]/10 px-3 py-1 text-xs font-bold capitalize">
          {payment.payment_state.replaceAll("_", " ")}
        </span>
      </div>

      <div className="mt-3 grid gap-2 sm:grid-cols-3">
        {([
          ["Invoice amount", payment.invoice_total],
          ["Amount received", payment.paid_amount],
          ["Outstanding", payment.outstanding_amount],
        ] as const).map(([label, value]) => (
          <div key={label} className="rounded-lg bg-[var(--color-background)] p-2">
            <p className="text-xs text-[var(--color-text-secondary)]">{label}</p>
            <p className="mt-0.5 font-bold">{payment.currency} {value}</p>
          </div>
        ))}
      </div>

      {latest && (
        <p className="mt-3 text-xs text-[var(--color-text-secondary)]">
          Latest payment: <span className="font-semibold text-[var(--color-text)]">{latest.transaction_reference}</span>
          {" · "}{latest.payment_method === "cash" ? "Cash" : latest.provider || "Online"}
          {" · "}{latest.status.replaceAll("_", " ")}
          {" · "}{latest.received_at ? new Date(latest.received_at).toLocaleString() : latest.created_at ? new Date(latest.created_at).toLocaleString() : "—"}
        </p>
      )}

      {payment.pending_cash.length > 0 && (
        <div className="mt-3 space-y-2 rounded-xl border border-dashed p-3" style={{ borderColor: "var(--color-border)" }}>
          <p className="text-sm font-semibold">Awaiting cash receipt</p>
          {payment.pending_cash.map((cash) => (
            <div key={cash.id} className="flex flex-wrap items-center justify-between gap-2 text-sm">
              <span>
                {cash.currency} {cash.amount} · requested {cash.requested_at ? new Date(cash.requested_at).toLocaleString() : "recently"}
              </span>
              {canConfirmCash ? (
                <button
                  type="button"
                  disabled={busy}
                  onClick={() => void onConfirmCash(cash.id)}
                  className="min-h-9 rounded-lg bg-[var(--color-accent)] px-3 text-sm font-bold text-white disabled:opacity-50"
                >
                  Confirm Cash Received
                </button>
              ) : (
                <span className="text-xs text-[var(--color-text-secondary)]">Cash confirmation requires financial permission.</span>
              )}
            </div>
          ))}
        </div>
      )}

      {!payment.fully_paid && (canConfirmCash || canManageCredit) && (
        <div className="mt-3 grid gap-3 sm:grid-cols-2">
          {canConfirmCash && (
            <div className="rounded-xl border p-3" style={{ borderColor: "var(--color-border)" }}>
              <p className="text-sm font-semibold">Record cash received</p>
              <p className="mt-0.5 text-xs text-[var(--color-text-secondary)]">For cash handed to staff at the desk. Applied to the invoice immediately.</p>
              <input
                type="number"
                min="0.01"
                step="0.01"
                max={payment.outstanding_amount}
                value={cashAmount}
                onChange={(event) => setCashAmount(event.target.value)}
                className="mt-2 min-h-10 w-full rounded-lg border bg-[var(--color-input-background)] px-3 text-sm"
                style={{ borderColor: "var(--color-border)" }}
                aria-label="Cash amount received"
              />
              <button
                type="button"
                disabled={busy}
                onClick={() => void onRecordCash(cashAmount)}
                className="mt-2 min-h-9 rounded-lg bg-[var(--color-accent)] px-3 text-sm font-bold text-white disabled:opacity-50"
              >
                Record cash
              </button>
            </div>
          )}
          {canManageCredit && (
            <div className="rounded-xl border p-3" style={{ borderColor: "var(--color-border)" }}>
              <p className="text-sm font-semibold">Apply payer credit</p>
              <p className="mt-0.5 text-xs text-[var(--color-text-secondary)]">
                Available credit: {payment.currency} {wallet}.
              </p>
              <input
                type="number"
                min="0.01"
                step="0.01"
                max={payment.outstanding_amount}
                value={creditAmount}
                onChange={(event) => setCreditAmount(event.target.value)}
                className="mt-2 min-h-10 w-full rounded-lg border bg-[var(--color-input-background)] px-3 text-sm"
                style={{ borderColor: "var(--color-border)" }}
                aria-label="Credit amount to apply"
              />
              <button
                type="button"
                disabled={busy}
                onClick={() => void onApplyCredit(creditAmount)}
                className="mt-2 min-h-9 rounded-lg border px-3 text-sm font-bold disabled:opacity-50"
                style={{ borderColor: "var(--color-border)" }}
              >
                Apply credit
              </button>
            </div>
          )}
        </div>
      )}

      {(payment.credit_applications?.length ?? 0) > 0 && (
        <div className="mt-3 space-y-1 text-sm">
          <p className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Credit applied</p>
          {payment.credit_applications!.map((entry) => (
            <p key={entry.operation_reference} className="text-[var(--color-text-secondary)]">
              {entry.currency} {entry.amount}
              {entry.applied_by ? ` · ${entry.applied_by}` : ""}
              {entry.applied_at ? ` · ${new Date(entry.applied_at).toLocaleString()}` : ""}
            </p>
          ))}
        </div>
      )}

      {payment.payments.length > 0 ? (
        <div className="mt-3 divide-y" style={{ borderColor: "var(--color-border)" }}>
          {payment.payments.map((receipt) => (
            <div key={receipt.transaction_reference} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
              <span>
                <span className="block font-semibold">{receipt.transaction_reference}</span>
                <span className="text-xs capitalize text-[var(--color-text-secondary)]">
                  {receipt.payment_method === "cash" ? "Cash" : receipt.provider || "Online"} · {receipt.status.replaceAll("_", " ")}
                  {receipt.confirmed_by ? ` · confirmed by ${receipt.confirmed_by}` : ""}
                </span>
              </span>
              <span className="font-semibold">{receipt.currency} {receipt.amount}</span>
            </div>
          ))}
        </div>
      ) : (
        <p className="mt-3 text-sm text-[var(--color-text-secondary)]">No payment has been received for this invoice yet.</p>
      )}
    </div>
  );
}
