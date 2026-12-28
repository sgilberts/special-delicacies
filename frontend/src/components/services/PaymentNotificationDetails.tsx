import { formatCedis } from "@/lib/hospitality";
import type { PaymentNotificationDetails as Details } from "@/types/notifications";

/** The recorded facts of one verified payment, for staff who may see amounts. */
export default function PaymentNotificationDetails({ details }: { details: Details }) {
  const facts: Array<[string, string | null]> = [
    ["Customer", details.customer_name],
    ["Customer reference", details.customer_reference],
    ["Service", `${details.service_type} ${details.service_reference}`],
    ["Payment reference", details.payment_reference],
    ["Invoice", details.invoice_reference],
    ["Method", details.payment_method],
    ["Paid at", details.paid_at ? new Date(details.paid_at).toLocaleString() : null],
    ["Payment status", details.financial_status_label],
  ];
  const amounts: Array<[string, string]> = [
    ["This payment", details.amount],
    ["Previously paid", details.previously_paid],
    ["Paid to date", details.paid],
    ["Total", details.total],
    ["Outstanding", details.outstanding],
    ...(Number(details.unapplied) > 0 ? [["Not applied", details.unapplied] as [string, string]] : []),
  ];

  return (
    <section aria-label="Payment details" className="space-y-4 rounded-2xl border border-[var(--color-border)] p-4">
      <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3">
        {amounts.map(([label, value]) => (
          <div key={label} className="min-w-0">
            <dt className="text-xs text-[var(--color-text-secondary)]">{label}</dt>
            <dd className="mt-0.5 font-bold tabular-nums text-[var(--color-text)]">{formatCedis(value)}</dd>
          </div>
        ))}
      </dl>
      <dl className="grid gap-3 border-t border-[var(--color-border)] pt-4 text-sm sm:grid-cols-2">
        {facts.filter(([, value]) => value).map(([label, value]) => (
          <div key={label} className="min-w-0">
            <dt className="text-xs text-[var(--color-text-secondary)]">{label}</dt>
            <dd className="mt-0.5 break-words font-semibold text-[var(--color-text)]">{value}</dd>
          </div>
        ))}
      </dl>
    </section>
  );
}
