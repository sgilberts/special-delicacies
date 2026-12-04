import { useEffect, useState, type FormEvent } from "react";
import { useNavigate } from "react-router-dom";
import { CalendarDays, CheckCircle2, Search } from "lucide-react";
import SectionHeading from "@/components/public/SectionHeading";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import api from "@/lib/api";

interface ResCategory { code: string; name: string; description: string }
interface SeatingArea { id: number; name: string; capacity: number; description: string }

export default function ReservationsPage() {
  const navigate = useNavigate();
  const { content } = useRestaurantContent();
  const [categories, setCategories] = useState<ResCategory[]>([]);
  const [areas, setAreas] = useState<SeatingArea[]>([]);
  const [categoryCode, setCategoryCode] = useState("table");
  const [seatingAreaId, setSeatingAreaId] = useState("");
  const [partySize, setPartySize] = useState(2);
  const [date, setDate] = useState(() => new Date(Date.now() + 86400_000).toISOString().slice(0, 10));
  const [time, setTime] = useState("19:00");
  const [name, setName] = useState("");
  const [email, setEmail] = useState("");
  const [phone, setPhone] = useState("");
  const [requests, setRequests] = useState("");
  const [lookupRef, setLookupRef] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState("");

  useEffect(() => {
    api.get<{ data: { categories: ResCategory[]; seating_areas: SeatingArea[] } }>("/reservations/config").then((res) => {
      const data = res.data.data;
      setCategories(data.categories ?? []);
      setAreas(data.seating_areas ?? []);
      if (data.seating_areas?.[0]) setSeatingAreaId(String(data.seating_areas[0].id));
    }).catch(() => undefined);
  }, []);

  async function submit(event: FormEvent) {
    event.preventDefault();
    setSubmitting(true);
    setError("");
    try {
      const startsAt = new Date(`${date}T${time}:00`).toISOString();
      const res = await api.post<{ data: { reference: string } }>("/reservations", {
        category_code: categoryCode,
        seating_area_id: Number(seatingAreaId) || undefined,
        party_size: partySize,
        starts_at: startsAt,
        customer_name: name,
        customer_email: email,
        customer_phone: phone,
        special_requests: requests,
      });
      navigate(`/reservations/${encodeURIComponent(res.data.data.reference)}`);
    } catch {
      setError("Could not complete the reservation. Please check your details and try again.");
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <div className="max-w-[1440px] mx-auto px-4 md:px-6 lg:px-10 py-10 md:py-12">
      <SectionHeading
        eyebrow="Table & Venue Booking"
        title="Make a Reservation"
        subtitle={content.reservations_intro || "Reserve a dining table, book a seating area, or request exclusive whole-venue hosting."}
      />

      <div className="mt-9 grid grid-cols-1 lg:grid-cols-3 gap-7">
        <form onSubmit={submit} className="lg:col-span-2 pub-card p-6 md:p-8 space-y-6 shadow-[var(--shadow-sm)]">
          {error && <p role="alert" className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3.5 text-sm text-rose-700 dark:text-rose-300">{error}</p>}

          <div>
            <p className="mb-2.5 text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
              Booking Experience
            </p>
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
              {categories.map((cat) => (
                <button
                  key={cat.code}
                  type="button"
                  onClick={() => setCategoryCode(cat.code)}
                  className={`rounded-2xl border p-4 text-left transition-all ${
                    categoryCode === cat.code
                      ? "border-[var(--color-accent)] bg-[var(--accent-bg)] shadow-xs"
                      : "border-[var(--color-border)] hover:border-[var(--color-accent)]/40"
                  }`}
                >
                  <p className="font-display text-sm font-extrabold text-[var(--color-text)]">{cat.name}</p>
                  <p className="mt-1 text-xs leading-relaxed text-[var(--color-text-secondary)]">{cat.description}</p>
                </button>
              ))}
            </div>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Seating Area
              <select value={seatingAreaId} onChange={(e) => setSeatingAreaId(e.target.value)} className="pub-input mt-1.5">
                {areas.map((a) => (
                  <option key={a.id} value={a.id}>{a.name} (up to {a.capacity} guests)</option>
                ))}
              </select>
            </label>
            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Party Size *
              <input type="number" min={1} max={120} required value={partySize} onChange={(e) => setPartySize(Number(e.target.value))} className="pub-input mt-1.5" />
            </label>
            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Date *
              <input type="date" required value={date} onChange={(e) => setDate(e.target.value)} className="pub-input mt-1.5" />
            </label>
            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Arrival Time *
              <input type="time" required value={time} onChange={(e) => setTime(e.target.value)} className="pub-input mt-1.5" />
            </label>
          </div>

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

          <button type="submit" disabled={submitting} className="btn-accent w-full sm:w-auto">
            <CalendarDays size={16} /> {submitting ? "Confirming..." : "Confirm Reservation"}
          </button>
        </form>

        <div className="space-y-5">
          <div className="pub-card overflow-hidden">
            <img src="/images/hero-dining.jpg" alt="Dining Room" className="h-44 w-full object-cover" />
            <div className="p-5 space-y-2">
              <p className="flex items-center gap-2 font-display text-sm font-extrabold text-[var(--color-text)]">
                <CheckCircle2 size={16} className="text-emerald-600 dark:text-emerald-400" /> Instant Table Confirmation
              </p>
              <p className="text-xs leading-relaxed text-[var(--color-text-secondary)]">
                Standard table and seating area bookings confirm immediately. Whole venue events are reviewed by our events manager.
              </p>
            </div>
          </div>

          <div className="pub-card p-6">
            <h2 className="font-display text-base font-extrabold text-[var(--color-text)]">Check Existing Booking</h2>
            <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Enter your reservation reference (e.g. RES-2026-4081).</p>
            <form
              onSubmit={(e) => {
                e.preventDefault();
                if (lookupRef.trim()) navigate(`/reservations/${encodeURIComponent(lookupRef.trim())}`);
              }}
              className="mt-4 flex gap-2"
            >
              <input value={lookupRef} onChange={(e) => setLookupRef(e.target.value)} placeholder="RES-2026-4081" className="pub-input" />
              <button type="submit" aria-label="Look up reservation" className="btn-accent shrink-0 !px-4"><Search size={16} /></button>
            </form>
          </div>
        </div>
      </div>
    </div>
  );
}
