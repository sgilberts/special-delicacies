import { useState, type FormEvent } from "react";
import { Search } from "lucide-react";
import api from "@/lib/api";
import type { PublicReservation } from "@/types/booking";
import { getOrderStatusMeta } from "@/lib/hospitality";

interface Props {
  onFound?: (reservation: PublicReservation) => void;
}

/**
 * "Check existing booking": a reference on its own is never enough — the
 * contact detail on the booking must match, and the endpoint is rate limited.
 */
export default function ReservationLookup({ onFound }: Props) {
  const [reference, setReference] = useState("");
  const [contact, setContact] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [result, setResult] = useState<PublicReservation | null>(null);

  async function submit(event: FormEvent) {
    event.preventDefault();
    setBusy(true);
    setError("");
    setResult(null);
    try {
      const res = await api.post<{ data: PublicReservation }>("/reservations/lookup", {
        reference: reference.trim(),
        contact: contact.trim(),
      });
      setResult(res.data.data);
      onFound?.(res.data.data);
    } catch (requestError) {
      const message =
        (requestError as { response?: { data?: { message?: string } } })?.response?.data?.message ??
        "We could not find a reservation with those details.";
      setError(message);
    } finally {
      setBusy(false);
    }
  }

  const meta = getOrderStatusMeta(result?.status);

  return (
    <div className="pub-card p-5 space-y-4">
      <div>
        <p className="font-display text-sm font-extrabold text-[var(--color-text)]">Check existing booking</p>
        <p className="mt-1 text-xs leading-relaxed text-[var(--color-text-secondary)]">
          Enter your reservation reference and the email address or telephone number used for the booking.
        </p>
      </div>

      <form onSubmit={submit} className="space-y-3">
        <label className="block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
          Reservation reference
          <input
            required
            value={reference}
            onChange={(event) => setReference(event.target.value)}
            className="pub-input mt-1.5"
            placeholder="RSV-260101-ABC123"
            autoComplete="off"
          />
        </label>
        <label className="block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
          Email or telephone
          <input
            required
            value={contact}
            onChange={(event) => setContact(event.target.value)}
            className="pub-input mt-1.5"
            placeholder="you@example.com or +233 24 400 0000"
            autoComplete="email"
          />
        </label>
        {error && (
          <p role="alert" className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-2.5 text-xs text-rose-700 dark:text-rose-300">
            {error}
          </p>
        )}
        <button type="submit" disabled={busy} className="btn-ghost w-full">
          <Search size={15} /> {busy ? "Checking…" : "Check booking"}
        </button>
      </form>

      {result && (
        <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/60 p-3.5 text-xs space-y-1.5">
          <div className="flex items-center justify-between gap-2">
            <span className="font-mono font-bold text-[var(--color-text)]">{result.reference}</span>
            <span className={`inline-flex items-center gap-1.5 rounded-full border px-2 py-0.5 text-[10px] font-bold uppercase tracking-wider ${meta.badgeClass}`}>
              <span className="h-1.5 w-1.5 rounded-full" style={{ backgroundColor: meta.dotColor }} />
              {result.status_label ?? result.status.replace(/_/g, " ")}
            </span>
          </div>
          <p className="text-[var(--color-text-secondary)]">
            {result.category?.name ?? "Reservation"} · {result.party_size} guests
          </p>
          <p className="text-[var(--color-text-secondary)]">
            {result.starts_at ? new Date(result.starts_at).toLocaleString() : "—"}
          </p>
          {result.next_step && <p className="font-semibold text-[var(--color-text)]">{result.next_step}</p>}
        </div>
      )}
    </div>
  );
}
