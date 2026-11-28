import { useState, type FormEvent } from "react";
import { AlertTriangle, CalendarSearch, CheckCircle2, Loader2, RefreshCw, Users, XCircle } from "lucide-react";
import api from "@/lib/api";
import { apiErrorMessage } from "@/lib/apiErrorMessage";
import type { ApiResponse, ReservationAvailabilityResult, Venue } from "@/types/api";

interface VenueAvailabilityPanelProps {
  venues: Venue[];
}

function today(): string {
  const now = new Date();
  const offset = now.getTimezoneOffset() * 60_000;
  return new Date(now.getTime() - offset).toISOString().slice(0, 10);
}

const inputClass =
  "w-full px-3 py-2.5 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] text-sm text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/40";

/**
 * Stage 5.3 — staff availability checker.
 *
 * Read-only: it asks the backend which tables could serve a requested period
 * and shows why the others cannot. It never creates or confirms a reservation.
 */
export default function VenueAvailabilityPanel({ venues }: VenueAvailabilityPanelProps) {
  const [venueId, setVenueId] = useState("");
  const [date, setDate] = useState(today());
  const [startTime, setStartTime] = useState("19:00");
  const [endTime, setEndTime] = useState("21:00");
  const [partySize, setPartySize] = useState("4");

  const [loading, setLoading] = useState(false);
  const [result, setResult] = useState<ReservationAvailabilityResult | null>(null);
  const [validationError, setValidationError] = useState<string | null>(null);
  const [requestError, setRequestError] = useState<string | null>(null);

  const check = async (event: FormEvent) => {
    event.preventDefault();
    setValidationError(null);
    setRequestError(null);

    if (!venueId) {
      setValidationError("Choose a venue to check.");
      return;
    }

    const party = Number(partySize);
    if (!Number.isInteger(party) || party < 1) {
      setValidationError("Party size must be a whole number of at least 1.");
      return;
    }

    if (endTime <= startTime) {
      setValidationError("The end time must be after the start time.");
      return;
    }

    setLoading(true);

    try {
      const response = await api.get<ApiResponse<ReservationAvailabilityResult>>("/admin/reservations/availability", {
        params: {
          venue_id: Number(venueId),
          date,
          start_time: startTime,
          end_time: endTime,
          party_size: party,
        },
      });
      setResult(response.data.data);
    } catch (error: unknown) {
      setResult(null);
      setRequestError(apiErrorMessage(error, "Unable to check availability right now. Please try again."));
    } finally {
      setLoading(false);
    }
  };

  return (
    <section className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5">
      <div className="flex items-center gap-2">
        <CalendarSearch className="w-5 h-5 text-[var(--color-accent)]" />
        <h2 className="font-bold text-[var(--color-text)]">Availability checker</h2>
      </div>
      <p className="text-sm text-[var(--color-text-secondary)] mt-0.5">
        See which tables can serve a requested period. This does not book or hold a reservation.
      </p>

      <form onSubmit={check} className="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-6">
        <label className="flex flex-col gap-1 xl:col-span-2">
          <span className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Venue</span>
          <select value={venueId} onChange={(event) => setVenueId(event.target.value)} className={inputClass}>
            <option value="">Select a venue…</option>
            {venues.map((venue) => (
              <option key={venue.id} value={venue.id}>
                {venue.name}
              </option>
            ))}
          </select>
        </label>

        <label className="flex flex-col gap-1">
          <span className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Date</span>
          <input type="date" value={date} onChange={(event) => setDate(event.target.value)} className={inputClass} />
        </label>

        <label className="flex flex-col gap-1">
          <span className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Start</span>
          <input type="time" value={startTime} onChange={(event) => setStartTime(event.target.value)} className={inputClass} />
        </label>

        <label className="flex flex-col gap-1">
          <span className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">End</span>
          <input type="time" value={endTime} onChange={(event) => setEndTime(event.target.value)} className={inputClass} />
        </label>

        <label className="flex flex-col gap-1">
          <span className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Party size</span>
          <input
            type="number"
            min={1}
            inputMode="numeric"
            value={partySize}
            onChange={(event) => setPartySize(event.target.value)}
            className={inputClass}
          />
        </label>

        <div className="sm:col-span-2 xl:col-span-6 flex flex-wrap items-center gap-3">
          <button
            type="submit"
            disabled={loading}
            className="flex items-center gap-2 px-4 py-2.5 rounded-xl text-sm font-bold text-white transition-all hover:opacity-90 active:scale-95 disabled:opacity-60"
            style={{ background: "var(--color-accent)" }}
          >
            {loading ? <Loader2 className="w-4 h-4 animate-spin" /> : <CalendarSearch className="w-4 h-4" />}
            Check availability
          </button>
          {validationError && <p className="text-sm font-semibold text-[var(--color-danger)]">{validationError}</p>}
        </div>
      </form>

      <div className="mt-5" aria-live="polite">
        {loading && (
          <div className="flex items-center gap-2 py-6 text-sm text-[var(--color-text-secondary)]">
            <Loader2 className="w-4 h-4 animate-spin" /> Checking tables…
          </div>
        )}

        {!loading && requestError && (
          <div className="rounded-xl border border-[var(--color-border)] p-4 text-sm">
            <p className="flex items-center gap-2 font-bold text-[var(--color-danger)]">
              <AlertTriangle className="w-4 h-4" /> Availability could not be checked
            </p>
            <p className="mt-1 text-[var(--color-text-secondary)]">{requestError}</p>
            <button
              type="button"
              onClick={() => {
                setRequestError(null);
              }}
              className="mt-2 flex items-center gap-1.5 text-xs font-bold text-[var(--color-accent)]"
            >
              <RefreshCw className="w-3.5 h-3.5" /> Dismiss and adjust the request
            </button>
          </div>
        )}

        {!loading && !requestError && !result && (
          <p className="text-sm text-[var(--color-text-secondary)]">
            Choose a venue, date, time range and party size, then check availability.
          </p>
        )}

        {!loading && !requestError && result && (
          <div className="space-y-4">
            <div
              className="rounded-xl border p-4"
              style={{ borderColor: "var(--color-border)", background: "var(--color-surface-secondary)" }}
            >
              <p className="flex items-center gap-2 font-bold text-[var(--color-text)]">
                {result.blockers.length > 0 ? (
                  <>
                    <XCircle className="w-4 h-4 text-[var(--color-danger)]" /> Venue unavailable for this period
                  </>
                ) : result.available ? (
                  <>
                    <CheckCircle2 className="w-4 h-4 text-[var(--color-success)]" />
                    {result.counts.eligible} of {result.counts.total} tables available
                  </>
                ) : (
                  <>
                    <XCircle className="w-4 h-4 text-[var(--color-danger)]" /> No table can serve this request
                  </>
                )}
              </p>
              <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
                {result.venue.name} · {result.period.date} · {result.period.start_time}–{result.period.end_time} ·{" "}
                <span className="inline-flex items-center gap-1">
                  <Users className="w-3.5 h-3.5" /> {result.party_size} guests
                </span>
              </p>

              {result.blockers.length > 0 && (
                <ul className="mt-3 space-y-1 text-sm text-[var(--color-text-secondary)]">
                  {result.blockers.map((blocker) => (
                    <li key={blocker.code}>• {blocker.message}</li>
                  ))}
                </ul>
              )}
            </div>

            {result.blockers.length === 0 && result.counts.total === 0 && (
              <div className="text-center py-8 border border-dashed border-[var(--color-border)] rounded-xl">
                <p className="text-sm font-bold text-[var(--color-text)]">No tables configured for this venue</p>
                <p className="text-sm text-[var(--color-text-secondary)]">Add tables to the venue before checking availability.</p>
              </div>
            )}

            {result.eligible_tables.length > 0 && (
              <div>
                <p className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)] mb-2">
                  Available tables
                </p>
                <div className="grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
                  {result.eligible_tables.map((table) => (
                    <div
                      key={table.id}
                      className="rounded-lg border border-[var(--color-border)] p-3 flex items-center justify-between gap-2"
                    >
                      <div>
                        <p className="font-bold text-[var(--color-text)]">Table {table.table_number}</p>
                        <p className="text-xs text-[var(--color-text-secondary)]">
                          {table.table_type ? `${table.table_type} · ` : ""}seats {table.capacity}
                        </p>
                      </div>
                      <CheckCircle2 className="w-4 h-4 shrink-0 text-[var(--color-success)]" />
                    </div>
                  ))}
                </div>
              </div>
            )}

            {result.unavailable_tables.length > 0 && (
              <div>
                <p className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)] mb-2">
                  Unavailable tables
                </p>
                <div className="space-y-2">
                  {result.unavailable_tables.map((table) => (
                    <div key={table.id} className="rounded-lg border border-[var(--color-border)] p-3">
                      <p className="font-bold text-[var(--color-text)]">
                        Table {table.table_number}
                        <span className="ml-2 text-xs font-semibold text-[var(--color-text-secondary)]">
                          seats {table.capacity}
                        </span>
                      </p>
                      <ul className="mt-1 space-y-0.5 text-xs text-[var(--color-text-secondary)]">
                        {table.reasons.map((reason) => (
                          <li key={reason.code}>• {reason.message}</li>
                        ))}
                      </ul>
                    </div>
                  ))}
                </div>
              </div>
            )}
          </div>
        )}
      </div>
    </section>
  );
}
