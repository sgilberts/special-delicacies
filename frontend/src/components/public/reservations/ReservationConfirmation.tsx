import { Link } from "react-router-dom";
import { CalendarCheck2, CheckCircle2 } from "lucide-react";
import CopyReference from "@/components/ui/CopyReference";

interface Props {
  reference: string;
  message: string;
  status: string;
  startsAt?: string | null;
  partySize?: number;
  onReset: () => void;
}

const STATUS_MESSAGES: Record<string, string> = {
  confirmed: "Your booking is confirmed.",
  awaiting_payment: "Your booking is held — pay the deposit to confirm it.",
  pending: "Your request has been received and is awaiting review.",
};

export default function ReservationConfirmation({ reference, message, status, startsAt, partySize, onReset }: Props) {
  return (
    <div className="pub-card border-emerald-500/30 bg-emerald-500/5 p-6 md:p-8 space-y-5">
      <div className="flex items-start gap-3">
        <span className="grid h-11 w-11 shrink-0 place-items-center rounded-2xl bg-emerald-500/15 text-emerald-600 dark:text-emerald-400">
          <CheckCircle2 size={24} aria-hidden="true" />
        </span>
        <div>
          <h2 className="font-display text-xl font-extrabold text-[var(--color-text)]">Your reservation has been received!</h2>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
            {message || STATUS_MESSAGES[status] || "We have recorded your reservation."}
          </p>
        </div>
      </div>

      <div className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4">
        <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Reservation reference</p>
        <p className="mt-1 select-all font-display text-xl font-extrabold tabular-nums text-[var(--color-text)]">{reference}</p>
        <div className="mt-3">
          <CopyReference value={reference} label="Copy reference" />
        </div>
        <p className="mt-3 text-xs leading-relaxed text-[var(--color-text-secondary)]">
          Please copy and save this reference. You will need it when contacting the restaurant, checking in, or tracking the booking.
        </p>
      </div>

      <dl className="grid grid-cols-1 gap-2 text-sm sm:grid-cols-2">
        {startsAt && (
          <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] p-3">
            <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Date &amp; time</dt>
            <dd className="mt-0.5 font-bold text-[var(--color-text)]">{new Date(startsAt).toLocaleString()}</dd>
          </div>
        )}
        {typeof partySize === "number" && (
          <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] p-3">
            <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Party size</dt>
            <dd className="mt-0.5 font-bold text-[var(--color-text)]">{partySize} guests</dd>
          </div>
        )}
      </dl>

      <div className="flex flex-wrap gap-3">
        <Link to={`/reservations/${encodeURIComponent(reference)}`} className="btn-accent">
          <CalendarCheck2 size={16} /> View booking status
        </Link>
        <button type="button" onClick={onReset} className="btn-ghost">
          Make another reservation
        </button>
      </div>
    </div>
  );
}
