import { useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import LoadingSpinner from "@/components/public/LoadingSpinner";
import api from "@/lib/api";
import { getOrderStatusMeta } from "@/lib/hospitality";

interface ReservationDetail {
  reference: string;
  category_name: string;
  customer_name: string;
  party_size: number;
  starts_at: string;
  status: string;
  seating_area_name: string;
  table_numbers: string[];
  special_requests?: string | null;
}

export default function ReservationStatusPage() {
  const { reference = "" } = useParams();
  const [reservation, setReservation] = useState<ReservationDetail | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    api
      .get<{ data: ReservationDetail }>(`/reservations/${encodeURIComponent(reference)}`)
      .then((res) => setReservation(res.data.data))
      .catch(() => setError("Reservation not found."))
      .finally(() => setLoading(false));
  }, [reference]);

  async function cancelBooking() {
    if (!reservation) return;
    setBusy(true);
    try {
      const res = await api.post<{ data: ReservationDetail }>(`/reservations/${encodeURIComponent(reservation.reference)}/cancel`);
      setReservation(res.data.data);
    } finally {
      setBusy(false);
    }
  }

  const statusMeta = getOrderStatusMeta(reservation?.status);

  return (
    <div className="max-w-3xl mx-auto px-4 py-10 md:py-12">
      {loading && <LoadingSpinner message="Loading reservation..." />}
      {error && (
        <div className="pub-card p-8 text-center">
          <p className="text-sm text-[var(--color-danger)]">{error}</p>
          <Link to="/reservations" className="btn-accent mt-4 inline-flex">Back to Reservations</Link>
        </div>
      )}
      {reservation && (
        <div className="pub-card p-6 md:p-8 shadow-[var(--shadow-sm)] space-y-6">
          <div className="flex flex-wrap items-start justify-between gap-4 border-b border-[var(--color-border)] pb-5">
            <div>
              <p className="text-xs font-bold uppercase tracking-[0.18em] text-[var(--color-accent)]">{reservation.category_name}</p>
              <h1 className="font-display tabular-nums mt-1 text-2xl sm:text-3xl font-extrabold text-[var(--color-text)]">{reservation.reference}</h1>
            </div>
            <span className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-bold uppercase ${statusMeta.badgeClass}`}>
              <span className="h-1.5 w-1.5 rounded-full" style={{ background: statusMeta.dotColor }} />
              {reservation.status}
            </span>
          </div>

          <dl className="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
            <div className="rounded-xl bg-[var(--color-background)] p-3.5 border border-[var(--color-border)]">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Guest</dt>
              <dd className="mt-1 font-bold">{reservation.customer_name}</dd>
            </div>
            <div className="rounded-xl bg-[var(--color-background)] p-3.5 border border-[var(--color-border)]">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Party Size</dt>
              <dd className="mt-1 font-bold">{reservation.party_size} guests</dd>
            </div>
            <div className="rounded-xl bg-[var(--color-background)] p-3.5 border border-[var(--color-border)]">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Date &amp; Time</dt>
              <dd className="mt-1 font-bold">{new Date(reservation.starts_at).toLocaleString()}</dd>
            </div>
            <div className="rounded-xl bg-[var(--color-background)] p-3.5 border border-[var(--color-border)]">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Seating Area</dt>
              <dd className="mt-1 font-bold">{reservation.seating_area_name}</dd>
            </div>
          </dl>

          {reservation.special_requests && (
            <p className="rounded-xl bg-[var(--color-surface-secondary)] p-4 text-sm text-[var(--color-text)]">
              <strong className="font-bold">Notes:</strong> {reservation.special_requests}
            </p>
          )}

          <div className="flex flex-wrap gap-3 pt-2">
            <Link to="/reservations" className="btn-ghost">Book Another Table</Link>
            {reservation.status !== "cancelled" && (
              <button type="button" onClick={cancelBooking} disabled={busy} className="btn-ghost !text-[var(--color-danger)]">
                {busy ? "Cancelling..." : "Cancel Reservation"}
              </button>
            )}
          </div>
        </div>
      )}
    </div>
  );
}
