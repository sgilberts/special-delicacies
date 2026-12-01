import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import customerApi from "@/lib/customerApi";
import type { ReservationRecord } from "@/types/reservations";

export default function CustomerReservationsPage() {
  const [reservations, setReservations] = useState<ReservationRecord[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    document.title = "My reservations | Special Delicacies";
    customerApi.get<{ data: ReservationRecord[] }>("/customer/reservations")
      .then((response) => setReservations(response.data.data))
      .catch(() => setError("We could not load your reservations. Please sign in again."))
      .finally(() => setLoading(false));
  }, []);

  return (
    <main className="mx-auto max-w-4xl space-y-5 px-4 py-8 sm:px-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <Link to="/account" className="text-sm font-semibold text-[var(--color-accent)]">← Your account</Link>
          <h1 className="mt-2 text-2xl font-bold text-[var(--color-text)]">My reservations</h1>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Upcoming bookings, deposits and reservation history.</p>
        </div>
        <Link to="/reservations" className="inline-flex min-h-11 items-center rounded-xl bg-[var(--color-accent)] px-4 text-sm font-semibold text-white no-underline">New reservation</Link>
      </div>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}
      {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading your reservations…</p>}
      {!loading && !error && reservations.length === 0 && (
        <p className="rounded-xl border bg-[var(--color-surface)] p-5 text-sm text-[var(--color-text-secondary)]" style={{ borderColor: "var(--color-border)" }}>
          You have no reservations yet. <Link to="/reservations" className="font-semibold text-[var(--color-accent)]">Reserve a table</Link>.
        </p>
      )}

      <div className="space-y-3">
        {reservations.map((reservation) => (
          <Link key={reservation.reference} to={`/account/reservations/${reservation.reference}`} className="grid gap-2 rounded-xl border bg-[var(--color-surface)] p-4 text-[var(--color-text)] no-underline hover:border-[var(--color-accent)] sm:grid-cols-[1fr_auto] sm:items-center" style={{ borderColor: "var(--color-border)" }}>
            <div>
              <h2 className="font-bold">{reservation.category.name} · {reservation.reference}</h2>
              <p className="text-sm text-[var(--color-text-secondary)]">
                {new Date(reservation.starts_at).toLocaleString("en-GB", { weekday: "short", day: "2-digit", month: "short", hour: "2-digit", minute: "2-digit" })}
                {reservation.is_multi_day ? ` → ${new Date(reservation.ends_at).toLocaleString("en-GB", { day: "2-digit", month: "short", hour: "2-digit", minute: "2-digit" })}` : ""}
                {" · "}{reservation.party_size} guests
              </p>
            </div>
            <div className="text-sm sm:text-right">
              <span className="block font-semibold">{reservation.status_label}</span>
              <span className="text-xs text-[var(--color-text-secondary)]">{reservation.payment_status_label}</span>
            </div>
          </Link>
        ))}
      </div>
    </main>
  );
}
