import { AlertTriangle } from "lucide-react";
import { StatusPill } from "@/components/inventory/InventoryUi";
import { formatCedis } from "@/lib/hospitality";
import { financialTone } from "@/lib/serviceFinancials";
import type { ServiceFinancials } from "@/types/services";

/** Service progress and payment side by side, so neither is read as the other. */
export default function ServiceFinancialCard({ serviceStatus, financials }: { serviceStatus: string; financials: ServiceFinancials }) {
  return (
    <section aria-label="Service and payment status" className="space-y-3 rounded-2xl border border-[var(--color-border)] bg-[var(--color-background)] p-4">
      <dl className="flex flex-wrap gap-x-8 gap-y-3">
        <div>
          <dt className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Service</dt>
          <dd className="mt-1"><StatusPill label={serviceStatus} tone={financials.service_completed ? "success" : "neutral"} /></dd>
        </div>
        <div>
          <dt className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Payment</dt>
          <dd className="mt-1"><StatusPill label={financials.status_label} tone={financialTone(financials.status)} /></dd>
        </div>
      </dl>
      <dl className="grid grid-cols-3 gap-2 border-t border-[var(--color-border)] pt-3 text-sm">
        {([["Total", financials.total], ["Paid", financials.paid], ["Outstanding", financials.outstanding]] as const).map(([label, value]) => (
          <div key={label} className="min-w-0">
            <dt className="text-xs text-[var(--color-text-secondary)]">{label}</dt>
            <dd className="mt-0.5 break-words font-bold tabular-nums text-[var(--color-text)]">{formatCedis(value)}</dd>
          </div>
        ))}
      </dl>
      {financials.completed_with_balance && (
        <p role="status" className="flex items-start gap-2 rounded-xl bg-[color-mix(in_srgb,var(--color-warning)_14%,transparent)] p-3 text-sm font-semibold text-[var(--color-text)]">
          <AlertTriangle size={16} className="mt-0.5 shrink-0 text-[var(--color-warning)]" aria-hidden="true" />
          Service completed. Payment is not complete yet: {formatCedis(financials.outstanding)} is outstanding and can still be paid.
        </p>
      )}
    </section>
  );
}
