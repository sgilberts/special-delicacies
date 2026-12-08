import type { ReservationDepositChangeRef, ReservationRecord } from "@/types/reservations";
import type { Tone } from "@/lib/inventory";

// Phase 15 follow-up — presentation helpers for the staff reservation detail
// surface. Everything here is derived from the API payload only: no history
// entry, actor or timestamp is invented when the record does not carry one.

const STATUS_TEXT: Record<string, string> = {
  pending: "Awaiting review",
  awaiting_payment: "Awaiting deposit",
  confirmed: "Confirmed",
  declined: "Declined",
  cancelled: "Cancelled",
  expired: "Expired",
  completed: "Completed",
};

const EVENT_TEXT: Record<string, string> = {
  submitted: "Booking submitted",
  approved: "Approved",
  declined: "Declined",
  confirmed: "Confirmed",
  cancelled: "Cancelled",
  completed: "Completed",
  hold_expired: "Hold expired",
  deposit_changed: "Deposit changed",
  price_updated: "Price updated",
  resources_reallocated: "Resources reallocated",
  internal_note: "Internal note",
  modification_requested: "Modification requested",
};

function humanize(value: string): string {
  return value
    .replace(/[._-]+/g, " ")
    .trim()
    .replace(/\b\w/g, (character) => character.toUpperCase());
}

export function reservationStatusText(status: string | null | undefined): string {
  if (!status) return "—";
  return STATUS_TEXT[status] ?? humanize(status);
}

export function eventTypeLabel(eventType: string | null | undefined): string {
  if (!eventType) return "Event";
  return EVENT_TEXT[eventType] ?? humanize(eventType);
}

/** "Staff #4" — only the actor the API actually recorded. */
export function actorLabel(actorType: string | null | undefined, actorId: number | null | undefined): string {
  if (!actorType) return "Not recorded";
  const kind = actorType.toLowerCase();
  const label = kind === "staff" ? "Staff" : kind === "customer" ? "Customer" : kind === "system" ? "System" : humanize(kind);
  return actorId ? `${label} #${actorId}` : label;
}

export function statusChangeText(from: string | null | undefined, to: string | null | undefined): string | null {
  if (!from && !to) return null;
  if (!from) return reservationStatusText(to);
  if (!to || from === to) return reservationStatusText(from);
  return `${reservationStatusText(from)} → ${reservationStatusText(to)}`;
}

/** "3 hours", "1 hr 30 min" — computed from the reservation's own interval. */
export function formatDuration(startsAt: string, endsAt: string): string {
  const start = new Date(startsAt).getTime();
  const end = new Date(endsAt).getTime();
  if (!Number.isFinite(start) || !Number.isFinite(end) || end <= start) return "—";
  const minutes = Math.round((end - start) / 60000);
  const hours = Math.floor(minutes / 60);
  const rest = minutes % 60;
  if (hours === 0) return `${rest} min`;
  if (rest === 0) return `${hours} hour${hours === 1 ? "" : "s"}`;
  return `${hours} hr ${rest} min`;
}

export function resourceLabel(record: Pick<ReservationRecord, "resource_mode" | "tables" | "seating_areas">): string {
  if (record.resource_mode === "venue") return "Whole venue";
  if (record.resource_mode === "table") {
    const tables = record.tables.map((table) => table.display_name).filter(Boolean).join(", ");
    return tables || "Tables";
  }
  const areas = record.seating_areas.map((area) => area.name).filter(Boolean).join(", ");
  return areas || "Seating area";
}

/**
 * Pending and failed payments stay pending and failed. Only a status the
 * provider actually reported as settled is shown as success.
 */
export function paymentStatusTone(status: string): Tone {
  const value = status.toLowerCase();
  if (["succeeded", "success", "paid", "settled", "completed", "verified"].includes(value)) return "success";
  if (["failed", "declined", "reversed", "cancelled", "canceled", "abandoned"].includes(value)) return "danger";
  if (["pending", "processing", "initiated", "requires_action", "unverified"].includes(value)) return "warning";
  return "neutral";
}

export function paymentStatusLabel(status: string): string {
  return humanize(status);
}

export function depositChangeSummary(change: ReservationDepositChangeRef, currency: string): string {
  return `${change.old_percentage}% (${currency} ${change.old_deposit_required}) → ${change.new_percentage}% (${currency} ${change.new_deposit_required})`;
}

export function hasLifecycleHistory(record: Pick<ReservationRecord, "events">): boolean {
  return (record.events?.length ?? 0) > 0;
}

/** Financial sections render only when the API returned them for this role. */
export function financialsVisible(record: Pick<ReservationRecord, "financials" | "financials_restricted">): boolean {
  return Boolean(record.financials) && record.financials_restricted !== true;
}

export function formatTimestamp(value: string | null | undefined): string {
  if (!value) return "—";
  const date = new Date(value);
  return Number.isFinite(date.getTime()) ? date.toLocaleString() : "—";
}

export function formatDate(value: string | null | undefined): string {
  if (!value) return "—";
  const date = new Date(value);
  return Number.isFinite(date.getTime()) ? date.toLocaleDateString(undefined, { dateStyle: "full" }) : "—";
}
