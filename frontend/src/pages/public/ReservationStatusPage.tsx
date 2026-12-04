import { useEffect, useState } from "react";
import { Link, useParams, useSearchParams } from "react-router-dom";
import { AlertCircle, CalendarDays, CheckCircle2, Clock, Users } from "lucide-react";
import LoadingSpinner from "@/components/public/LoadingSpinner";
import CopyButton from "@/components/ui/CopyButton";
import api from "@/lib/api";
import type { ReservationRecord } from "@/types/reservations";

function statusTone(status: string): string {
  if (["confirmed", "completed"].includes(status)) return "border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300";
  if (["cancelled", "declined", "expired"].includes(status)) return "border-rose-500/30 bg-rose-500/10 text-rose-700 dark:text-rose-300";
  return "border-amber-500/30 bg-amber-500/10 text-amber-700 dark:text-amber-300";
}

function statusMessage(reservation: ReservationRecord): string {
  switch (reservation.status) {
    case "confirmed":
      return "Your booking is confirmed. We look forward to welcoming you.";
    case "awaiting_payment":
      return "Your table is being held. Pay the required deposit to confirm the reservation.";
    case "pending":
      return "Your request has been received and is awaiting review by our team. It is not confirmed yet.";
    case "declined":
      return reservation.decision_reason || "This reservation request was declined. Please contact the restaurant for alternatives.";
    case "cancelled":
      return reservation.cancellation_reason || "This reservation has been cancelled.";
    case "expired":
      return "This reservation hold has expired. Please make a new booking.";
    case "completed":
      return "This reservation has been completed. Thank you for dining with us.";
    default:
      return reservation.next_step || "We have your reservation on file.";
  }
}

export default function ReservationStatusPage() {
  const { reference = "" } = useParams();
  const [params] = useSearchParams();
  const [reservation, setReservation] = useState<ReservationRecord | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  const token = params.get("token")
    || (() => {
      try {
        return sessionStorage.getItem(`sd_reservation_${reference}`) ?? "";
      } catch {
        return "";
      }
    })();

  useEffect(() => {
    if (!token) {
      setLoading(false);
      setError("Open this booking from your confirmation link, or use Check Existing Booking with your reference and phone number.");
      return;
    }
    api.get<{ data: ReservationRecord }>(`/reservations/${encodeURIComponent(reference)}`, { params: { token } })
      .then((res) => setReservation(res.data.data))
      .catch(() => setError("We could not open this reservation. Check the reference or use Check Existing Booking."))
      .finally(() => setLoading(false));
  }, [reference, token]);

  async function cancelBooking() {
    if (!reservation) return;
    setBusy(true);
    try {
      const res = await api.post<{ data: ReservationRecord }>(
        `/reservations/${encodeURIComponent(reservation.reference)}/cancel`,
        { access_token: token },
      );
      setReservation(res.data.data);
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(message || "This reservation could not be cancelled online.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="max-w-3xl mx-auto px-4 py-10 md:py-12">
      {loading && <LoadingSpinner message="Loading reservation..." />}
      {!loading && error && (
        <div className="pub-card p-8 text-center space-y-3">
          <AlertCircle className="mx-auto text-[var(--color-text-secondary)]" size={26} />
          <p className="text-sm text-[var(--color-text-secondary)]">{error}</p>
          <Link to="/reservations" className="btn-accent inline-flex">Back to Reservations</Link>
        </div>
      )}
      {reservation && (
        <div className="pub-card p-6 md:p-8 shadow-[var(--shadow-sm)] space-y-6">
          <div className="flex flex-wrap items-start justify-between gap-4 border-b border-[var(--color-border)] pb-5">
            <div>
              <p className="text-xs font-bold uppercase tracking-[0.18em] text-[var(--color-accent)]">{reservation.category.name}</p>
              <div className="mt-1 flex flex-wrap items-center gap-3">
                <h1 className="font-display tabular-nums text-2xl sm:text-3xl font-extrabold text-[var(--color-text)]">{reservation.reference}</h1>
                <CopyButton value={reservation.reference} label="Copy Reference" />
              </div>
            </div>
            <span className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-bold uppercase ${statusTone(reservation.status)}`}>
              {reservation.status_label}
            </span>
          </div>

          <div className={`flex items-start gap-2.5 rounded-xl border p-4 text-sm ${statusTone(reservation.status)}`}>
            {["confirmed", "completed"].includes(reservation.status)
              ? <CheckCircle2 size={18} className="mt-0.5 shrink-0" />
              : <Clock size={18} className="mt-0.5 shrink-0" />}
            <p>{statusMessage(reservation)}</p>
          </div>

          <dl className="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
            <div className="rounded-xl bg-[var(--color-background)] p-3.5 border border-[var(--color-border)]">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Guest</dt>
              <dd className="mt-1 font-bold">{reservation.contact.name}</dd>
            </div>
            <div className="rounded-xl bg-[var(--color-background)] p-3.5 border border-[var(--color-border)]">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Party Size</dt>
              <dd className="mt-1 flex items-center gap-1.5 font-bold"><Users size={14} /> {reservation.party_size} guests</dd>
            </div>
            <div className="rounded-xl bg-[var(--color-background)] p-3.5 border border-[var(--color-border)]">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Date &amp; Time</dt>
              <dd className="mt-1 flex items-center gap-1.5 font-bold">
                <CalendarDays size={14} />
                {new Date(reservation.starts_at).toLocaleString()} – {new Date(reservation.ends_at).toLocaleTimeString()}
              </dd>
            </div>
            <div className="rounded-xl bg-[var(--color-background)] p-3.5 border border-[var(--color-border)]">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                {reservation.resource_mode === "venue" ? "Booking" : reservation.resource_mode === "table" ? "Tables" : "Seating Areas"}
              </dt>
              <dd className="mt-1 font-bold">
                {reservation.resource_mode === "venue"
                  ? "Whole venue"
                  : reservation.resource_mode === "table"
                    ? reservation.tables.map((table) => table.display_name).filter(Boolean).join(", ") || "Allocated by the restaurant"
                    : reservation.seating_areas?.map((area) => area.name).filter(Boolean).join(", ") || "Allocated by the restaurant"}
              </dd>
            </div>
          </dl>

          <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-[var(--color-border)] p-3.5 text-sm">
            <span className="font-semibold text-[var(--color-text)]">Payment</span>
            <span className="text-[var(--color-text-secondary)]">{reservation.payment_status_label}</span>
          </div>

          {reservation.special_requests && (
            <p className="rounded-xl bg-[var(--color-surface-secondary)] p-4 text-sm text-[var(--color-text)]">
              <strong className="font-bold">Notes:</strong> {reservation.special_requests}
            </p>
          )}

          <div className="flex flex-wrap gap-3 pt-2">
            <Link to="/reservations" className="btn-ghost">Book Another</Link>
            {reservation.can_cancel && ["pending", "awaiting_payment", "confirmed"].includes(reservation.status) && (
              <button type="button" onClick={() => void cancelBooking()} disabled={busy} className="btn-ghost !text-[var(--color-danger)]">
                {busy ? "Cancelling..." : "Cancel Reservation"}
              </button>
            )}
          </div>
        </div>
      )}
    </div>
  );
}
