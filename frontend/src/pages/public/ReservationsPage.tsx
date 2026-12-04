import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent } from "react";
import { CalendarDays, Clock, Info, Users, X } from "lucide-react";
import SectionHeading from "@/components/public/SectionHeading";
import ResourcePicker, { type ResourceItem } from "@/components/public/reservations/ResourcePicker";
import VenueCalendar from "@/components/public/reservations/VenueCalendar";
import ReservationLookup from "@/components/public/reservations/ReservationLookup";
import ReservationConfirmation from "@/components/public/reservations/ReservationConfirmation";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import api from "@/lib/api";
import {
  MODE_LABELS,
  type AvailabilityResult,
  type BookingConfig,
  type BookingMode,
  type SeatingAreaOption,
  type VenueCalendar as VenueCalendarData,
  type VenueDay,
} from "@/types/booking";

const TOKEN_STORE = "special_delicacies_reservation_tokens";

function tomorrow(): string {
  return new Date(Date.now() + 86_400_000).toISOString().slice(0, 10);
}

function addMinutes(time: string, minutes: number): string {
  const [hours, mins] = time.split(":").map(Number);
  const total = (hours * 60 + mins + minutes) % (24 * 60);
  return `${String(Math.floor(total / 60)).padStart(2, "0")}:${String(total % 60).padStart(2, "0")}`;
}

function newIdempotencyKey(): string {
  try {
    return crypto.randomUUID();
  } catch {
    return `res-${Date.now()}-${Math.random().toString(36).slice(2)}`;
  }
}

function rememberToken(reference: string, token: string | null | undefined): void {
  if (!token) return;
  try {
    const stored = JSON.parse(localStorage.getItem(TOKEN_STORE) ?? "{}") as Record<string, string>;
    stored[reference] = token;
    localStorage.setItem(TOKEN_STORE, JSON.stringify(stored));
  } catch {
    // Storage is a convenience only; the reference remains the primary key.
  }
}

function formatPeriod(iso: string): string {
  return new Date(iso).toLocaleTimeString(undefined, { hour: "2-digit", minute: "2-digit" });
}

const MODES: BookingMode[] = ["table", "seating_area", "whole_venue"];

export default function ReservationsPage() {
  const { content } = useRestaurantContent();

  const [config, setConfig] = useState<BookingConfig | null>(null);
  const [configError, setConfigError] = useState("");
  const [mode, setMode] = useState<BookingMode>("table");

  const [selectedTables, setSelectedTables] = useState<number[]>([]);
  const [selectedAreas, setSelectedAreas] = useState<number[]>([]);
  const [preview, setPreview] = useState<SeatingAreaOption | null>(null);

  const [date, setDate] = useState(tomorrow);
  const [startTime, setStartTime] = useState("19:00");
  const [endTime, setEndTime] = useState("20:00");
  const [partySize, setPartySize] = useState(2);

  const [name, setName] = useState("");
  const [email, setEmail] = useState("");
  const [phone, setPhone] = useState("");
  const [requests, setRequests] = useState("");

  const [availability, setAvailability] = useState<AvailabilityResult | null>(null);
  const [venueCalendar, setVenueCalendar] = useState<VenueCalendarData | null>(null);
  const [venueDay, setVenueDay] = useState<VenueDay | null>(null);
  const [venueLoading, setVenueLoading] = useState(false);

  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState("");
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});
  const [confirmation, setConfirmation] = useState<{ reference: string; message: string; status: string; startsAt: string | null; partySize: number } | null>(null);

  const idempotencyKey = useRef(newIdempotencyKey());

  // 1: configuration (areas, tables, venue capacity, booking policy)
  useEffect(() => {
    api
      .get<{ data: BookingConfig }>("/reservations/config")
      .then((res) => {
        setConfig(res.data.data);
        const minimum = res.data.data.policy?.min_duration_minutes ?? 60;
        setEndTime(addMinutes("19:00", minimum));
      })
      .catch(() => setConfigError("We could not load the booking options. Please refresh the page."));
  }, []);

  const policy = config?.policy;
  const venue = config?.venue;

  // 2: live availability for tables and seating areas
  const loadAvailability = useCallback(async () => {
    if (!config || mode === "whole_venue") return;
    if (!date || !startTime || !endTime) return;
    try {
      const res = await api.get<{ data: AvailabilityResult }>("/reservations/availability", {
        params: {
          date,
          start_time: startTime,
          end_time: endTime,
          party_size: Math.max(1, partySize),
          reservation_category: mode,
        },
      });
      setAvailability(res.data.data);
    } catch {
      setAvailability(null);
    }
  }, [config, mode, date, startTime, endTime, partySize]);

  useEffect(() => {
    const timer = window.setTimeout(() => void loadAvailability(), 400);
    return () => window.clearTimeout(timer);
  }, [loadAvailability]);

  // 3: whole-venue calendar, then the occupied/available periods of the chosen date
  const loadCalendar = useCallback(async () => {
    setVenueLoading(true);
    try {
      const from = new Date().toISOString().slice(0, 10);
      const res = await api.get<{ data: VenueCalendarData }>("/reservations/venue-calendar", { params: { from } });
      setVenueCalendar(res.data.data);
    } catch {
      setVenueCalendar(null);
    } finally {
      setVenueLoading(false);
    }
  }, []);

  useEffect(() => {
    if (mode !== "whole_venue") return;
    void loadCalendar();
  }, [mode, loadCalendar]);

  useEffect(() => {
    if (mode !== "whole_venue" || !date) return;
    let active = true;
    setVenueLoading(true);
    api
      .get<{ data: VenueDay }>("/reservations/venue-day", { params: { date } })
      .then((res) => {
        if (active) setVenueDay(res.data.data);
      })
      .catch(() => {
        if (active) setVenueDay(null);
      })
      .finally(() => {
        if (active) setVenueLoading(false);
      });
    return () => {
      active = false;
    };
  }, [mode, date, venueCalendar]);

  const unavailableTables = useMemo(() => {
    const map = new Set<number>();
    for (const table of availability?.tables ?? []) if (!table.available) map.add(table.id);
    return map;
  }, [availability]);

  const unavailableAreas = useMemo(() => {
    const map = new Set<number>();
    for (const area of availability?.areas ?? []) if (!area.available) map.add(area.id);
    return map;
  }, [availability]);

  const tableItems: ResourceItem[] = useMemo(
    () =>
      (config?.tables ?? []).map((table) => ({
        id: table.id,
        name: table.display_name,
        description: table.description ?? null,
        capacity: table.capacity,
        meta: table.seating_area ? table.seating_area : "Dining room",
        image_url: config?.areas.find((area) => area.id === table.seating_area_id)?.image_url ?? null,
        unavailable: unavailableTables.has(table.id),
      })),
    [config, unavailableTables],
  );

  const areaItems: ResourceItem[] = useMemo(
    () =>
      (config?.areas ?? []).map((area) => ({
        id: area.id,
        name: area.name,
        description: area.description,
        capacity: area.capacity,
        image_url: area.image_url,
        meta: `${area.tables.length} table${area.tables.length === 1 ? "" : "s"}`,
        unavailable: unavailableAreas.has(area.id),
      })),
    [config, unavailableAreas],
  );

  const selectedTableCapacity = (config?.tables ?? [])
    .filter((table) => selectedTables.includes(table.id))
    .reduce((total, table) => total + table.capacity, 0);
  const selectedAreaCapacity = (config?.areas ?? [])
    .filter((area) => selectedAreas.includes(area.id))
    .reduce((total, area) => total + area.capacity, 0);

  const capacityLimit =
    mode === "table" ? selectedTableCapacity : mode === "seating_area" ? selectedAreaCapacity : (venue?.capacity ?? 0);
  const capacityKnown = capacityLimit > 0;
  const overCapacity = capacityKnown && partySize > capacityLimit;

  function toggle(list: number[], setList: (next: number[]) => void, id: number) {
    setList(list.includes(id) ? list.filter((entry) => entry !== id) : [...list, id]);
  }

  function selectAllEligible(items: ResourceItem[], list: number[], setList: (next: number[]) => void) {
    const eligible = items.filter((item) => !item.unavailable).map((item) => item.id);
    const allSelected = eligible.every((id) => list.includes(id));
    setList(allSelected ? [] : eligible);
  }

  function switchMode(next: BookingMode) {
    setMode(next);
    setError("");
    setFieldErrors({});
  }

  function resetForm() {
    setConfirmation(null);
    setSelectedTables([]);
    setSelectedAreas([]);
    setRequests("");
    setError("");
    setFieldErrors({});
    idempotencyKey.current = newIdempotencyKey();
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    setError("");
    setFieldErrors({});

    if (mode === "table" && selectedTables.length === 0) {
      setError("Select at least one table for your reservation.");
      return;
    }
    if (mode === "seating_area" && selectedAreas.length === 0) {
      setError("Select at least one seating area for your reservation.");
      return;
    }
    if (overCapacity) {
      setError(`The selected ${mode === "whole_venue" ? "venue" : "seating"} seats ${capacityLimit} guests. Reduce the party size to continue.`);
      return;
    }
    if (endTime <= startTime && mode !== "whole_venue") {
      setError("The end time must be after the start time.");
      return;
    }
    if (mode === "whole_venue" && endTime <= startTime) {
      setError("The booking must end after it starts.");
      return;
    }

    setSubmitting(true);
    try {
      const res = await api.post<{ data: { reference: string; access_token?: string | null; status: string; message?: string }; message?: string }>(
        "/reservations",
        {
          reservation_category: mode,
          date,
          start_time: startTime,
          end_time: endTime,
          end_date: date,
          party_size: partySize,
          table_ids: mode === "table" ? selectedTables : undefined,
          seating_area_ids: mode === "seating_area" ? selectedAreas : undefined,
          contact_name: name,
          contact_phone: phone,
          contact_email: email,
          special_requests: requests || null,
          idempotency_key: idempotencyKey.current,
        },
      );

      const data = res.data.data;
      rememberToken(data.reference, data.access_token);
      setConfirmation({
        reference: data.reference,
        message: res.data.message ?? "",
        status: data.status,
        startsAt: `${date}T${startTime}`,
        partySize,
      });
      idempotencyKey.current = newIdempotencyKey();
    } catch (requestError) {
      const payload = (requestError as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response?.data;
      if (payload?.errors) setFieldErrors(payload.errors);
      setError(payload?.message ?? "We could not complete your reservation. Please check your details and try again.");
    } finally {
      setSubmitting(false);
    }
  }

  const firstError = (key: string) => fieldErrors[key]?.[0];

  return (
    <div className="max-w-[1440px] mx-auto px-4 md:px-6 lg:px-10 py-10 md:py-12">
      <SectionHeading
        eyebrow="Table & Venue Booking"
        title="Make a Reservation"
        subtitle={content.reservations_intro || "Reserve tables, book a seating area, or request exclusive whole-venue hosting."}
      />

      {configError && (
        <p role="alert" className="mt-6 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3.5 text-sm text-rose-700 dark:text-rose-300">
          {configError}
        </p>
      )}

      <div className="mt-9 grid grid-cols-1 gap-7 lg:grid-cols-3">
        <div className="lg:col-span-2 space-y-5">
          {confirmation ? (
            <ReservationConfirmation
              reference={confirmation.reference}
              message={confirmation.message}
              status={confirmation.status}
              startsAt={confirmation.startsAt}
              partySize={confirmation.partySize}
              onReset={resetForm}
            />
          ) : (
            <form onSubmit={submit} className="pub-card p-6 md:p-8 space-y-6 shadow-[var(--shadow-sm)]">
              {/* Booking mode */}
              <div role="tablist" aria-label="Booking experience" className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                {MODES.map((key) => {
                  const category = config?.categories.find((entry) => entry.code === key);
                  const active = mode === key;
                  return (
                    <button
                      key={key}
                      type="button"
                      role="tab"
                      aria-selected={active}
                      onClick={() => switchMode(key)}
                      className={`rounded-2xl border p-3.5 text-left transition-all ${
                        active
                          ? "border-[var(--color-accent)] bg-[var(--accent-bg)] shadow-xs"
                          : "border-[var(--color-border)] hover:border-[var(--color-accent)]/40"
                      }`}
                    >
                      <span className="block font-display text-sm font-extrabold text-[var(--color-text)]">{MODE_LABELS[key]}</span>
                      <span className="mt-0.5 block text-[11px] leading-relaxed text-[var(--color-text-secondary)]">
                        {category?.description ?? (key === "table" ? "Choose one or more tables." : key === "seating_area" ? "Choose one or more areas." : "Book the entire venue.")}
                      </span>
                    </button>
                  );
                })}
              </div>

              {error && (
                <p role="alert" className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3.5 text-sm text-rose-700 dark:text-rose-300">
                  {error}
                </p>
              )}

              {/* Date, time and party size */}
              <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                  Date *
                  <input type="date" required value={date} min={new Date().toISOString().slice(0, 10)} onChange={(event) => setDate(event.target.value)} className="pub-input mt-1.5" />
                </label>
                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                  Party size *
                  <input
                    type="number"
                    min={1}
                    max={capacityKnown ? capacityLimit : 1000}
                    required
                    value={partySize}
                    onChange={(event) => setPartySize(Number(event.target.value))}
                    className="pub-input mt-1.5"
                    aria-invalid={overCapacity}
                  />
                </label>
                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                  {mode === "whole_venue" ? "Access from *" : "Arrival time *"}
                  <input type="time" required value={startTime} onChange={(event) => setStartTime(event.target.value)} className="pub-input mt-1.5" />
                </label>
                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                  {mode === "whole_venue" ? "Until *" : "Duration ends *"}
                  <input type="time" required value={endTime} onChange={(event) => setEndTime(event.target.value)} className="pub-input mt-1.5" />
                </label>
              </div>

              {policy?.opening_hours && (
                <p className="flex items-center gap-2 text-xs text-[var(--color-text-secondary)]">
                  <Clock size={14} aria-hidden="true" /> Reservations are accepted between {policy.opening_hours.open} and {policy.opening_hours.close}
                  {policy.min_duration_minutes ? ` · minimum ${policy.min_duration_minutes} minutes` : ""}.
                </p>
              )}

              {/* Resource selection per booking mode */}
              {mode === "table" && (
                <section className="space-y-3" aria-labelledby="tables-heading">
                  <div className="flex flex-wrap items-end justify-between gap-2">
                    <div>
                      <h3 id="tables-heading" className="font-display text-sm font-extrabold text-[var(--color-text)]">Choose your tables</h3>
                      <p className="text-xs text-[var(--color-text-secondary)]">Select one or more tables; their capacities are added together.</p>
                    </div>
                    <button type="button" onClick={() => selectAllEligible(tableItems, selectedTables, setSelectedTables)} className="text-xs font-bold text-[var(--color-accent)] hover:underline">
                      {tableItems.length > 0 && tableItems.filter((item) => !item.unavailable).every((item) => selectedTables.includes(item.id)) ? "Clear all" : "Select all available"}
                    </button>
                  </div>
                  <ResourcePicker
                    items={tableItems}
                    selected={selectedTables}
                    onToggle={(id) => toggle(selectedTables, setSelectedTables, id)}
                    emptyMessage="No tables are open for reservations yet. Please contact the restaurant."
                  />
                  {firstError("table_ids") && <p className="text-xs font-semibold text-[var(--color-danger)]">{firstError("table_ids")}</p>}
                </section>
              )}

              {mode === "seating_area" && (
                <section className="space-y-3" aria-labelledby="areas-heading">
                  <div className="flex flex-wrap items-end justify-between gap-2">
                    <div>
                      <h3 id="areas-heading" className="font-display text-sm font-extrabold text-[var(--color-text)]">Choose your seating areas</h3>
                      <p className="text-xs text-[var(--color-text-secondary)]">Open a preview to see the area before you select it.</p>
                    </div>
                    <button type="button" onClick={() => selectAllEligible(areaItems, selectedAreas, setSelectedAreas)} className="text-xs font-bold text-[var(--color-accent)] hover:underline">
                      {areaItems.length > 0 && areaItems.filter((item) => !item.unavailable).every((item) => selectedAreas.includes(item.id)) ? "Clear all" : "Select all available"}
                    </button>
                  </div>
                  <ResourcePicker
                    items={areaItems}
                    selected={selectedAreas}
                    onToggle={(id) => toggle(selectedAreas, setSelectedAreas, id)}
                    onPreview={(item) => setPreview((config?.areas ?? []).find((area) => area.id === item.id) ?? null)}
                    emptyMessage="No seating areas are open for reservations yet. Please contact the restaurant."
                  />
                  {firstError("seating_area_ids") && <p className="text-xs font-semibold text-[var(--color-danger)]">{firstError("seating_area_ids")}</p>}
                </section>
              )}

              {mode === "whole_venue" && (
                <section className="space-y-4" aria-labelledby="venue-heading">
                  <div className="overflow-hidden rounded-2xl border border-[var(--color-border)]">
                    {venue?.image_url && <img src={venue.image_url} alt={venue.name} className="h-40 w-full object-cover" loading="lazy" />}
                    <div className="space-y-1.5 p-4">
                      <h3 id="venue-heading" className="font-display text-base font-extrabold text-[var(--color-text)]">{venue?.name || "Whole venue"}</h3>
                      {venue?.description && <p className="text-xs leading-relaxed text-[var(--color-text-secondary)]">{venue.description}</p>}
                      <p className="flex items-center gap-1.5 text-xs font-bold text-[var(--color-accent)]">
                        <Users size={13} aria-hidden="true" />
                        {venue && venue.capacity > 0 ? `Maximum ${venue.capacity} guests` : "Venue capacity not configured — the restaurant will confirm your party size."}
                      </p>
                      {venue && !venue.booking_enabled && (
                        <p className="text-xs font-semibold text-[var(--color-danger)]">Whole-venue booking is currently closed.</p>
                      )}
                    </div>
                  </div>

                  <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <div className="space-y-2">
                      <p className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Existing bookings</p>
                      <VenueCalendar
                        calendar={venueCalendar}
                        selectedDate={date}
                        onSelect={setDate}
                        loading={venueLoading}
                        error={!venueCalendar && !venueLoading ? "The booking calendar could not be loaded." : undefined}
                      />
                    </div>
                    <div className="space-y-2">
                      <p className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                        {date ? `Periods on ${new Date(`${date}T00:00:00`).toLocaleDateString()}` : "Choose a date"}
                      </p>
                      {venueLoading && <p className="text-xs text-[var(--color-text-secondary)]">Loading periods…</p>}
                      {!venueLoading && venueDay && (
                        <ul className="space-y-1.5 text-xs">
                          {venueDay.occupied.map((period) => (
                            <li key={`occupied-${period.starts_at}`} className="flex items-center justify-between gap-2 rounded-lg border border-rose-500/30 bg-rose-500/10 px-2.5 py-1.5 font-semibold text-rose-700 dark:text-rose-300">
                              <span>{formatPeriod(period.starts_at)} – {formatPeriod(period.ends_at)}</span>
                              <span className="text-[10px] uppercase tracking-wider">Booked</span>
                            </li>
                          ))}
                          {venueDay.available.map((period) => (
                            <li key={`available-${period.starts_at}`} className="flex items-center justify-between gap-2 rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-2.5 py-1.5 font-semibold text-emerald-700 dark:text-emerald-300">
                              <span>{formatPeriod(period.starts_at)} – {formatPeriod(period.ends_at)}</span>
                              <span className="text-[10px] uppercase tracking-wider">Available</span>
                            </li>
                          ))}
                          {venueDay.occupied.length === 0 && venueDay.available.length === 0 && (
                            <li className="rounded-lg border border-[var(--color-border)] px-2.5 py-2 text-[var(--color-text-secondary)]">
                              {venueDay.opening_hours
                                ? "No periods remain bookable on this date."
                                : "Operating hours are not configured, so bookable periods cannot be listed. Contact the restaurant to agree times."}
                            </li>
                          )}
                        </ul>
                      )}
                      <p className="flex items-start gap-1.5 text-[11px] leading-relaxed text-[var(--color-text-secondary)]">
                        <Info size={13} className="mt-0.5 shrink-0" aria-hidden="true" />
                        Availability is confirmed again when you submit; a period booked meanwhile will be rejected.
                      </p>
                    </div>
                  </div>
                </section>
              )}

              {/* Combined capacity */}
              {mode !== "whole_venue" && (
                <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/60 px-3.5 py-2.5">
                  <span className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                    {mode === "table" ? "Combined table capacity" : "Combined seating capacity"}
                  </span>
                  <span className="font-display text-sm font-extrabold tabular-nums text-[var(--color-text)]">
                    {capacityKnown ? `${capacityLimit} guests` : "Select to see capacity"}
                  </span>
                </div>
              )}
              {overCapacity && (
                <p role="alert" className="rounded-xl border border-amber-500/40 bg-amber-500/10 p-3 text-xs font-semibold text-amber-800 dark:text-amber-200">
                  {partySize} guests exceed the {capacityLimit}-guest capacity of your selection. Reduce the party size or select more.
                </p>
              )}

              {/* Guest details */}
              <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                  Full name *
                  <input required value={name} onChange={(event) => setName(event.target.value)} className="pub-input mt-1.5" placeholder="Ama Mensah" />
                  {firstError("contact_name") && <span className="mt-1 block text-[11px] font-semibold text-[var(--color-danger)]">{firstError("contact_name")}</span>}
                </label>
                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                  Email *
                  <input required type="email" value={email} onChange={(event) => setEmail(event.target.value)} className="pub-input mt-1.5" placeholder="ama@example.com" />
                  {firstError("contact_email") && <span className="mt-1 block text-[11px] font-semibold text-[var(--color-danger)]">{firstError("contact_email")}</span>}
                </label>
                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                  Telephone *
                  <input required value={phone} onChange={(event) => setPhone(event.target.value)} className="pub-input mt-1.5" placeholder="+233 24 400 0001" />
                  {firstError("contact_phone") && <span className="mt-1 block text-[11px] font-semibold text-[var(--color-danger)]">{firstError("contact_phone")}</span>}
                </label>
              </div>

              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                Special requests
                <textarea rows={3} value={requests} onChange={(event) => setRequests(event.target.value)} className="pub-input mt-1.5" placeholder="Allergies, celebration notes, high chair…" />
              </label>

              <button type="submit" disabled={submitting} className="btn-accent w-full sm:w-auto">
                <CalendarDays size={16} /> {submitting ? "Confirming…" : "Confirm Reservation"}
              </button>
            </form>
          )}
        </div>

        <div className="space-y-5">
          <ReservationLookup />

          <div className="pub-card overflow-hidden">
            <img src="/images/hero-dining.jpg" alt="Dining room" className="h-40 w-full object-cover" loading="lazy" />
            <div className="space-y-2 p-5">
              <p className="font-display text-sm font-extrabold text-[var(--color-text)]">How booking works</p>
              <ul className="space-y-1.5 text-xs leading-relaxed text-[var(--color-text-secondary)]">
                <li>· Pick a mode, then the tables or areas you want.</li>
                <li>· Capacity is calculated from the records the restaurant maintains.</li>
                <li>· Your reference appears as soon as the booking is saved.</li>
                <li>· Keep the reference to check, track or cancel the booking.</li>
              </ul>
            </div>
          </div>
        </div>
      </div>

      {preview && (
        <div role="dialog" aria-modal="true" aria-label={`${preview.name} preview`} className="fixed inset-0 z-50 flex items-end justify-center bg-black/60 p-4 sm:items-center">
          <div className="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-xl">
            {preview.image_url ? (
              <img src={preview.image_url} alt={preview.name} className="h-52 w-full object-cover" />
            ) : (
              <div className="grid h-32 place-items-center bg-[var(--color-surface-secondary)] text-xs text-[var(--color-text-secondary)]">No image available</div>
            )}
            <div className="space-y-3 p-5">
              <div className="flex items-start justify-between gap-3">
                <h3 className="font-display text-lg font-extrabold text-[var(--color-text)]">{preview.name}</h3>
                <button type="button" onClick={() => setPreview(null)} aria-label="Close preview" className="grid h-8 w-8 place-items-center rounded-lg border border-[var(--color-border)]">
                  <X size={15} />
                </button>
              </div>
              {preview.description && <p className="text-sm leading-relaxed text-[var(--color-text-secondary)]">{preview.description}</p>}
              <p className="text-xs font-bold text-[var(--color-accent)]">
                {preview.capacity > 0 ? `Seats up to ${preview.capacity} guests` : "Capacity on request"}
              </p>
              <div className="flex flex-wrap gap-2 pt-1">
                <button
                  type="button"
                  onClick={() => {
                    toggle(selectedAreas, setSelectedAreas, preview.id);
                    setPreview(null);
                  }}
                  className="btn-accent"
                >
                  {selectedAreas.includes(preview.id) ? "Remove from booking" : "Select this area"}
                </button>
                <button type="button" onClick={() => setPreview(null)} className="btn-ghost">
                  Back to selection
                </button>
              </div>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
