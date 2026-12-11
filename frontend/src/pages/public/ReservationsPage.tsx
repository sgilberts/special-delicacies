import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent } from "react";
import { Link, useNavigate } from "react-router-dom";
import { AnimatePresence, motion, useReducedMotion } from "framer-motion";
import {
  CalendarDays, CheckCircle2, Clock, Copy, ImageOff, LayoutGrid, Radio, Search, Store, Users, X,
} from "lucide-react";
import SectionHeading from "@/components/public/SectionHeading";
import { MotionPage, SD_EASE_OUT } from "@/components/ui/MotionPrimitives";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { useReservationAvailabilityChannel } from "@/hooks/useReservationAvailabilityChannel";
import CopyButton from "@/components/ui/CopyButton";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import { customerToken } from "@/lib/customerProfile";
import SelectionGrid, { type SelectableResource } from "@/components/public/reservation/SelectionGrid";
import VenueCalendar, { VenueDayPeriods, type VenueDayResult, type VenueDateStatus } from "@/components/public/reservation/VenueCalendar";
import api from "@/lib/api";
import { assetUrl } from "@/lib/assetUrl";

type Tab = "table" | "seating_area" | "whole_venue";

interface ResCategory {
  code: Tab;
  name: string;
  description: string | null;
  requires_approval: boolean;
}

interface AreaConfig {
  id: number;
  name: string;
  description: string | null;
  capacity: number;
  images: Array<{ id: number; url: string }>;
  primary_image_url: string | null;
  tables: Array<{ id: number; table_number: string; display_name: string; capacity: number }>;
}

interface TableConfig {
  id: number;
  table_number: string;
  display_name: string;
  capacity: number;
  seating_area_id: number | null;
  seating_area: string | null;
}

interface ReservationConfigResponse {
  policy: { opening_hours: { open: string; close: string } | null; min_duration_minutes: number; max_duration_minutes: number; venue_capacity: number; venue_description: string };
  currency: string;
  categories: ResCategory[];
  areas: AreaConfig[];
  tables: TableConfig[];
  venue: { name: string; description: string; capacity: number; enabled: boolean };
}

interface AvailabilityTable {
  id: number;
  table_number: string;
  display_name: string;
  capacity: number;
  seating_area_id: number | null;
  seating_area: string | null;
  available: boolean;
}

interface AvailabilityArea {
  id: number;
  name: string;
  description: string | null;
  capacity: number;
  available: boolean;
}

interface AvailabilityResponse {
  tables: AvailabilityTable[];
  areas: AvailabilityArea[];
  venue: { available: boolean };
  policy: { opening_hours: { open: string; close: string } | null };
}

interface Confirmation {
  reference: string;
  status: string;
  message: string;
  token: string | null;
}

interface LookupResult {
  reference: string;
  resource_mode: Tab;
  category: { name: string | null };
  party_size: number;
  starts_at: string;
  ends_at: string;
  tables: Array<{ display_name: string | null }>;
  seating_areas: Array<{ name: string | null }>;
  status: string;
  status_label: string;
  payment_status_label: string;
  next_step: string | null;
}

const TABS: Array<{ id: Tab; label: string; description: string; icon: typeof LayoutGrid }> = [
  { id: "table", label: "Table Reservation", description: "Pick one or more tables for your party.", icon: LayoutGrid },
  { id: "seating_area", label: "Seating Area Booking", description: "Reserve a whole dining area.", icon: Users },
  { id: "whole_venue", label: "Whole Venue Booking", description: "Exclusive use of the venue.", icon: Store },
];

function isoDate(date: Date): string {
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, "0");
  const day = String(date.getDate()).padStart(2, "0");
  return `${year}-${month}-${day}`;
}

/** Resolve the booking end from a start date/time and an hour-based duration. */
function addDuration(date: string, time: string, minutes: number): { date: string; time: string } {
  const [hours, mins] = time.split(":").map(Number);
  const total = hours * 60 + mins + minutes;
  const dayOffset = Math.floor(total / 1440);
  const remaining = ((total % 1440) + 1440) % 1440;
  const end = new Date(`${date}T00:00:00`);
  end.setDate(end.getDate() + dayOffset);
  return {
    date: isoDate(end),
    time: `${String(Math.floor(remaining / 60)).padStart(2, "0")}:${String(remaining % 60).padStart(2, "0")}`,
  };
}

function newIdempotencyKey(): string {
  try {
    return crypto.randomUUID();
  } catch {
    return `res-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
  }
}

function statusBadge(status: string): string {
  if (["confirmed", "completed"].includes(status)) return "border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300";
  if (["cancelled", "declined", "expired"].includes(status)) return "border-rose-500/30 bg-rose-500/10 text-rose-700 dark:text-rose-300";
  return "border-amber-500/30 bg-amber-500/10 text-amber-700 dark:text-amber-300";
}

export default function ReservationsPage() {
  const { content } = useRestaurantContent();
  const reduce = useReducedMotion();
  const navigate = useNavigate();
  const confirm = useConfirm();
  const [config, setConfig] = useState<ReservationConfigResponse | null>(null);
  const [configError, setConfigError] = useState("");
  const [tab, setTab] = useState<Tab>("table");

  const [partySize, setPartySize] = useState(2);
  const [date, setDate] = useState(() => isoDate(new Date(Date.now() + 86400_000)));
  const [time, setTime] = useState("19:00");
  const [duration, setDuration] = useState(120);
  const [name, setName] = useState("");
  const [email, setEmail] = useState("");
  const [phone, setPhone] = useState("");
  const [requests, setRequests] = useState("");

  const [selectedTableIds, setSelectedTableIds] = useState<number[]>([]);
  const [selectedAreaIds, setSelectedAreaIds] = useState<number[]>([]);
  const [preview, setPreview] = useState<SelectableResource | null>(null);
  const [previewImageIndex, setPreviewImageIndex] = useState(0);
  const [previewImageError, setPreviewImageError] = useState(false);

  const [availability, setAvailability] = useState<AvailabilityResponse | null>(null);
  const [availabilityLoading, setAvailabilityLoading] = useState(false);
  const [availabilityError, setAvailabilityError] = useState("");
  const [availabilityVersion, setAvailabilityVersion] = useState(0);
  const [liveSyncLabel, setLiveSyncLabel] = useState("Live availability synced");

  const [calendarMonth, setCalendarMonth] = useState(() => new Date());
  const [calendarDates, setCalendarDates] = useState<Record<string, { status: VenueDateStatus; booking_count: number }>>({});
  const [venueDate, setVenueDate] = useState(date);
  const [venueDay, setVenueDay] = useState<VenueDayResult | null>(null);
  const [venueLoading, setVenueLoading] = useState(false);
  const [venueError, setVenueError] = useState("");

  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState("");
  const [confirmation, setConfirmation] = useState<Confirmation | null>(null);

  const [lookupRef, setLookupRef] = useState("");
  const [lookupPhone, setLookupPhone] = useState("");
  const [lookupResult, setLookupResult] = useState<LookupResult | null>(null);
  const [lookupError, setLookupError] = useState("");
  const [lookupLoading, setLookupLoading] = useState(false);

  const bookingEnd = useMemo(() => addDuration(date, time, duration), [date, time, duration]);
  const endTime = bookingEnd.time;
  const venueCapacity = config?.venue?.capacity ?? config?.policy?.venue_capacity ?? 0;

  useEffect(() => {
    api.get<{ data: ReservationConfigResponse }>("/reservations/config")
      .then((res) => setConfig(res.data.data))
      .catch(() => setConfigError("We could not load the booking options. Please refresh and try again."));
  }, []);

  useEffect(() => {
    setDuration((current) => {
      const min = config?.policy?.min_duration_minutes ?? 60;
      const max = config?.policy?.max_duration_minutes ?? 1440;
      return Math.min(Math.max(current, min), max);
    });
  }, [config]);

  // The approved public selector offers every whole hour from 1 to 24 hours.
  const durationOptions = useMemo(() => {
    const min = Math.max(60, Math.ceil((config?.policy?.min_duration_minutes ?? 60) / 60) * 60);
    const max = Math.min(1440, Math.floor((config?.policy?.max_duration_minutes ?? 1440) / 60) * 60);
    const options: number[] = [];
    for (let minutes = min; minutes <= max; minutes += 60) options.push(minutes);
    return options.length > 0 ? options : [60];
  }, [config]);

  // Availability for table and seating-area tabs.
  useEffect(() => {
    if (tab === "whole_venue" || !config) return;
    const controller = new AbortController();
    setAvailabilityLoading(true);
    setAvailabilityError("");
    api.get<{ data: AvailabilityResponse }>("/reservations/availability", {
      params: {
        date,
        start_time: time,
        duration_minutes: duration,
        party_size: partySize,
        reservation_category: tab,
      },
      signal: controller.signal,
    }).then((res) => setAvailability(res.data.data))
      .catch((err) => {
        if (err?.name === "CanceledError" || err?.code === "ERR_CANCELED") return;
        setAvailabilityError("Availability could not be checked for that date and time.");
      })
      .finally(() => setAvailabilityLoading(false));
    return () => controller.abort();
  }, [tab, date, time, duration, partySize, config, availabilityVersion]);

  // Another guest's booking refreshes this page in place. The event carries the
  // affected date only; a reconnect re-reads the current selection once.
  useReservationAvailabilityChannel((changedDate) => {
    setLiveSyncLabel(`Synced ${new Date().toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" })}`);
    if (tab === "whole_venue") {
      void loadVenueCalendar(calendarMonth);
      if (!changedDate || changedDate === venueDate) void loadVenueDay(venueDate);
      return;
    }
    if (!changedDate || changedDate === date) setAvailabilityVersion((current) => current + 1);
  });

  // Request identity guards: a slow response for an earlier date must never
  // overwrite the date the customer is looking at now.
  const venueCalendarRequest = useRef(0);
  const venueDayRequest = useRef(0);

  const loadVenueCalendar = useCallback(async (month: Date) => {
    const from = isoDate(new Date(month.getFullYear(), month.getMonth(), 1));
    const to = isoDate(new Date(month.getFullYear(), month.getMonth() + 1, 0));
    const requestId = ++venueCalendarRequest.current;
    try {
      const res = await api.get<{ data: { dates: Record<string, { status: VenueDateStatus; booking_count: number }> } }>(
        "/reservations/venue-calendar", { params: { from, to } },
      );
      if (requestId !== venueCalendarRequest.current) return;
      setCalendarDates((current) => ({ ...current, ...res.data.data.dates }));
    } catch {
      // The day list below still reports its own error; keep the calendar usable.
    }
  }, []);

  const loadVenueDay = useCallback(async (day: string) => {
    const requestId = ++venueDayRequest.current;
    setVenueLoading(true);
    setVenueError("");
    try {
      const res = await api.get<{ data: VenueDayResult }>("/reservations/venue-day", { params: { date: day } });
      if (requestId !== venueDayRequest.current) return;
      setVenueDay(res.data.data);
    } catch {
      if (requestId !== venueDayRequest.current) return;
      setVenueError("Occupied periods could not be loaded for that date.");
    } finally {
      if (requestId === venueDayRequest.current) setVenueLoading(false);
    }
  }, []);

  useEffect(() => {
    if (tab !== "whole_venue") return;
    void loadVenueCalendar(calendarMonth);
  }, [tab, calendarMonth, loadVenueCalendar]);

  useEffect(() => {
    if (tab !== "whole_venue") return;
    void loadVenueDay(venueDate);
  }, [tab, venueDate, loadVenueDay]);

  // Fallback refresh while the venue tab is open. Broadcasting for public
  // reservation changes is not configured, so availability is re-read on a
  // short interval and when the tab regains focus.
  useEffect(() => {
    if (tab !== "whole_venue") return;
    const refresh = () => {
      void loadVenueCalendar(calendarMonth);
      void loadVenueDay(venueDate);
    };
    const timer = window.setInterval(refresh, 30_000);
    window.addEventListener("focus", refresh);
    return () => {
      window.clearInterval(timer);
      window.removeEventListener("focus", refresh);
    };
  }, [tab, calendarMonth, venueDate, loadVenueCalendar, loadVenueDay]);

  // Individual tables are table records, never image cards: only seating areas
  // carry customer-facing photography.
  const tableResources: SelectableResource[] = useMemo(() => {
    if (!availability) return [];
    return (availability.tables ?? []).map((table) => ({
      id: table.id,
      name: table.display_name || `Table ${table.table_number}`,
      description: table.seating_area ? `${table.seating_area} · Table ${table.table_number}` : `Table ${table.table_number}`,
      capacity: table.capacity,
      available: table.available,
      meta: table.seating_area,
    }));
  }, [availability]);

  const areaResources: SelectableResource[] = useMemo(() => {
    if (!config) return [];
    const availabilityById = new Map((availability?.areas ?? []).map((area) => [area.id, area.available]));
    return (config.areas ?? []).map((area) => {
      const galleryImages = Array.from(
        new Set(
          [
            ...(area.images ?? []).map((img) => assetUrl(img.url)),
            assetUrl(area.primary_image_url),
          ].filter((url): url is string => Boolean(url)),
        ),
      );
      return {
        id: area.id,
        name: area.name,
        description: area.description,
        capacity: area.capacity,
        imageUrl: galleryImages[0] ?? null,
        galleryImages,
        available: availabilityById.get(area.id) ?? true,
        meta: `${(area.tables ?? []).length} table${(area.tables ?? []).length === 1 ? "" : "s"}`,
      };
    });
  }, [config, availability]);

  const capacityById = useMemo(() => {
    const map = new Map<number, number>();
    [...tableResources, ...areaResources].forEach((item) => map.set(item.id, item.capacity));
    return map;
  }, [tableResources, areaResources]);

  const selectedCapacity = useMemo(() => {
    const ids = tab === "table" ? selectedTableIds : selectedAreaIds;
    return ids.reduce((total, id) => total + (capacityById.get(id) ?? 0), 0);
  }, [tab, selectedTableIds, selectedAreaIds, capacityById]);

  const selectionCount = tab === "table" ? selectedTableIds.length : selectedAreaIds.length;
  const capacityExceeded = selectionCount > 0 && selectedCapacity > 0 && partySize > selectedCapacity;
  const venueExceeded = tab === "whole_venue" && venueCapacity > 0 && partySize > venueCapacity;

  function toggleSelection(id: number) {
    if (tab === "table") {
      setSelectedTableIds((current) => current.includes(id) ? current.filter((value) => value !== id) : [...current, id]);
    } else if (tab === "seating_area") {
      setSelectedAreaIds((current) => current.includes(id) ? current.filter((value) => value !== id) : [...current, id]);
    }
  }

  function selectAllAvailable() {
    if (tab === "table") {
      setSelectedTableIds(tableResources.filter((item) => item.available !== false).map((item) => item.id));
    } else if (tab === "seating_area") {
      setSelectedAreaIds(areaResources.filter((item) => item.available !== false).map((item) => item.id));
    }
  }

  function openPreview(item: SelectableResource) {
    setPreviewImageIndex(0);
    setPreviewImageError(false);
    setPreview(item);
  }

  useEffect(() => {
    if (!preview) return;
    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") {
        setPreview(null);
      }
    };
    window.addEventListener("keydown", onKeyDown);
    return () => window.removeEventListener("keydown", onKeyDown);
  }, [preview]);

  function switchTab(next: Tab) {
    setTab(next);
    setError("");
    setAvailabilityError("");
    setPreview(null);
  }

  async function ensureSignedIn(): Promise<boolean> {
    if (customerToken()) return true;
    const createAccount = await confirm({
      title: "Sign in to reserve",
      message: "Create a free account or sign in to make a reservation and keep track of your bookings.",
      confirmLabel: "Create account",
    });
    if (createAccount) navigate("/account/register");
    return false;
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    setError("");

    if (!await ensureSignedIn()) return;

    if (tab !== "whole_venue" && selectionCount === 0) {
      setError(tab === "table" ? "Select at least one table." : "Select at least one seating area.");
      return;
    }
    if (capacityExceeded) {
      setError(`Your party of ${partySize} exceeds the selected capacity of ${selectedCapacity}. Reduce the party size or select more ${tab === "table" ? "tables" : "areas"}.`);
      return;
    }
    if (venueExceeded) {
      setError(`The whole venue seats up to ${venueCapacity} guests.`);
      return;
    }
    if (tab === "whole_venue" && config?.venue?.enabled === false) {
      setError("Whole-venue bookings are not currently open online.");
      return;
    }
    if (tab === "whole_venue" && venueCapacity === 0) {
      setError("Whole-venue capacity has not been configured yet. Please contact the restaurant.");
      return;
    }

    setSubmitting(true);
    try {
      const res = await api.post<{ message: string; data: { reference: string; status: string; access_token: string | null } }>("/reservations", {
        reservation_category: tab,
        date,
        start_time: time,
        duration_minutes: duration,
        end_time: endTime,
        end_date: tab === "whole_venue" ? bookingEnd.date : undefined,
        party_size: partySize,
        table_ids: tab === "table" ? selectedTableIds : undefined,
        seating_area_ids: tab === "seating_area" ? selectedAreaIds : undefined,
        contact_name: name,
        contact_email: email,
        contact_phone: phone,
        special_requests: requests,
        idempotency_key: newIdempotencyKey(),
      });
      const { reference, status, access_token } = res.data.data;
      if (access_token) {
        try {
          sessionStorage.setItem(`sd_reservation_${reference}`, access_token);
        } catch {
          // Session storage may be unavailable; the confirmation still shows the reference.
        }
      }
      setConfirmation({ reference, status, message: res.data.message, token: access_token });
      void loadVenueCalendar(calendarMonth);
      void loadVenueDay(venueDate);
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(message || "Could not complete the reservation. Please check your details and try again.");
    } finally {
      setSubmitting(false);
    }
  }

  async function lookup(event: FormEvent) {
    event.preventDefault();
    setLookupError("");
    setLookupResult(null);
    setLookupLoading(true);
    try {
      const res = await api.post<{ data: LookupResult }>("/reservations/lookup", {
        reference: lookupRef.trim(),
        contact_phone: lookupPhone.trim(),
      });
      setLookupResult(res.data.data);
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setLookupError(message || "We could not find a booking with those details.");
    } finally {
      setLookupLoading(false);
    }
  }

  if (confirmation) {
    return (
      <MotionPage className="max-w-3xl mx-auto px-4 py-10 md:py-14">
        <div className="pub-card p-6 md:p-9 space-y-5">
          <div className="flex items-center gap-3 text-emerald-700 dark:text-emerald-300">
            <CheckCircle2 size={26} />
            <h1 className="font-display text-xl md:text-2xl font-extrabold">Your reservation has been received!</h1>
          </div>
          <p className="text-sm text-[var(--color-text)]">{confirmation.message}</p>
          <div className="rounded-2xl border border-[var(--color-accent)]/40 bg-[var(--accent-bg)] p-4">
            <p className="text-[11px] font-bold uppercase tracking-[0.18em] text-[var(--color-text-secondary)]">Reservation Reference</p>
            <div className="mt-1.5 flex flex-wrap items-center gap-3">
              <p className="font-mono text-lg font-extrabold tabular-nums text-[var(--color-text)]">{confirmation.reference}</p>
              <CopyButton value={confirmation.reference} label="Copy Reference" />
            </div>
            <p className="mt-2 text-xs leading-relaxed text-[var(--color-text-secondary)]">
              Please copy and save this reference. You will need it when contacting the restaurant or checking your booking.
            </p>
          </div>
          <div className="flex flex-wrap gap-3">
            <Link
              to={`/reservations/${encodeURIComponent(confirmation.reference)}${confirmation.token ? `?token=${encodeURIComponent(confirmation.token)}` : ""}`}
              className="btn-accent"
            >
              View Booking Status
            </Link>
            <button type="button" className="btn-ghost" onClick={() => setConfirmation(null)}>Make Another Booking</button>
          </div>
        </div>
      </MotionPage>
    );
  }

  const previewPhotos = preview?.galleryImages?.length
    ? preview.galleryImages
    : preview?.imageUrl
      ? [preview.imageUrl]
      : [];
  const activePreviewPhoto = previewPhotos[previewImageIndex] ?? null;

  return (
    <MotionPage className="max-w-[1440px] mx-auto px-4 md:px-6 lg:px-10 py-10 md:py-12">
      <div className="flex flex-col md:flex-row md:items-end justify-between gap-4">
        <SectionHeading
          eyebrow="Table & Venue Booking"
          title="Make a Reservation"
          subtitle={content.reservations_intro || "Reserve a dining table, book a seating area, or request exclusive whole-venue hosting."}
        />
        <span
          className="inline-flex items-center gap-2 self-start md:self-auto rounded-full border border-emerald-500/35 bg-emerald-500/10 px-3.5 py-1.5 text-xs font-bold text-emerald-700 dark:text-emerald-300"
          aria-live="polite"
        >
          <span className="h-2 w-2 rounded-full bg-emerald-500 animate-pulse" />
          <Radio size={13} />
          {liveSyncLabel}
        </span>
      </div>

      {configError && (
        <p role="alert" className="mt-6 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3.5 text-sm text-rose-700 dark:text-rose-300">{configError}</p>
      )}

      <div className="mt-8 grid grid-cols-1 lg:grid-cols-3 gap-7">
        <form onSubmit={submit} className="lg:col-span-2 space-y-6">
          <div className="pub-card p-5 md:p-7 space-y-6 shadow-[var(--shadow-sm)]">
            {error && <p role="alert" className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3.5 text-sm text-rose-700 dark:text-rose-300">{error}</p>}

            <div>
              <p className="mb-2.5 text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Booking Type</p>
              <div className="grid grid-cols-1 sm:grid-cols-3 gap-3" role="tablist" aria-label="Booking type">
                {TABS.map((item) => {
                  const Icon = item.icon;
                  const active = tab === item.id;
                  const disabled = item.id === "whole_venue" && config?.venue?.enabled === false;
                  return (
                    <button
                      key={item.id}
                      type="button"
                      role="tab"
                      aria-selected={active}
                      disabled={disabled}
                      onClick={() => switchTab(item.id)}
                      className={`rounded-2xl border p-4 text-left transition-all disabled:cursor-not-allowed disabled:opacity-50 ${
                        active
                          ? "border-[var(--color-accent)] bg-[var(--accent-bg)] shadow-xs"
                          : "border-[var(--color-border)] hover:border-[var(--color-accent)]/40"
                      }`}
                    >
                      <Icon size={17} className={active ? "text-[var(--color-accent)]" : "text-[var(--color-text-secondary)]"} />
                      <p className="mt-2 font-display text-sm font-extrabold text-[var(--color-text)]">{item.label}</p>
                      <p className="mt-1 text-xs leading-relaxed text-[var(--color-text-secondary)]">{item.description}</p>
                    </button>
                  );
                })}
              </div>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Date *
                <input type="date" required value={date} onChange={(e) => { setDate(e.target.value); setVenueDate(e.target.value); }} className="pub-input mt-1.5" />
              </label>
              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Start Time *
                <input type="time" required value={time} onChange={(e) => setTime(e.target.value)} className="pub-input mt-1.5" />
              </label>
              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Reservation Duration *
                <select value={duration} onChange={(e) => setDuration(Number(e.target.value))} className="pub-input mt-1.5">
                  {durationOptions.map((value) => (
                    <option key={value} value={value}>{value < 60 ? `${value} minutes` : `${value / 60} hour${value === 60 ? "" : "s"}`}</option>
                  ))}
                </select>
                <span className="mt-1 block text-[10px] font-semibold normal-case tracking-normal text-[var(--color-text-secondary)]">
                  Ends {bookingEnd.date === date ? "" : `${bookingEnd.date} `}at {endTime}
                </span>
              </label>
              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Party Size *
                <input
                  type="number"
                  min={1}
                  max={tab === "whole_venue" && venueCapacity > 0 ? venueCapacity : 1000}
                  required
                  value={partySize}
                  onChange={(e) => setPartySize(Number(e.target.value))}
                  className="pub-input mt-1.5"
                />
              </label>
            </div>

            {tab !== "whole_venue" && (
              <div className="space-y-3">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <p className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                    {tab === "table" ? "Available Tables" : "Available Seating Areas"}
                  </p>
                  <div className="flex items-center gap-2">
                    <button type="button" onClick={selectAllAvailable} className="rounded-lg border border-[var(--color-border)] px-2.5 py-1 text-[11px] font-bold text-[var(--color-text)] hover:border-[var(--color-accent)]">
                      Select all available
                    </button>
                    {selectionCount > 0 && (
                      <button type="button" onClick={() => { setSelectedTableIds([]); setSelectedAreaIds([]); }} className="text-[11px] font-bold text-[var(--color-text-secondary)] hover:underline">
                        Clear
                      </button>
                    )}
                  </div>
                </div>

                {availabilityError && <p role="alert" className="text-xs font-semibold text-rose-600 dark:text-rose-400">{availabilityError}</p>}
                {availabilityLoading && <p className="text-xs text-[var(--color-text-secondary)]">Checking availability…</p>}

                <SelectionGrid
                  items={tab === "table" ? tableResources : areaResources}
                  selected={tab === "table" ? selectedTableIds : selectedAreaIds}
                  onToggle={toggleSelection}
                  onPreview={openPreview}
                  emptyMessage={tab === "table" ? "No bookable tables are configured yet." : "No bookable seating areas are configured yet."}
                  mediaFallbackLabel={tab === "seating_area" ? "Photo coming soon" : undefined}
                />

                <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/50 px-3.5 py-2.5">
                  <p className="text-xs font-semibold text-[var(--color-text-secondary)]">
                    {selectionCount} {tab === "table" ? "table" : "area"}{selectionCount === 1 ? "" : "s"} selected
                  </p>
                  <p className="text-sm font-extrabold tabular-nums text-[var(--color-text)]">
                    Combined capacity: <span className={capacityExceeded ? "text-rose-600 dark:text-rose-400" : "text-[var(--color-accent)]"}>{selectedCapacity}</span> guests
                  </p>
                </div>

                {capacityExceeded && (
                  <p role="alert" className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs font-semibold text-rose-700 dark:text-rose-300">
                    Your party of {partySize} exceeds the selected capacity of {selectedCapacity}. Reduce the party size or select more {tab === "table" ? "tables" : "areas"}.
                  </p>
                )}
              </div>
            )}

            {tab === "whole_venue" && (
              <div className="space-y-4">
                <div className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/40 p-4 space-y-2">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <p className="font-display text-sm font-extrabold text-[var(--color-text)]">{config?.venue?.name || "Whole venue"}</p>
                    <span className="inline-flex items-center gap-1 rounded-full border border-[var(--color-border)] px-2.5 py-0.5 text-[11px] font-bold tabular-nums">
                      <Users size={11} /> {venueCapacity > 0 ? `${venueCapacity} guests` : "Capacity not configured"}
                    </span>
                  </div>
                  <p className="text-xs leading-relaxed text-[var(--color-text-secondary)]">
                    {config?.venue?.description || "Exclusive use of the restaurant for your event."}
                  </p>
                  {venueCapacity === 0 && (
                    <p className="text-xs font-semibold text-amber-700 dark:text-amber-300">
                      Whole-venue capacity has not been configured by the restaurant yet. Online whole-venue requests are paused until it is set.
                    </p>
                  )}
                </div>

                <VenueCalendar
                  month={calendarMonth}
                  onMonthChange={setCalendarMonth}
                  dates={calendarDates}
                  selectedDate={venueDate}
                  onSelect={(value) => { setVenueDate(value); setDate(value); }}
                  loading={false}
                />

                {venueError && <p role="alert" className="text-xs font-semibold text-rose-600 dark:text-rose-400">{venueError}</p>}
                <VenueDayPeriods day={venueDay} loading={venueLoading} />

                {venueExceeded && (
                  <p role="alert" className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs font-semibold text-rose-700 dark:text-rose-300">
                    The whole venue seats up to {venueCapacity} guests.
                  </p>
                )}
              </div>
            )}

            <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Full Name *
                <input required value={name} onChange={(e) => setName(e.target.value)} className="pub-input mt-1.5" placeholder="Ama Mensah" />
              </label>
              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Email *
                <input required type="email" value={email} onChange={(e) => setEmail(e.target.value)} className="pub-input mt-1.5" placeholder="ama@example.com" />
              </label>
              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Telephone *
                <input required value={phone} onChange={(e) => setPhone(e.target.value)} className="pub-input mt-1.5" placeholder="+233 24 400 0001" />
              </label>
            </div>

            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Special Requests
              <textarea rows={3} value={requests} onChange={(e) => setRequests(e.target.value)} className="pub-input mt-1.5" placeholder="Allergies, celebration notes, high chair..." />
            </label>

            <button
              type="submit"
              onClick={(event) => {
                if (customerToken()) return;
                event.preventDefault();
                void ensureSignedIn();
              }}
              disabled={submitting || capacityExceeded || venueExceeded || (tab === "whole_venue" && venueCapacity === 0)}
              className="btn-accent w-full sm:w-auto disabled:cursor-not-allowed disabled:opacity-50"
            >
              <CalendarDays size={16} /> {submitting ? "Confirming..." : "Confirm Reservation"}
            </button>
          </div>
        </form>

        <div className="space-y-5">
          <div className="pub-card overflow-hidden">
            <img src="/images/hero-dining.jpg" alt="Dining Room" className="h-44 w-full object-cover" />
            <div className="p-5 space-y-2">
              <p className="flex items-center gap-2 font-display text-sm font-extrabold text-[var(--color-text)]">
                <CheckCircle2 size={16} className="text-emerald-600 dark:text-emerald-400" /> Instant Table Confirmation
              </p>
              <p className="text-xs leading-relaxed text-[var(--color-text-secondary)]">
                Standard table and seating area bookings confirm immediately. Whole venue events are reviewed by our team before confirmation.
              </p>
              {config?.policy?.opening_hours && (
                <p className="flex items-center gap-1.5 pt-1 text-[11px] font-semibold text-[var(--color-text-secondary)]">
                  <Clock size={12} /> Bookings accepted {config.policy.opening_hours.open}–{config.policy.opening_hours.close}
                </p>
              )}
            </div>
          </div>

          <div className="pub-card p-6">
            <h2 className="font-display text-base font-extrabold text-[var(--color-text)]">Check Existing Booking</h2>
            <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Enter your reservation reference and the phone number used for the booking.</p>
            <form onSubmit={lookup} className="mt-4 space-y-2.5">
              <input value={lookupRef} onChange={(e) => setLookupRef(e.target.value)} placeholder="RES-2026-4081" className="pub-input" aria-label="Reservation reference" required />
              <input value={lookupPhone} onChange={(e) => setLookupPhone(e.target.value)} placeholder="Phone used for booking" className="pub-input" aria-label="Contact phone" required />
              <button type="submit" disabled={lookupLoading} className="btn-accent w-full">
                <Search size={16} /> {lookupLoading ? "Checking..." : "Check Booking"}
              </button>
            </form>

            {lookupError && <p role="alert" className="mt-3 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-700 dark:text-rose-300">{lookupError}</p>}

            {lookupResult && (
              <div className="mt-4 space-y-2 rounded-xl border border-[var(--color-border)] p-3.5 text-xs">
                <div className="flex items-center justify-between gap-2">
                  <p className="font-mono font-extrabold text-[var(--color-text)]">{lookupResult.reference}</p>
                  <span className={`rounded-full border px-2 py-0.5 text-[10px] font-bold uppercase ${statusBadge(lookupResult.status)}`}>{lookupResult.status_label}</span>
                </div>
                <p className="text-[var(--color-text-secondary)]">
                  {lookupResult.category.name} · {lookupResult.party_size} guests
                </p>
                <p className="text-[var(--color-text-secondary)]">
                  {new Date(lookupResult.starts_at).toLocaleString()} – {new Date(lookupResult.ends_at).toLocaleTimeString()}
                </p>
                {(lookupResult.tables.length > 0 || lookupResult.seating_areas.length > 0) && (
                  <p className="text-[var(--color-text-secondary)]">
                    {lookupResult.tables.map((table) => table.display_name).filter(Boolean).join(", ")}
                    {lookupResult.seating_areas.map((area) => area.name).filter(Boolean).join(", ")}
                  </p>
                )}
                <p className="font-semibold text-[var(--color-text)]">{lookupResult.payment_status_label}</p>
                {lookupResult.next_step && <p className="text-[var(--color-text-secondary)]">{lookupResult.next_step}</p>}
              </div>
            )}
          </div>
        </div>
      </div>

      <AnimatePresence>
        {preview && (
          <div className="fixed inset-0 z-50 flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-label={`${preview.name} details`}>
            <motion.div
              initial={reduce ? false : { opacity: 0 }}
              animate={{ opacity: 1 }}
              exit={reduce ? undefined : { opacity: 0 }}
              transition={{ duration: reduce ? 0 : 0.18 }}
              className="fixed inset-0 bg-black/65 backdrop-blur-xs"
              onClick={() => setPreview(null)}
            />
            <motion.div
              initial={reduce ? false : { opacity: 0, scale: 0.96, y: 12 }}
              animate={{ opacity: 1, scale: 1, y: 0 }}
              exit={reduce ? undefined : { opacity: 0, scale: 0.96, y: 12 }}
              transition={{ duration: reduce ? 0 : 0.22, ease: SD_EASE_OUT }}
              className="relative z-10 max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-xl"
            >
              {/* Only seating areas carry photography; a table is a table record. */}
              {tab === "seating_area" && (
                <div>
                  {activePreviewPhoto && !previewImageError ? (
                    <img
                      src={activePreviewPhoto}
                      alt={preview.name}
                      className="h-56 w-full object-cover"
                      onError={() => setPreviewImageError(true)}
                    />
                  ) : (
                    <div className="grid h-44 w-full place-items-center bg-[var(--color-surface-secondary)] text-center text-[var(--color-text-secondary)]">
                      <div className="space-y-1">
                        <ImageOff size={26} className="mx-auto" />
                        <p className="text-[11px] font-semibold uppercase tracking-wider">
                          {activePreviewPhoto ? "Photo coming soon" : "Photo coming soon"}
                        </p>
                      </div>
                    </div>
                  )}
                  {previewPhotos.length > 1 && (
                    <div className="flex gap-2 overflow-x-auto border-b border-[var(--color-border)] bg-[var(--color-surface-secondary)]/60 px-4 py-2.5">
                      {previewPhotos.map((src, idx) => (
                        <button
                          key={`${src}-${idx}`}
                          type="button"
                          onClick={() => {
                            setPreviewImageIndex(idx);
                            setPreviewImageError(false);
                          }}
                          aria-label={`View photo ${idx + 1}`}
                          className={`h-12 w-16 shrink-0 overflow-hidden rounded-lg border-2 transition-all ${
                            idx === previewImageIndex
                              ? "border-[var(--color-accent)] shadow-xs"
                              : "border-transparent opacity-70 hover:opacity-100"
                          }`}
                        >
                          <img src={src} alt={`${preview.name} thumbnail ${idx + 1}`} className="h-full w-full object-cover" />
                        </button>
                      ))}
                    </div>
                  )}
                </div>
              )}
              <button type="button" onClick={() => setPreview(null)} aria-label="Close preview" className="absolute right-3 top-3 grid h-8 w-8 place-items-center rounded-full bg-black/70 text-white border border-white/20">
                <X size={16} />
              </button>
              <div className="space-y-3 p-5">
                <div className="flex items-start justify-between gap-3">
                  <h3 className="font-display text-lg font-extrabold text-[var(--color-text)]">{preview.name}</h3>
                  <span className="inline-flex items-center gap-1 rounded-full border border-[var(--color-border)] px-2.5 py-0.5 text-xs font-bold tabular-nums">
                    <Users size={12} /> {preview.capacity}
                  </span>
                </div>
                <p className="text-sm leading-relaxed text-[var(--color-text-secondary)]">{preview.description || "No description provided."}</p>
                <p className="text-xs font-semibold text-[var(--color-text-secondary)]">
                  {preview.available === false ? "Unavailable for the selected time." : "Available for the selected time."}
                </p>
                <div className="flex flex-wrap gap-2 pt-1">
                  <button
                    type="button"
                    disabled={preview.available === false}
                    onClick={() => { toggleSelection(preview.id); setPreview(null); }}
                    className="btn-accent disabled:cursor-not-allowed disabled:opacity-50"
                  >
                    {selectedTableIds.includes(preview.id) || selectedAreaIds.includes(preview.id) ? "Remove selection" : "Select this option"}
                  </button>
                  <button type="button" onClick={() => setPreview(null)} className="btn-ghost">Back to selection</button>
                </div>
              </div>
            </motion.div>
          </div>
        )}
      </AnimatePresence>

      <p className="mt-8 flex items-center justify-center gap-1.5 text-center text-[11px] text-[var(--color-text-secondary)]">
        <Copy size={12} /> Keep your reservation reference safe — you will need it to check or manage this booking.
      </p>
    </MotionPage>
  );
}
