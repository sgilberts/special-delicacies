import type { CrmSegment } from "@/types/crm";

/**
 * Phase 20 — computed segments.
 *
 * Each count is shown next to the exact definition and threshold that produced
 * it. No spending or value segment exists while C3/C4 are unapproved, and the
 * strip never presents a count as a customer-value measure.
 */
export default function SegmentStrip({ segments }: { segments: CrmSegment[] }) {
  if (segments.length === 0) {
    return (
      <p className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4 text-sm text-[var(--color-text-secondary)]">
        No segment definitions are available to your role.
      </p>
    );
  }

  return (
    <section aria-labelledby="crm-segments-heading" className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4">
      <div className="flex flex-wrap items-baseline justify-between gap-2">
        <h2 id="crm-segments-heading" className="text-sm font-bold text-[var(--color-text)]">
          Customer segments
        </h2>
        <p className="text-xs text-[var(--color-text-secondary)]">
          Count-based definitions only. Customer lifetime value is unavailable pending an approved metric basis.
        </p>
      </div>
      <ul className="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2 xl:grid-cols-4">
        {segments.map((segment) => (
          <li key={segment.key} className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3">
            <p className="text-xl font-black text-[var(--color-text)]">{new Intl.NumberFormat("en-GB").format(segment.count)}</p>
            <p className="text-xs font-semibold text-[var(--color-text)]">{segment.label}</p>
            <p className="mt-1 text-[11px] leading-snug text-[var(--color-text-secondary)]">{segment.description}</p>
          </li>
        ))}
      </ul>
    </section>
  );
}
