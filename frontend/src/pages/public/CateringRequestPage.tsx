import { useEffect, useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import { ChefHat, CheckCircle2 } from "lucide-react";
import SectionHeading from "@/components/public/SectionHeading";
import CopyReference from "@/components/ui/CopyReference";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import api from "@/lib/api";

export default function CateringRequestPage() {
  const { content } = useRestaurantContent();
  const [eventTypes, setEventTypes] = useState<string[]>([]);
  const [serviceStyles, setServiceStyles] = useState<string[]>([]);
  const [contactName, setContactName] = useState("");
  const [contactEmail, setContactEmail] = useState("");
  const [contactPhone, setContactPhone] = useState("");
  const [eventType, setEventType] = useState("Corporate Summit");
  const [eventDate, setEventDate] = useState(() => new Date(Date.now() + 14 * 86400_000).toISOString().slice(0, 10));
  const [guestCount, setGuestCount] = useState(50);
  const [venueAddress, setVenueAddress] = useState("");
  const [serviceStyle, setServiceStyle] = useState("Buffet & Chafing Service");
  const [notes, setNotes] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [createdRef, setCreatedRef] = useState("");
  const [error, setError] = useState("");
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});
  const [idempotencyKey] = useState(() => {
    try {
      return crypto.randomUUID();
    } catch {
      return `cat-${Date.now()}-${Math.random().toString(36).slice(2)}`;
    }
  });

  useEffect(() => {
    api.get<{ data: { event_types: string[]; service_styles: string[] } }>("/catering/options").then((res) => {
      setEventTypes(res.data.data.event_types ?? []);
      setServiceStyles(res.data.data.service_styles ?? []);
    }).catch(() => undefined);
  }, []);

  async function submit(event: FormEvent) {
    event.preventDefault();
    setSubmitting(true);
    setError("");
    setFieldErrors({});
    try {
      // A quote enquiry has no chosen menu items yet, so it goes to the enquiry
      // intake. The service style and free notes travel as the enquiry detail.
      const res = await api.post<{ data: { reference: string } }>("/catering/enquiries", {
        contact_name: contactName,
        contact_email: contactEmail,
        contact_phone: contactPhone,
        event_type: eventType,
        event_date: eventDate,
        guest_count: guestCount,
        venue_address: venueAddress,
        additional_info: [serviceStyle ? `Service style: ${serviceStyle}` : "", notes].filter(Boolean).join("\n") || null,
        idempotency_key: idempotencyKey,
      });
      setCreatedRef(res.data.data.reference);
    } catch (requestError) {
      const payload = (requestError as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response?.data;
      setFieldErrors(payload?.errors ?? {});
      setError(payload?.message ?? "Could not submit your catering enquiry. Please check the highlighted fields.");
    } finally {
      setSubmitting(false);
    }
  }


  return (
    <div className="max-w-[1440px] mx-auto px-4 md:px-6 lg:px-10 py-10 md:py-12">
      <div className="flex flex-col md:flex-row md:items-end justify-between gap-4 mb-9">
        <SectionHeading
          eyebrow="Events & Banquets"
          title="Catering & Bulk Orders"
          subtitle={content.catering_intro || "Request a tailored menu proposal for weddings, corporate functions, or private celebrations."}
        />
        <Link to="/catering/track" className="btn-ghost self-start md:self-auto">
          Track Catering Enquiry
        </Link>
      </div>

      <div className="grid grid-cols-1 lg:grid-cols-3 gap-7">
        <div className="lg:col-span-2">
          {createdRef ? (
            <div className="pub-card border-emerald-500/30 bg-emerald-500/10 p-8 space-y-4">
              <div className="flex items-center gap-3 text-emerald-700 dark:text-emerald-300">
                <CheckCircle2 size={24} />
                <h2 className="font-display text-xl font-extrabold">Catering Enquiry Submitted</h2>
              </div>
              <div>
                <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Enquiry reference</p>
                <p className="mt-1 select-all font-mono text-lg font-extrabold text-[var(--color-text)]">{createdRef}</p>
                <div className="mt-2">
                  <CopyReference value={createdRef} label="Copy reference" />
                </div>
              </div>
              <p className="text-sm text-[var(--color-text)]">
                Please copy and save this reference. Our catering coordinator will prepare a bespoke quotation shortly, and you will need the
                reference when tracking or discussing this enquiry.
              </p>
              <div className="flex flex-wrap gap-3">
                <Link to={`/catering/track?ref=${encodeURIComponent(createdRef)}`} className="btn-accent">Track Status</Link>
                <button type="button" onClick={() => setCreatedRef("")} className="btn-ghost">Submit Another</button>
              </div>
            </div>
          ) : (
            <form onSubmit={submit} className="pub-card p-6 md:p-8 space-y-5 shadow-[var(--shadow-sm)]">
              {error && <p role="alert" className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3.5 text-sm text-rose-700 dark:text-rose-300">{error}</p>}

              <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Contact Name *
                  <input required value={contactName} onChange={(e) => setContactName(e.target.value)} className="pub-input mt-1.5" placeholder="Kwabena Boateng" />
                </label>
                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Email *
                  <input required type="email" value={contactEmail} onChange={(e) => setContactEmail(e.target.value)} className="pub-input mt-1.5" placeholder="events@company.gh" />
                </label>
                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Telephone *
                  <input required value={contactPhone} onChange={(e) => setContactPhone(e.target.value)} className="pub-input mt-1.5" placeholder="+233 24 400 0002" />
                </label>
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Event Type
                  <select value={eventType} onChange={(e) => setEventType(e.target.value)} className="pub-input mt-1.5">
                    {(eventTypes.length ? eventTypes : ["Corporate Summit", "Wedding Reception", "Birthday Celebration"]).map((t) => (
                      <option key={t} value={t}>{t}</option>
                    ))}
                  </select>
                </label>
                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Service Style
                  <select value={serviceStyle} onChange={(e) => setServiceStyle(e.target.value)} className="pub-input mt-1.5">
                    {(serviceStyles.length ? serviceStyles : ["Buffet & Chafing Service", "Plated Fine Dining", "Drop-off Executive Trays"]).map((s) => (
                      <option key={s} value={s}>{s}</option>
                    ))}
                  </select>
                </label>
                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Event Date *
                  <input type="date" required value={eventDate} onChange={(e) => setEventDate(e.target.value)} className="pub-input mt-1.5" />
                </label>
                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Estimated Guests *
                  <input type="number" min={10} required value={guestCount} onChange={(e) => setGuestCount(Number(e.target.value))} className="pub-input mt-1.5" />
                </label>
              </div>

              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Venue Address *
                <input required value={venueAddress} onChange={(e) => setVenueAddress(e.target.value)} className="pub-input mt-1.5" placeholder="Conference hall or street address in Accra" />
              </label>

              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Menu Preferences &amp; Dietary Notes
                <textarea rows={4} value={notes} onChange={(e) => setNotes(e.target.value)} className="pub-input mt-1.5" placeholder="Preferred dishes, vegetarian counts, beverage service..." />
              </label>

              {Object.keys(fieldErrors).length > 0 && (
                <ul className="space-y-1 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-700 dark:text-rose-300">
                  {Object.entries(fieldErrors).map(([field, messages]) => (
                    <li key={field}>
                      <strong className="font-bold capitalize">{field.replace(/_/g, " ")}</strong>: {messages[0]}
                    </li>
                  ))}
                </ul>
              )}

              <button type="submit" disabled={submitting} className="btn-accent w-full sm:w-auto">
                <ChefHat size={16} /> {submitting ? "Submitting..." : "Request Catering Quote"}
              </button>
            </form>
          )}
        </div>

        <div className="space-y-4">
          <div className="pub-card overflow-hidden">
            <img src="/images/hero-banquet.jpg" alt="Special Delicacies Event Catering" className="h-52 w-full object-cover" />
            <div className="p-5 space-y-2">
              <p className="text-xs font-bold uppercase tracking-wider text-[var(--color-accent)]">Full-Service Hospitality</p>
              <h3 className="font-display text-lg font-extrabold">Banquets, Summits &amp; Galas</h3>
              <p className="text-xs leading-relaxed text-[var(--color-text-secondary)]">
                From live jollof &amp; charcoal grill stations to formal plated dinners, our catering brigade handles setup, chafing, service staff, and clean-up.
              </p>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}
