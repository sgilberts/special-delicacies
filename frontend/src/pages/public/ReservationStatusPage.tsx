import { useEffect, useMemo, useState, type FormEvent } from "react";
import { Link, useParams } from "react-router-dom";
import { CalendarCheck2, Search } from "lucide-react";
import LoadingSpinner from "@/components/public/LoadingSpinner";
import CopyReference from "@/components/ui/CopyReference";
import api from "@/lib/api";
import { getOrderStatusMeta } from "@/lib/hospitality";
import type { PublicReservation } from "@/types/booking";

const TOKEN_STORE = "special_delicacies_reservation_tokens";

function storedToken(reference: string): string {
  try {
    const stored = JSON.parse(localStorage.getItem(TOKEN_STORE) ?? "{}") as Record<string, string>;
    return stored[reference] ?? "";
  } catch {
    return "";
  }
}

export default function ReservationStatusPage() {
  const { reference = "" } = useParams();
  const token = useMemo(() => storedToken(reference), [reference]);

  const [reservation, setReservation] = useState<PublicReservation | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  const [contact, setContact] = useState("");
  const [lookupBusy, setLookupBusy] = useState(false);
  const [lookupError, setLookupError] = useState("");

  useEffect(() => {
    if (!token) {
      setLoading(false);
      return;
    }
    api
      .get<{ data: PublicReservation }>(`/reservations/${encodeURIComponent(reference)}`, { params: { token } })
      .then((res) => setReservation(res.data.data))
      .catch(() => setError("This reservation could not be opened. Use the form below to look it up with your contact details."))
      .finally(() => setLoading(false));
  }, [reference, token]);

  async function lookup(event: FormEvent) {
    event.preventDefault();
    setLookupBusy(true);
    setLookupError("");
    try {
      const res = await api.post<{ data: PublicReservation }>("/reservations/lookup", {
        reference: reference.trim(),
        contact: contact.trim(),
      });
      setReservation(res.data.data);
      setError("");
    } catch (requestError) {
      setLookupError(
        (requestError as { response?: { data?: { message?: string } } })?.response?.data?.message ??
          "We could not find a reservation with those details.",
      );
    } finally {
      setLookupBusy(false);
    }
  }

  async function cancelBooking() {
    if (!reservation || !token) return;
    setBusy(true);
    try {
      const res = await api.post<{ data: PublicReservation }>(
        `/reservations/${encodeURIComponent(reservation.reference)}/cancel`,
        { access_token: token },
      );
      setReservation(res.data.data);
    } catch (requestError) {
      setLookupError(
        (requestError as { response?: { data?: { message?: string } } })?.response?.data?.message ?? "The reservation could not be cancelled.",
      );
    } finally {
      setBusy(false);
    }
  }

  const statusMeta = getOrderStatusMeta(reservation?.status);
  const areaNames = reservation?.seating_areas?.map((area) => area.name).filter(Boolean).join(", ") ?? reservation?.seating_area?.name ?? "";

  return (
    <div className="mx-auto max-w-3xl px-4 py-10 md:py-12">
      {loading && <LoadingSpinner message="Loading reservation…" />}

      {!loading && !reservation && (
        <div className="space-y-5">
          <div className="pub-card p-6 md:p-8 space-y-3">
            <p className="text-xs font-bold uppercase tracking-[0.18em] text-[var(--color-accent)]">Reservation lookup</p>
            <h1 className="font-display text-2xl font-extrabold text-[var(--color-text)]">Check your booking</h1>
            <p className="text-sm text-[var(--color-text-secondary)]">
              {error || "Enter the reference we sent you together with the email address or telephone number on the booking."}
            </p>
            <p className="select-all font-mono text-sm font-bold text-[var(--color-text)]">{reference}</p>
            <form onSubmit={lookup} className="space-y-3 pt-1">
              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                Email or telephone
                <input required value={contact} onChange={(event) => setContact(event.target.value)} className="pub-input mt-1.5" placeholder="you@example.com" />
              </label>
              {lookupError && <p role="alert" className="text-xs font-semibold text-[var(--color-danger)]">{lookupError}</p>}
              <button type="submit" disabled={lookupBusy} className="btn-accent">
                <Search size={16} /> {lookupBusy ? "Checking…" : "Check booking"}
              </button>
            </form>
          </div>
          <Link to="/reservations" className="btn-ghost inline-flex">Back to reservations</Link>
        </div>
      )}

      {reservation && (
        <div className="pub-card space-y-6 p-6 shadow-[var(--shadow-sm)] md:p-8">
          <div className="flex flex-wrap items-start justify-between gap-4 border-b border-[var(--color-border)] pb-5">
            <div>
              <p className="text-xs font-bold uppercase tracking-[0.18em] text-[var(--color-accent)]">
                {reservation.category?.name ?? "Reservation"}
              </p>
              <h1 className="mt-1 font-display text-2xl font-extrabold tabular-nums text-[var(--color-text)] sm:text-3xl">{reservation.reference}</h1>
              <div className="mt-2">
                <CopyReference value={reservation.reference} label="Copy reference" />
              </div>
            </div>
            <span className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-bold uppercase ${statusMeta.badgeClass}`}>
              <span className="h-1.5 w-1.5 rounded-full" style={{ background: statusMeta.dotColor }} />
              {reservation.status_label ?? reservation.status.replace(/_/g, " ")}
            </span>
          </div>

          {reservation.next_step && (
            <p className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)] p-3.5 text-sm font-semibold text-[var(--color-text)]">
              {reservation.next_step}
            </p>
          )}

          <dl className="grid grid-cols-1 gap-4 text-sm sm:grid-cols-2">
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Guest</dt>
              <dd className="mt-1 font-bold">{reservation.contact?.name ?? "—"}</dd>
            </div>
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Party size</dt>
              <dd className="mt-1 font-bold">{reservation.party_size} guests</dd>
            </div>
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Date &amp; time</dt>
              <dd className="mt-1 font-bold">
                {reservation.starts_at ? new Date(reservation.starts_at).toLocaleString() : "—"}
                {reservation.ends_at ? ` – ${new Date(reservation.ends_at).toLocaleTimeString()}` : ""}
              </dd>
            </div>
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Allocated</dt>
              <dd className="mt-1 font-bold">
                {areaNames ||
                  reservation.tables?.map((table) => table.display_name).filter(Boolean).join(", ") ||
                  (reservation.resource_mode === "venue" ? "Whole venue" : "—")}
              </dd>
            </div>
          </dl>

          {reservation.special_requests && (
            <p className="rounded-xl bg-[var(--color-surface-secondary)] p-4 text-sm text-[var(--color-text)]">
              <strong className="font-bold">Notes:</strong> {reservation.special_requests}
            </p>
          )}

          {lookupError && <p role="alert" className="text-xs font-semibold text-[var(--color-danger)]">{lookupError}</p>}

          <div className="flex flex-wrap gap-3 pt-2">
            <Link to="/reservations" className="btn-ghost">
              <CalendarCheck2 size={15} /> Book another
            </Link>
            {reservation.can_cancel && token && (
              <button type="button" onClick={cancelBooking} disabled={busy} className="btn-ghost !text-[var(--color-danger)]">
                {busy ? "Cancelling…" : "Cancel reservation"}
              </button>
            )}
          </div>
        </div>
      )}
    </div>
  );
}
