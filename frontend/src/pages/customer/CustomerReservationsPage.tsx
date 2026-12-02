import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, CalendarPlus, Loader2 } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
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
    <div>
      <PageHeader
        eyebrow="Your account"
        title="My reservations"
        subtitle="Upcoming bookings, deposits and reservation history."
        align="start"
        actions={
          <>
            <Link to="/reservations" className="sd-btn sd-btn--primary">
              <CalendarPlus size={16} aria-hidden="true" /> New reservation
            </Link>
            <Link to="/account" className="sd-btn sd-btn--ghost">
              <ArrowLeft size={15} aria-hidden="true" /> Back to account
            </Link>
          </>
        }
      />

      <div className="sd-container py-8 sm:py-10">
        {error && <p role="alert" className="mb-4 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error}</p>}
        {loading && (
          <p role="status" className="flex items-center gap-2 text-sm text-[var(--color-text-secondary)]">
            <Loader2 size={16} className="animate-spin" aria-hidden="true" /> Loading your reservations…
          </p>
        )}

        {!loading && !error && reservations.length === 0 && (
          <div className="sd-panel text-sm text-[var(--color-text-secondary)]">
            You have no reservations yet.{" "}
            <Link to="/reservations" className="font-semibold text-[var(--color-accent)]">Reserve a table</Link>.
          </div>
        )}

        <div className="grid gap-3">
          {reservations.map((reservation) => (
            <Link
              key={reservation.reference}
              to={`/account/reservations/${reservation.reference}`}
              className="sd-card grid gap-3 p-4 text-[var(--color-text)] no-underline transition-colors hover:border-[var(--color-accent)] sm:grid-cols-[1fr_auto] sm:items-center sm:p-5"
            >
              <div className="min-w-0">
                <h2 className="sd-headline-sm">{reservation.category.name} <span className="font-mono text-xs font-normal text-[var(--color-text-secondary)]">· {reservation.reference}</span></h2>
                <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
                  {new Date(reservation.starts_at).toLocaleString("en-GB", { weekday: "short", day: "2-digit", month: "short", hour: "2-digit", minute: "2-digit" })}
                  {reservation.is_multi_day ? ` → ${new Date(reservation.ends_at).toLocaleString("en-GB", { day: "2-digit", month: "short", hour: "2-digit", minute: "2-digit" })}` : ""}
                  {" · "}{reservation.party_size} guests
                </p>
              </div>
              <div className="flex items-center justify-between gap-3 sm:flex-col sm:items-end sm:gap-1">
                <span className="sd-chip">{reservation.status_label}</span>
                <span className="text-xs text-[var(--color-text-secondary)]">{reservation.payment_status_label}</span>
              </div>
            </Link>
          ))}
        </div>
      </div>
    </div>
  );
}
