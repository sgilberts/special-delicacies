import { useMemo, useState } from "react";
import { ChevronLeft, ChevronRight } from "lucide-react";
import type { CalendarStatus, VenueCalendar } from "@/types/booking";

const STATUS_STYLES: Record<CalendarStatus, string> = {
  available: "border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300",
  partially_booked: "border-amber-500/40 bg-amber-500/15 text-amber-700 dark:text-amber-300",
  booked: "border-rose-500/40 bg-rose-500/15 text-rose-700 dark:text-rose-300",
  past: "border-[var(--color-border)] bg-[var(--color-surface-secondary)]/40 text-[var(--color-text-secondary)] opacity-60",
};

const LEGEND: { status: CalendarStatus; label: string }[] = [
  { status: "available", label: "Available" },
  { status: "partially_booked", label: "Partly booked" },
  { status: "booked", label: "Fully booked" },
  { status: "past", label: "Past" },
];

const WEEKDAYS = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"];

function monthKey(date: string): string {
  return date.slice(0, 7);
}

interface Props {
  calendar: VenueCalendar | null;
  selectedDate: string;
  onSelect: (date: string) => void;
  loading?: boolean;
  error?: string;
}

/** Whole-venue availability calendar with distinct booked/partial/available states. */
export default function VenueCalendar({ calendar, selectedDate, onSelect, loading = false, error }: Props) {
  const byDate = useMemo(() => {
    const map = new Map<string, { status: CalendarStatus; count: number }>();
    for (const entry of calendar?.dates ?? []) {
      map.set(entry.date, { status: entry.status, count: entry.bookings.length });
    }
    return map;
  }, [calendar]);

  const [month, setMonth] = useState(() => monthKey(selectedDate || new Date().toISOString().slice(0, 10)));
  const [year, monthIndex] = month.split("-").map(Number);
  const firstOfMonth = new Date(Date.UTC(year, monthIndex - 1, 1));
  const daysInMonth = new Date(Date.UTC(year, monthIndex, 0)).getUTCDate();
  const offset = (firstOfMonth.getUTCDay() + 6) % 7; // Monday-first grid
  const monthLabel = firstOfMonth.toLocaleDateString(undefined, { month: "long", year: "numeric", timeZone: "UTC" });

  const availableMonths = useMemo(() => {
    const set = new Set<string>();
    for (const entry of calendar?.dates ?? []) set.add(monthKey(entry.date));
    return set;
  }, [calendar]);

  function shiftMonth(delta: number) {
    const next = new Date(Date.UTC(year, monthIndex - 1 + delta, 1));
    setMonth(next.toISOString().slice(0, 7));
  }

  function dayKey(day: number): string {
    return `${month}-${String(day).padStart(2, "0")}`;
  }

  return (
    <div className="space-y-3">
      <div className="flex items-center justify-between gap-2">
        <button
          type="button"
          onClick={() => shiftMonth(-1)}
          disabled={!availableMonths.has(monthKey(new Date(Date.UTC(year, monthIndex - 2, 1)).toISOString().slice(0, 7)))}
          className="grid h-8 w-8 place-items-center rounded-lg border border-[var(--color-border)] disabled:opacity-40"
          aria-label="Previous month"
        >
          <ChevronLeft size={16} />
        </button>
        <p className="font-display text-sm font-extrabold text-[var(--color-text)]">{monthLabel}</p>
        <button
          type="button"
          onClick={() => shiftMonth(1)}
          disabled={!availableMonths.has(monthKey(new Date(Date.UTC(year, monthIndex, 1)).toISOString().slice(0, 7)))}
          className="grid h-8 w-8 place-items-center rounded-lg border border-[var(--color-border)] disabled:opacity-40"
          aria-label="Next month"
        >
          <ChevronRight size={16} />
        </button>
      </div>

      {error && <p className="text-xs font-semibold text-[var(--color-danger)]">{error}</p>}
      {loading && <p className="text-xs text-[var(--color-text-secondary)]">Loading availability…</p>}

      <div className="grid grid-cols-7 gap-1 text-center text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
        {WEEKDAYS.map((day) => (
          <span key={day}>{day.slice(0, 1)}</span>
        ))}
      </div>

      <div className="grid grid-cols-7 gap-1">
        {Array.from({ length: offset }).map((_, index) => (
          <span key={`pad-${index}`} aria-hidden="true" />
        ))}
        {Array.from({ length: daysInMonth }).map((_, index) => {
          const day = index + 1;
          const date = dayKey(day);
          const entry = byDate.get(date);
          const isSelected = date === selectedDate;
          const status = entry?.status;
          const style = status ? STATUS_STYLES[status] : "border-[var(--color-border)] bg-transparent text-[var(--color-text-secondary)] opacity-40";
          return (
            <button
              key={date}
              type="button"
              onClick={() => onSelect(date)}
              disabled={!entry}
              aria-pressed={isSelected}
              aria-label={`${date}${status ? ` — ${status.replace("_", " ")}` : ""}`}
              className={`relative grid aspect-square place-items-center rounded-lg border text-xs font-bold transition-all ${style} ${
                isSelected ? "ring-2 ring-[var(--color-accent)] ring-offset-1 ring-offset-[var(--color-surface)]" : ""
              }`}
            >
              {day}
              {status === "partially_booked" && (
                <span className="absolute bottom-1 h-1 w-1 rounded-full bg-amber-500" aria-hidden="true" />
              )}
            </button>
          );
        })}
      </div>

      <div className="flex flex-wrap items-center gap-x-3 gap-y-1.5 pt-1 text-[11px] font-semibold text-[var(--color-text-secondary)]">
        {LEGEND.map((item) => (
          <span key={item.status} className="inline-flex items-center gap-1.5">
            <span className={`h-3 w-3 rounded border ${STATUS_STYLES[item.status]}`} aria-hidden="true" />
            {item.label}
          </span>
        ))}
        <span className="inline-flex items-center gap-1.5">
          <span className="h-3 w-3 rounded border border-[var(--color-accent)] ring-2 ring-[var(--color-accent)]" aria-hidden="true" />
          Selected
        </span>
      </div>
    </div>
  );
}
