import type { ReservationStatus } from "@/types/api";

/** Stage 5.4 — shared labels and tones for the reservation lifecycle. */

export const RESERVATION_STATUS_LABELS: Record<ReservationStatus, string> = {
  requested: "Requested",
  under_review: "Under review",
  confirmed: "Confirmed",
  cancelled: "Cancelled",
  completed: "Completed",
  no_show: "No-show",
};

const STATUS_COLORS: Record<ReservationStatus, string> = {
  requested: "var(--color-warning)",
  under_review: "var(--color-highlight)",
  confirmed: "var(--color-success)",
  cancelled: "var(--color-text-secondary)",
  completed: "var(--color-accent)",
  no_show: "var(--color-danger)",
};

export function reservationStatusColor(status: ReservationStatus): string {
  return STATUS_COLORS[status] ?? "var(--color-text-secondary)";
}

export function reservationStatusLabel(status: ReservationStatus): string {
  return RESERVATION_STATUS_LABELS[status] ?? status;
}

export function formatReservationDate(value: string | null | undefined): string {
  if (!value) return "—";
  const parsed = new Date(`${value}T00:00:00`);
  if (Number.isNaN(parsed.getTime())) return value;
  return parsed.toLocaleDateString("en-GB", { weekday: "short", day: "2-digit", month: "short", year: "numeric" });
}

export function formatReservationWindow(
  date: string | null | undefined,
  start: string | null | undefined,
  end: string | null | undefined,
): string {
  const day = formatReservationDate(date);
  if (!start || !end) return day;
  return `${day} · ${start.slice(0, 5)}–${end.slice(0, 5)}`;
}

export function formatTimestamp(value: string | null | undefined): string {
  if (!value) return "—";
  const parsed = new Date(value);
  if (Number.isNaN(parsed.getTime())) return value;
  return parsed.toLocaleString("en-GB", {
    day: "2-digit",
    month: "short",
    year: "numeric",
    hour: "2-digit",
    minute: "2-digit",
  });
}

export function todayAsDateInput(): string {
  const now = new Date();
  const offset = now.getTimezoneOffset() * 60_000;
  return new Date(now.getTime() - offset).toISOString().slice(0, 10);
}
