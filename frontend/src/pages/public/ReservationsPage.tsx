import { useEffect, useMemo, useRef, useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { CalendarDays, Clock, Loader2, MapPin, Users, UtensilsCrossed } from "lucide-react";
import customerApi from "@/lib/customerApi";
import type { AvailabilityResult, ReservationConfig, ReservationCategoryConfig } from "@/types/reservations";

type CategoryCode = "table" | "seating_area" | "whole_venue";

const categoryLabels: Record<CategoryCode, string> = {
  table: "Table reservation",
  seating_area: "Seating area",
  whole_venue: "Whole venue",
};

function todayPlus(days: number): string {
  const date = new Date();
  date.setDate(date.getDate() + days);
  return date.toISOString().slice(0, 10);
}

function addMinutes(time: string, minutes: number): string {
  const [h, m] = time.split(":").map(Number);
  const total = h * 60 + m + minutes;
  return `${String(Math.floor(total / 60) % 24).padStart(2, "0")}:${String(total % 60).padStart(2, "0")}`;
}

/** Approved booking lengths: 1 hour up to the 24-hour ceiling. */
const DURATION_OPTIONS = [60, 90, 120, 180, 240, 360, 480, 720, 1440];

function durationLabel(minutes: number): string {
  const hours = minutes / 60;
  return `${hours} hour${hours === 1 ? "" : "s"}`;
}

export default function ReservationsPage() {
  const navigate = useNavigate();
  const idempotencyKey = useRef<string>(
    typeof crypto !== "undefined" && "randomUUID" in crypto ? crypto.randomUUID() : `res-${Date.now()}`,
  );

  const [config, setConfig] = useState<ReservationConfig | null>(null);
  const [configError, setConfigError] = useState("");
  const [category, setCategory] = useState<CategoryCode>("table");
  const [date, setDate] = useState(todayPlus(1));
  const [startTime, setStartTime] = useState("18:00");
  const [duration, setDuration] = useState(120);
  const [endDate, setEndDate] = useState(todayPlus(1));
  const [venueEndTime, setVenueEndTime] = useState("23:00");
  const [partySize, setPartySize] = useState(2);
  const [areaId, setAreaId] = useState<string>("");
  const [contactName, setContactName] = useState("");
  const [contactPhone, setContactPhone] = useState("");
  const [contactEmail, setContactEmail] = useState("");
  const [specialRequests, setSpecialRequests] = useState("");

  const [availability, setAvailability] = useState<AvailabilityResult | null>(null);
  const [checking, setChecking] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [selectedTables, setSelectedTables] = useState<number[]>([]);
  const [selectedArea, setSelectedArea] = useState<number | null>(null);

  useEffect(() => {
    document.title = "Reserve a table | Special Delicacies";
    customerApi.get<{ data: ReservationConfig }>("/reservations/config")
      .then((response) => setConfig(response.data.data))
      .catch(() => setConfigError("We could not load the reservation options. Please try again shortly."));
  }, []);

  const categoryConfig: ReservationCategoryConfig | undefined = useMemo(() => {
    const code: CategoryCode = category === "whole_venue" ? "whole_venue" : category;
    return config?.categories.find((item) => item.code === code);
  }, [config, category]);

  const endTime = category === "whole_venue" ? venueEndTime : addMinutes(startTime, duration);

  const resetSelection = () => {
    setAvailability(null);
    setSelectedTables([]);
    setSelectedArea(null);
    setError("");
    setNotice("");
  };

  // The duration ceiling is 24 hours, but a table or seating-area booking is a
  // single service day: an end time that would fall on the next date is not a
  // supported slot, so say so instead of sending a request that cannot succeed.
  const endsBeforeMidnight = category === "whole_venue" || endTime > startTime;
  const midnightMessage =
    "A table or seating-area booking must end before midnight. Choose a shorter duration, or book the whole venue for longer events.";

  const checkAvailability = async () => {
    if (!endsBeforeMidnight) {
      setError(midnightMessage);
      return;
    }
    setChecking(true);
    setError("");
    setNotice("");
    setSelectedTables([]);
    setSelectedArea(null);
    try {
      const { data } = await customerApi.get<{ data: AvailabilityResult }>("/reservations/availability", {
        params: {
          date,
          start_time: startTime,
          end_time: endTime,
          party_size: partySize,
          reservation_category: category,
          ...(areaId ? { seating_area_id: Number(areaId) } : {}),
        },
      });
      setAvailability(data.data);
      if (category === "whole_venue" && !data.data.venue.available) {
        setNotice("The whole venue is not available for that period. Please try different dates.");
      }
      if (category === "table" && data.data.suggestions.length === 0) {
        setNotice("No single table combination is free for that party size. Try another time or ask our team for help.");
      }
    } catch (err: unknown) {
      const e = err as { response?: { data?: { message?: string } } };
      setError(e?.response?.data?.message || "We could not check availability. Please try again.");
    } finally {
      setChecking(false);
    }
  };

  const toggleTable = (id: number) => {
    setSelectedTables((current) => (current.includes(id) ? current.filter((value) => value !== id) : [...current, id]));
  };

  const selectionValid = (() => {
    if (!availability) return false;
    if (category === "whole_venue") return availability.venue.available;
    if (category === "seating_area") return selectedArea !== null;
    return selectedTables.length > 0;
  })();

  const selectedCapacity = useMemo(() => {
    if (!availability) return 0;
    return availability.tables
      .filter((table) => selectedTables.includes(table.id))
      .reduce((sum, table) => sum + table.capacity, 0);
  }, [availability, selectedTables]);

  const submit = async (event: React.FormEvent) => {
    event.preventDefault();
    if (!selectionValid) {
      setError("Choose an available table, seating area or the venue before continuing.");
      return;
    }
    if (!endsBeforeMidnight) {
      setError(midnightMessage);
      return;
    }
    setSubmitting(true);
    setError("");
    try {
      const payload: Record<string, unknown> = {
        reservation_category: category,
        date,
        start_time: startTime,
        end_time: endTime,
        party_size: partySize,
        contact_name: contactName.trim(),
        contact_phone: contactPhone.trim(),
        contact_email: contactEmail.trim() || undefined,
        special_requests: specialRequests.trim() || undefined,
        idempotency_key: idempotencyKey.current,
      };
      if (category === "table") payload.table_ids = selectedTables;
      if (category === "seating_area") payload.seating_area_id = selectedArea;
      if (category === "whole_venue") payload.end_date = endDate;

      const { data } = await customerApi.post<{ data: { reference: string; access_token: string | null; status: string } }>(
        "/reservations",
        payload,
      );
      if (data.data.access_token) {
        sessionStorage.setItem(`reservation_token_${data.data.reference}`, data.data.access_token);
      }
      navigate(`/reservations/${data.data.reference}`);
    } catch (err: unknown) {
      const e = err as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } };
      const firstError = e?.response?.data?.errors ? Object.values(e.response.data.errors)[0]?.[0] : undefined;
      setError(firstError || e?.response?.data?.message || "We could not submit the reservation. Please try again.");
      if (e?.response?.data?.message?.includes("no longer available")) {
        setAvailability(null);
      }
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <main className="mx-auto max-w-6xl px-4 py-8 sm:px-6">
      <header className="mb-6">
        <p className="text-xs font-bold uppercase tracking-[0.2em] text-[var(--color-accent)]">Reservations</p>
        <h1 className="mt-1 text-3xl font-extrabold text-[var(--color-text)]">Reserve your table</h1>
        <p className="mt-2 max-w-2xl text-sm text-[var(--color-text-secondary)]">
          Book a table, a private seating area, or the entire restaurant for an event. Availability is confirmed by our team and by the
          deposit shown before you pay.
        </p>
      </header>

      {configError && <p role="alert" className="mb-4 rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{configError}</p>}

      <form onSubmit={submit} className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_360px]">
        <div className="space-y-5">
          <section aria-labelledby="when-heading" className="rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
            <h2 id="when-heading" className="text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">When and how many</h2>

            <fieldset className="mt-4">
              <legend className="text-xs font-semibold text-[var(--color-text-secondary)]">Reservation type</legend>
              <div className="mt-2 grid gap-2 sm:grid-cols-3">
                {(Object.keys(categoryLabels) as CategoryCode[]).map((code) => (
                  <button
                    key={code}
                    type="button"
                    aria-pressed={category === code}
                    onClick={() => { setCategory(code); resetSelection(); }}
                    className={`min-h-11 rounded-xl border px-3 text-sm font-semibold transition-colors ${
                      category === code
                        ? "border-[var(--color-accent)] bg-[var(--color-accent)]/10 text-[var(--color-accent)]"
                        : "border-[var(--color-border)] text-[var(--color-text-secondary)] hover:bg-[var(--color-surface-secondary)]"
                    }`}
                  >
                    {categoryLabels[code]}
                  </button>
                ))}
              </div>
            </fieldset>

            <div className="mt-4 grid gap-4 sm:grid-cols-2">
              <label className="text-sm font-semibold text-[var(--color-text)]">
                <span className="mb-1 flex items-center gap-1.5"><CalendarDays className="h-4 w-4" aria-hidden="true" /> Date</span>
                <input
                  type="date"
                  required
                  min={todayPlus(0)}
                  value={date}
                  onChange={(event) => { setDate(event.target.value); if (category === "whole_venue") setEndDate(event.target.value); resetSelection(); }}
                  className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2.5 text-sm text-[var(--color-text)]"
                />
              </label>

              <label className="text-sm font-semibold text-[var(--color-text)]">
                <span className="mb-1 flex items-center gap-1.5"><Clock className="h-4 w-4" aria-hidden="true" /> Start time</span>
                <input
                  type="time"
                  required
                  value={startTime}
                  onChange={(event) => { setStartTime(event.target.value); resetSelection(); }}
                  className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2.5 text-sm text-[var(--color-text)]"
                />
              </label>

              {category === "whole_venue" ? (
                <>
                  <label className="text-sm font-semibold text-[var(--color-text)]">
                    <span className="mb-1 block">End date</span>
                    <input
                      type="date"
                      required
                      min={date}
                      value={endDate}
                      onChange={(event) => { setEndDate(event.target.value); resetSelection(); }}
                      className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2.5 text-sm text-[var(--color-text)]"
                    />
                  </label>
                  <label className="text-sm font-semibold text-[var(--color-text)]">
                    <span className="mb-1 block">End time</span>
                    <input
                      type="time"
                      required
                      value={venueEndTime}
                      onChange={(event) => { setVenueEndTime(event.target.value); resetSelection(); }}
                      className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2.5 text-sm text-[var(--color-text)]"
                    />
                  </label>
                </>
              ) : (
                <label className="text-sm font-semibold text-[var(--color-text)]">
                  <span className="mb-1 block">Duration</span>
                  <select
                    value={duration}
                    onChange={(event) => { setDuration(Number(event.target.value)); resetSelection(); }}
                    className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2.5 text-sm text-[var(--color-text)]"
                  >
                    {DURATION_OPTIONS.map((minutes) => (
                      <option key={minutes} value={minutes}>{durationLabel(minutes)}</option>
                    ))}
                  </select>
                </label>
              )}

              <label className="text-sm font-semibold text-[var(--color-text)]">
                <span className="mb-1 flex items-center gap-1.5"><Users className="h-4 w-4" aria-hidden="true" /> Party size</span>
                <input
                  type="number"
                  min={1}
                  max={1000}
                  required
                  value={partySize}
                  onChange={(event) => { setPartySize(Math.max(1, Number(event.target.value))); resetSelection(); }}
                  className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2.5 text-sm text-[var(--color-text)]"
                />
              </label>

              {category !== "whole_venue" && config && config.areas.length > 0 && (
                <label className="text-sm font-semibold text-[var(--color-text)] sm:col-span-2">
                  <span className="mb-1 flex items-center gap-1.5"><MapPin className="h-4 w-4" aria-hidden="true" /> Seating preference (optional)</span>
                  <select
                    value={areaId}
                    onChange={(event) => { setAreaId(event.target.value); resetSelection(); }}
                    className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2.5 text-sm text-[var(--color-text)]"
                  >
                    <option value="">Any area</option>
                    {config.areas.map((area) => (
                      <option key={area.id} value={area.id}>{area.name}{area.capacity ? ` · up to ${area.capacity}` : ""}</option>
                    ))}
                  </select>
                </label>
              )}
            </div>

            <button
              type="button"
              onClick={checkAvailability}
              disabled={checking}
              className="mt-4 inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-[var(--color-accent)] px-5 text-sm font-bold text-white disabled:opacity-60"
            >
              {checking && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
              Check availability
            </button>
            {categoryConfig && (
              <p className="mt-3 text-xs text-[var(--color-text-secondary)]">
                {categoryConfig.requires_approval
                  ? "This booking is a request: our team reviews it before it is confirmed."
                  : "Availability is checked again on the server when you submit."}
                {Number(categoryConfig.deposit_percentage) > 0 && ` A ${Number(categoryConfig.deposit_percentage)}% deposit applies.`}
              </p>
            )}
          </section>

          {availability && (
            <section aria-labelledby="available-heading" className="rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
              <h2 id="available-heading" className="text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Available options</h2>

              {category === "whole_venue" && (
                <div className="mt-3 rounded-xl border p-4 text-sm" style={{ borderColor: "var(--color-border)" }}>
                  {availability.venue.available ? (
                    <p className="font-semibold text-[var(--color-success)]">The whole venue is available for the full period.</p>
                  ) : (
                    <p className="font-semibold text-[var(--color-danger)]">The venue is not available for part of that period.</p>
                  )}
                </div>
              )}

              {category === "seating_area" && (
                <div className="mt-3 grid gap-2 sm:grid-cols-2">
                  {availability.areas.map((area) => (
                    <button
                      key={area.id}
                      type="button"
                      disabled={!area.available}
                      aria-pressed={selectedArea === area.id}
                      onClick={() => setSelectedArea(area.id)}
                      className={`min-h-16 rounded-xl border p-3 text-left text-sm disabled:opacity-50 ${
                        selectedArea === area.id
                          ? "border-[var(--color-accent)] bg-[var(--color-accent)]/10"
                          : "border-[var(--color-border)] hover:bg-[var(--color-surface-secondary)]"
                      }`}
                    >
                      <span className="block font-bold text-[var(--color-text)]">{area.name}</span>
                      <span className="text-xs text-[var(--color-text-secondary)]">
                        {area.available ? `${area.available_table_count} of ${area.table_count} tables free` : "Reserved for that period"}
                      </span>
                    </button>
                  ))}
                  {availability.areas.length === 0 && <p className="text-sm text-[var(--color-text-secondary)]">No seating areas are configured yet.</p>}
                </div>
              )}

              {category === "table" && (
                <div className="mt-3 space-y-4">
                  {availability.suggestions.map((suggestion, index) => (
                    <button
                      key={index}
                      type="button"
                      onClick={() => setSelectedTables(suggestion.table_ids)}
                      className="w-full rounded-xl border border-dashed p-3 text-left text-sm hover:border-[var(--color-accent)]"
                      style={{ borderColor: "var(--color-border)" }}
                    >
                      <span className="font-bold text-[var(--color-text)]">Suggested: {suggestion.tables.map((table) => table.display_name).join(" + ")}</span>
                      <span className="ml-2 text-xs text-[var(--color-text-secondary)]">seats {suggestion.capacity}</span>
                    </button>
                  ))}

                  <div className="grid gap-2 sm:grid-cols-3">
                    {availability.tables.map((table) => (
                      <button
                        key={table.id}
                        type="button"
                        disabled={!table.available || !table.area_bookable}
                        aria-pressed={selectedTables.includes(table.id)}
                        onClick={() => toggleTable(table.id)}
                        className={`min-h-14 rounded-xl border p-3 text-left text-sm disabled:opacity-40 ${
                          selectedTables.includes(table.id)
                            ? "border-[var(--color-accent)] bg-[var(--color-accent)]/10"
                            : "border-[var(--color-border)] hover:bg-[var(--color-surface-secondary)]"
                        }`}
                      >
                        <span className="block font-bold text-[var(--color-text)]">{table.display_name}</span>
                        <span className="text-xs text-[var(--color-text-secondary)]">
                          {table.capacity} seats{table.seating_area ? ` · ${table.seating_area}` : ""}
                          {!table.available ? " · reserved" : ""}
                        </span>
                      </button>
                    ))}
                  </div>

                  {selectedTables.length > 0 && (
                    <p aria-live="polite" className={`text-sm font-semibold ${selectedCapacity >= partySize ? "text-[var(--color-success)]" : "text-[var(--color-danger)]"}`}>
                      Selected seats: {selectedCapacity} of {partySize} required.
                    </p>
                  )}
                </div>
              )}
            </section>
          )}
        </div>

        <aside className="space-y-4">
          <section aria-labelledby="contact-heading" className="rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
            <h2 id="contact-heading" className="text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Your details</h2>
            <div className="mt-3 space-y-3">
              <label className="block text-sm font-semibold text-[var(--color-text)]">
                <span className="mb-1 block">Full name</span>
                <input required value={contactName} onChange={(event) => setContactName(event.target.value)} className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2.5 text-sm" />
              </label>
              <label className="block text-sm font-semibold text-[var(--color-text)]">
                <span className="mb-1 block">Phone</span>
                <input required value={contactPhone} onChange={(event) => setContactPhone(event.target.value)} inputMode="tel" className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2.5 text-sm" />
              </label>
              <label className="block text-sm font-semibold text-[var(--color-text)]">
                <span className="mb-1 block">Email (for deposit and updates)</span>
                <input type="email" value={contactEmail} onChange={(event) => setContactEmail(event.target.value)} className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2.5 text-sm" />
              </label>
              <label className="block text-sm font-semibold text-[var(--color-text)]">
                <span className="mb-1 block">Special requests</span>
                <textarea rows={3} value={specialRequests} onChange={(event) => setSpecialRequests(event.target.value)} className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2.5 text-sm" placeholder="Allergies, accessibility, celebration…" />
              </label>
            </div>
          </section>

          <section aria-labelledby="summary-heading" className="rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
            <h2 id="summary-heading" className="text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Summary</h2>
            <dl className="mt-3 space-y-2 text-sm">
              <div className="flex justify-between gap-3"><dt className="text-[var(--color-text-secondary)]">Type</dt><dd className="font-semibold text-[var(--color-text)]">{categoryLabels[category]}</dd></div>
              <div className="flex justify-between gap-3"><dt className="text-[var(--color-text-secondary)]">Date</dt><dd className="font-semibold text-[var(--color-text)]">{date}{category === "whole_venue" && endDate !== date ? ` → ${endDate}` : ""}</dd></div>
              <div className="flex justify-between gap-3"><dt className="text-[var(--color-text-secondary)]">Time</dt><dd className="font-semibold text-[var(--color-text)]">{startTime} – {endTime}</dd></div>
              <div className="flex justify-between gap-3"><dt className="text-[var(--color-text-secondary)]">Guests</dt><dd className="font-semibold text-[var(--color-text)]">{partySize}</dd></div>
              {categoryConfig && (
                <div className="flex justify-between gap-3"><dt className="text-[var(--color-text-secondary)]">Deposit</dt><dd className="font-semibold text-[var(--color-text)]">{Number(categoryConfig.deposit_percentage)}%</dd></div>
              )}
            </dl>

            {notice && <p role="status" className="mt-3 rounded-xl bg-[var(--color-warning)]/10 p-3 text-xs text-[var(--color-warning)]">{notice}</p>}
            {error && <p role="alert" className="mt-3 rounded-xl bg-[var(--color-danger)]/10 p-3 text-xs text-[var(--color-danger)]">{error}</p>}

            <button
              type="submit"
              disabled={!selectionValid || submitting || !contactName.trim() || !contactPhone.trim()}
              className="mt-4 inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-xl bg-[var(--color-accent)] px-4 text-sm font-bold text-white disabled:opacity-50"
            >
              {submitting && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
              {category === "whole_venue" ? "Request venue booking" : "Reserve now"}
            </button>
            <p className="mt-2 text-center text-[11px] text-[var(--color-text-secondary)]">
              Submitting does not confirm a booking that needs a deposit or staff approval.
            </p>
          </section>

          <p className="text-xs text-[var(--color-text-secondary)]">
            <UtensilsCrossed className="mr-1 inline h-3.5 w-3.5" aria-hidden="true" />
            Need a large event? Use the whole-venue request and our team will contact you. You can also{" "}
            <Link to="/catering" className="font-semibold text-[var(--color-accent)]">request catering</Link>.
          </p>
        </aside>
      </form>
    </main>
  );
}
