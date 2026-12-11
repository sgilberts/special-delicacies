import { motion, useReducedMotion } from "framer-motion";
import { ChevronLeft, ChevronRight } from "lucide-react";
import { SD_SPRING } from "@/components/ui/MotionPrimitives";

export type VenueDateStatus = "available" | "partially_booked" | "fully_booked";

export interface VenueDayPeriod {
  start_time: string;
  end_time: string;
}

export interface VenueDayResult {
  date: string;
  capacity: number;
  opening_hours: { open: string; close: string } | null;
  occupied: VenueDayPeriod[];
  available: VenueDayPeriod[] | null;
  note: string | null;
}

const WEEKDAYS = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"];

function dateKey(date: Date): string {
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, "0");
  const day = String(date.getDate()).padStart(2, "0");
  return `${year}-${month}-${day}`;
}

function startOfMonth(date: Date): Date {
  return new Date(date.getFullYear(), date.getMonth(), 1);
}

export default function VenueCalendar({
  month,
  onMonthChange,
  dates,
  selectedDate,
  onSelect,
  loading,
}: {
  month: Date;
  onMonthChange: (next: Date) => void;
  dates: Record<string, { status: VenueDateStatus; booking_count: number }>;
  selectedDate: string;
  onSelect: (date: string) => void;
  loading: boolean;
}) {
  const reduce = useReducedMotion();
  const first = startOfMonth(month);
  const daysInMonth = new Date(month.getFullYear(), month.getMonth() + 1, 0).getDate();
  const leading = (first.getDay() + 6) % 7; // Monday-first grid
  const today = dateKey(new Date());

  const cells: Array<Date | null> = [
    ...Array.from({ length: leading }, () => null),
    ...Array.from({ length: daysInMonth }, (_, index) => new Date(month.getFullYear(), month.getMonth(), index + 1)),
  ];

  return (
    <div className="space-y-3">
      <div className="flex items-center justify-between gap-2">
        <button
          type="button"
          onClick={() => onMonthChange(new Date(month.getFullYear(), month.getMonth() - 1, 1))}
          className="grid h-9 w-9 place-items-center rounded-xl border border-[var(--color-border)] text-[var(--color-text)] hover:border-[var(--color-accent)]"
          aria-label="Previous month"
        >
          <ChevronLeft size={16} />
        </button>
        <p className="font-display text-sm font-extrabold text-[var(--color-text)]" aria-live="polite">
          {month.toLocaleDateString(undefined, { month: "long", year: "numeric" })}
          {loading && <span className="ml-2 text-[11px] font-semibold text-[var(--color-text-secondary)]">updating…</span>}
        </p>
        <button
          type="button"
          onClick={() => onMonthChange(new Date(month.getFullYear(), month.getMonth() + 1, 1))}
          className="grid h-9 w-9 place-items-center rounded-xl border border-[var(--color-border)] text-[var(--color-text)] hover:border-[var(--color-accent)]"
          aria-label="Next month"
        >
          <ChevronRight size={16} />
        </button>
      </div>

      <div className="grid grid-cols-7 gap-1 text-center">
        {WEEKDAYS.map((day) => (
          <span key={day} className="py-1 text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
            {day}
          </span>
        ))}
        {cells.map((date, index) => {
          if (!date) return <span key={`blank-${index}`} />;
          const key = dateKey(date);
          const status = dates[key]?.status;
          const isPast = key < today;
          const isSelected = key === selectedDate;
          const isToday = key === today;
          const statusClass = status === "fully_booked"
            ? "border-rose-500/40 bg-rose-500/10 text-rose-700 dark:text-rose-300"
            : status === "partially_booked"
              ? "border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-300"
              : status === "available"
                ? "border-emerald-500/30 bg-emerald-500/5 text-emerald-700 dark:text-emerald-300"
                : "border-[var(--color-border)] text-[var(--color-text)]";
          return (
            <motion.button
              key={key}
              type="button"
              disabled={isPast}
              whileTap={reduce || isPast ? undefined : { scale: 0.93 }}
              transition={SD_SPRING}
              onClick={() => onSelect(key)}
              aria-pressed={isSelected}
              aria-label={`${date.toLocaleDateString()}${status ? ` — ${status.replace(/_/g, " ")}` : ""}`}
              className={`relative min-h-[42px] rounded-lg border text-xs font-bold transition-all ${statusClass} ${
                isSelected ? "ring-2 ring-[var(--color-accent)] ring-offset-1 ring-offset-[var(--color-surface)]" : ""
              } ${isPast ? "cursor-not-allowed opacity-35" : "hover:border-[var(--color-accent)]"} ${
                isToday && !isSelected ? "underline decoration-[var(--color-accent)] decoration-2 underline-offset-2" : ""
              }`}
            >
              {date.getDate()}
              {status === "partially_booked" && (
                <span className="absolute inset-x-0 bottom-1 mx-auto h-1 w-1 rounded-full bg-amber-500" />
              )}
              {status === "fully_booked" && (
                <span className="absolute inset-x-0 bottom-1 mx-auto h-1 w-1 rounded-full bg-rose-500" />
              )}
            </motion.button>
          );
        })}
      </div>

      <ul className="flex flex-wrap gap-x-4 gap-y-1.5 text-[11px] font-semibold text-[var(--color-text-secondary)]">
        <li className="flex items-center gap-1.5"><span className="h-2.5 w-2.5 rounded-sm border border-emerald-500/40 bg-emerald-500/10" /> Available</li>
        <li className="flex items-center gap-1.5"><span className="h-2.5 w-2.5 rounded-sm border border-amber-500/40 bg-amber-500/10" /> Partially occupied</li>
        <li className="flex items-center gap-1.5"><span className="h-2.5 w-2.5 rounded-sm border border-rose-500/40 bg-rose-500/10" /> Fully booked</li>
        <li className="flex items-center gap-1.5"><span className="h-2.5 w-2.5 rounded-sm border-2 border-[var(--color-accent)]" /> Selected</li>
        <li className="flex items-center gap-1.5"><span className="h-2.5 w-2.5 rounded-sm border border-[var(--color-border)] opacity-40" /> Past</li>
      </ul>
    </div>
  );
}

export function VenueDayPeriods({ day, loading }: { day: VenueDayResult | null; loading: boolean }) {
  if (loading) {
    return <p className="text-xs text-[var(--color-text-secondary)]">Loading occupied periods…</p>;
  }
  if (!day) {
    return <p className="text-xs text-[var(--color-text-secondary)]">Select a date to see its occupied and available periods.</p>;
  }

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="font-display text-sm font-extrabold text-[var(--color-text)]">
          {new Date(`${day.date}T12:00:00`).toLocaleDateString(undefined, { weekday: "long", day: "numeric", month: "long" })}
        </p>
        {day.capacity > 0 && (
          <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
            Capacity {day.capacity} guests
          </p>
        )}
      </div>

      {day.opening_hours && (
        <p className="text-[11px] font-semibold text-[var(--color-text-secondary)]">
          Operating hours {day.opening_hours.open}–{day.opening_hours.close}
        </p>
      )}

      {day.occupied.length === 0 && (day.available === null || day.available.length > 0) ? (
        <p className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-xs font-semibold text-emerald-700 dark:text-emerald-300">
          No whole-venue bookings occupy this date yet.
        </p>
      ) : null}

      <div className="overflow-hidden rounded-xl border border-[var(--color-border)]">
        <table className="w-full text-left text-xs">
          <thead className="bg-[var(--color-surface-secondary)] text-[10px] uppercase tracking-wider text-[var(--color-text-secondary)]">
            <tr>
              <th className="px-3 py-2 font-bold">Time</th>
              <th className="px-3 py-2 font-bold">Availability</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-[var(--color-border)]">
            {day.occupied.map((period) => (
              <tr key={`occupied-${period.start_time}-${period.end_time}`}>
                <td className="px-3 py-2 font-mono">{period.start_time} – {period.end_time}</td>
                <td className="px-3 py-2">
                  <span className="rounded-full border border-rose-500/30 bg-rose-500/10 px-2 py-0.5 font-bold text-rose-700 dark:text-rose-300">Booked</span>
                </td>
              </tr>
            ))}
            {(day.available ?? []).map((period) => (
              <tr key={`available-${period.start_time}-${period.end_time}`}>
                <td className="px-3 py-2 font-mono">{period.start_time} – {period.end_time}</td>
                <td className="px-3 py-2">
                  <span className="rounded-full border border-emerald-500/30 bg-emerald-500/10 px-2 py-0.5 font-bold text-emerald-700 dark:text-emerald-300">Available</span>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      {day.note && <p className="text-[11px] leading-relaxed text-[var(--color-text-secondary)]">{day.note}</p>}
    </div>
  );
}
