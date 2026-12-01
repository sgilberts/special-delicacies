import { AlertOctagon, AlertTriangle, CheckCircle2, Clock, Flag, Leaf, MapPin, Truck } from "lucide-react";
import {
  borderStyle,
  formatDateOnly,
  formatDateTime,
  statusTone,
  STATUS_LABELS,
  FULFILMENT_LABELS,
  type DietaryWarning,
  type ProductionEvent,
  type ProductionJob,
} from "./productionTypes";

export function StatusPill({ status, label }: { status: string; label?: string }) {
  const tone = statusTone(status);
  return (
    <span className={`inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-bold ${tone.bg} ${tone.text}`}>
      {label ?? STATUS_LABELS[status] ?? status.replaceAll("_", " ")}
    </span>
  );
}

/** Safety indicators use an icon plus words — never colour alone. */
export function SafetyFlags({ job }: { job: Pick<ProductionJob, "has_safety_warnings" | "safety_warning_count" | "requires_review" | "overdue"> }) {
  return (
    <span className="flex flex-wrap items-center gap-1.5">
      {job.has_safety_warnings && (
        <span className="inline-flex items-center gap-1 rounded-full bg-[var(--color-danger)] px-2.5 py-0.5 text-xs font-bold text-white">
          <AlertOctagon aria-hidden className="h-3.5 w-3.5" />
          {job.safety_warning_count} safety warning{job.safety_warning_count === 1 ? "" : "s"}
        </span>
      )}
      {job.requires_review && (
        <span className="inline-flex items-center gap-1 rounded-full border border-[var(--color-danger)] px-2.5 py-0.5 text-xs font-bold text-[var(--color-danger)]">
          <Flag aria-hidden className="h-3.5 w-3.5" />
          Needs review
        </span>
      )}
      {job.overdue && (
        <span className="inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-xs font-bold text-[var(--color-text)]" style={borderStyle}>
          <Clock aria-hidden className="h-3.5 w-3.5" />
          Overdue
        </span>
      )}
    </span>
  );
}

export function fulfilmentIcon(method: string) {
  return method === "delivery" ? Truck : MapPin;
}

export function JobCard({
  job,
  selected,
  onSelect,
}: {
  job: ProductionJob;
  selected?: boolean;
  onSelect: (job: ProductionJob) => void;
}) {
  const FulfilmentIcon = fulfilmentIcon(job.fulfilment_method);
  return (
    <button
      type="button"
      onClick={() => onSelect(job)}
      aria-current={selected ? "true" : undefined}
      className={`w-full rounded-2xl border bg-[var(--color-surface)] p-4 text-left transition-colors hover:bg-[var(--color-surface-muted,rgba(0,0,0,0.03))] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--color-accent)] ${
        selected ? "border-[var(--color-accent)] ring-2 ring-[var(--color-accent)]/30" : ""
      }`}
      style={selected ? undefined : borderStyle}
    >
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div className="min-w-0">
          <p className="truncate font-bold text-[var(--color-text)]">{job.reference}</p>
          <p className="truncate text-xs text-[var(--color-text-secondary)]">
            {job.source_type_label} · {job.source_reference}
            {job.order_number ? ` · ${job.order_number}` : ""}
          </p>
        </div>
        <StatusPill status={job.status} label={job.status_label} />
      </div>

      <p className="mt-2 truncate text-sm text-[var(--color-text)]">
        {job.organisation?.name ?? job.subject_label ?? job.customer_label ?? "No customer reference"}
      </p>

      <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-[var(--color-text-secondary)]">
        <span className="inline-flex items-center gap-1">
          <FulfilmentIcon aria-hidden className="h-3.5 w-3.5" />
          {FULFILMENT_LABELS[job.fulfilment_method] ?? job.fulfilment_method}
        </span>
        <span>Due {job.required_ready_at ? formatDateTime(job.required_ready_at) : formatDateOnly(job.fulfilment_date)}</span>
        <span>
          {job.item_count} line{job.item_count === 1 ? "" : "s"} · {job.quantity_total} portion{job.quantity_total === 1 ? "" : "s"}
        </span>
        {job.kitchen_station && <span>Station: {job.kitchen_station}</span>}
      </div>

      <div className="mt-2">
        <SafetyFlags job={job} />
      </div>
    </button>
  );
}

export function warningHeadline(warning: DietaryWarning): string {
  return warning.allergen ?? warning.restriction_type ?? "Dietary instruction";
}

export function warningDetails(warning: DietaryWarning): string[] {
  return [
    warning.ingredients_to_avoid ? `Avoid: ${warning.ingredients_to_avoid}` : null,
    warning.preparation_instructions ? `Preparation: ${warning.preparation_instructions}` : null,
    warning.packaging_instructions ? `Packaging: ${warning.packaging_instructions}` : null,
    warning.cross_contact_instructions ? `Cross-contact: ${warning.cross_contact_instructions}` : null,
    warning.notes ? `Notes: ${warning.notes}` : null,
  ].filter(Boolean) as string[];
}

export function DietaryWarningList({ warnings }: { warnings: DietaryWarning[] }) {
  if (warnings.length === 0) return null;
  return (
    <ul className="space-y-2">
      {warnings.map((warning) => {
        const critical = warning.severity === "safety_critical";
        const details = warningDetails(warning);
        return (
          <li
            key={warning.id}
            className={`rounded-xl border p-3 ${
              critical
                ? "border-[var(--color-danger)] bg-[var(--color-danger)]/10"
                : "bg-[var(--color-surface)]"
            }`}
            style={critical ? undefined : borderStyle}
          >
            <div className="flex flex-wrap items-center gap-2 text-xs">
              {critical ? (
                <span className="inline-flex items-center gap-1 rounded-full bg-[var(--color-danger)] px-2 py-0.5 font-bold uppercase tracking-wide text-white">
                  <AlertOctagon aria-hidden className="h-3.5 w-3.5" />
                  Safety critical
                </span>
              ) : (
                <span className="inline-flex items-center gap-1 rounded-full border px-2 py-0.5 font-bold uppercase tracking-wide text-[var(--color-text-secondary)]" style={borderStyle}>
                  <Leaf aria-hidden className="h-3.5 w-3.5" />
                  Advisory
                </span>
              )}
              <span className="font-semibold text-[var(--color-text)]">{warningHeadline(warning)}</span>
              {warning.subject_label && <span className="text-[var(--color-text-secondary)]">· {warning.subject_label}</span>}
              {warning.requires_review && (
                <span className="rounded-full border border-[var(--color-danger)] px-2 py-0.5 font-bold text-[var(--color-danger)]">Under review</span>
              )}
              {warning.acknowledged_at ? (
                <span className="inline-flex items-center gap-1 text-[var(--color-text-secondary)]">
                  <CheckCircle2 aria-hidden className="h-3.5 w-3.5" />
                  Acknowledged {formatDateTime(warning.acknowledged_at)}
                </span>
              ) : (
                <span className="inline-flex items-center gap-1 font-semibold text-[var(--color-danger)]">
                  <AlertTriangle aria-hidden className="h-3.5 w-3.5" />
                  Not acknowledged
                </span>
              )}
            </div>
            {details.length > 0 && (
              <ul className="mt-1 space-y-0.5 text-xs text-[var(--color-text-secondary)]">
                {details.map((detail) => (
                  <li key={detail}>{detail}</li>
                ))}
              </ul>
            )}
          </li>
        );
      })}
    </ul>
  );
}

export function HistoryList({ events }: { events: ProductionEvent[] }) {
  if (events.length === 0) {
    return <p className="text-sm text-[var(--color-text-secondary)]">No production history recorded yet.</p>;
  }
  return (
    <ol className="space-y-2">
      {events.map((event) => (
        <li key={event.id} className="flex flex-wrap items-baseline justify-between gap-2 border-b pb-2 text-xs last:border-b-0" style={borderStyle}>
          <span className="font-semibold text-[var(--color-text)]">
            {event.event_type.replaceAll("_", " ")}
            {event.new_status ? ` · ${STATUS_LABELS[event.new_status] ?? event.new_status.replaceAll("_", " ")}` : ""}
          </span>
          <span className="text-[var(--color-text-secondary)]">
            {event.actor_label ?? "System"} · {formatDateTime(event.created_at)}
          </span>
          {event.note && <span className="w-full text-[var(--color-text-secondary)]">{event.note}</span>}
        </li>
      ))}
    </ol>
  );
}
