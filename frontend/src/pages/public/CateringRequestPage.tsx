import { useEffect, useState, type FormEvent } from "react";
import { Link, useNavigate } from "react-router-dom";
import { motion, useReducedMotion } from "framer-motion";
import { ChefHat, CheckCircle2, Plus, Trash2 } from "lucide-react";
import SectionHeading from "@/components/public/SectionHeading";
import { MotionPage, SD_SPRING } from "@/components/ui/MotionPrimitives";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import api from "@/lib/api";
import { formatCedis } from "@/lib/hospitality";
import CopyButton from "@/components/ui/CopyButton";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import { customerToken } from "@/lib/customerProfile";
import type { ApiResponse, DeliveryZone, MenuCategory, MenuItem } from "@/types/api";

interface CateringOptionsPayload {
  event_types: string[];
  service_styles?: string[];
  min_lead_days?: number;
  request_types?: Array<"event" | "bulk">;
  fulfilment_methods?: Array<"delivery" | "collection">;
}

interface CateringLine {
  menu_item_id: number;
  name: string;
  quantity: number;
  notes: string;
}

export default function CateringRequestPage() {
  const { content } = useRestaurantContent();
  const reduce = useReducedMotion();
  const navigate = useNavigate();
  const confirm = useConfirm();
  const [eventTypes, setEventTypes] = useState<string[]>([]);
  const [serviceStyles, setServiceStyles] = useState<string[]>([]);
  const [minLeadDays, setMinLeadDays] = useState(0);
  const [zones, setZones] = useState<DeliveryZone[]>([]);
  const [menuItems, setMenuItems] = useState<MenuItem[]>([]);

  const [requestType, setRequestType] = useState<"event" | "bulk">("event");
  const [fulfilmentMethod, setFulfilmentMethod] = useState<"collection" | "delivery">("collection");
  const [deliveryZoneId, setDeliveryZoneId] = useState("");
  const [contactName, setContactName] = useState("");
  const [contactEmail, setContactEmail] = useState("");
  const [contactPhone, setContactPhone] = useState("");
  const [eventName, setEventName] = useState("");
  const [eventType, setEventType] = useState("Corporate Summit");
  const [eventDate, setEventDate] = useState(() => new Date(Date.now() + 14 * 86400_000).toISOString().slice(0, 10));
  const [serviceTime, setServiceTime] = useState("13:00");
  const [guestCount, setGuestCount] = useState(50);
  const [venueName, setVenueName] = useState("");
  const [venueAddress, setVenueAddress] = useState("");
  const [serviceStyle, setServiceStyle] = useState("Buffet & Chafing Service");
  const [notes, setNotes] = useState("");
  const [lines, setLines] = useState<CateringLine[]>([]);
  const [selectedDishId, setSelectedDishId] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [createdRef, setCreatedRef] = useState("");
  const [error, setError] = useState("");

  useEffect(() => {
    api.get<{ data: CateringOptionsPayload }>("/catering/options").then((res) => {
      const opts = res.data.data;
      setEventTypes(opts.event_types ?? []);
      setServiceStyles(opts.service_styles ?? []);
      if (typeof opts.min_lead_days === "number") {
        setMinLeadDays(opts.min_lead_days);
      }
      if (opts.event_types?.length && !opts.event_types.includes("Corporate Summit")) {
        setEventType(opts.event_types[0]);
      }
    }).catch(() => undefined);

    api.get<ApiResponse<DeliveryZone[]>>("/delivery-zones").then((res) => {
      const list = res.data?.data ?? [];
      setZones(list);
      if (list[0]) setDeliveryZoneId(String(list[0].id));
    }).catch(() => undefined);

    api.get<ApiResponse<MenuCategory[]>>("/menu").then((res) => {
      const items = (res.data?.data ?? []).flatMap((cat) => cat.available_items ?? []);
      setMenuItems(items);
      if (items[0]) setSelectedDishId(String(items[0].id));
    }).catch(() => undefined);
  }, []);

  const minDate = new Date(Date.now() + minLeadDays * 86400_000).toISOString().slice(0, 10);

  const addDishLine = () => {
    const target = menuItems.find((m) => String(m.id) === selectedDishId);
    if (!target) return;
    setLines((prev) => {
      if (prev.some((l) => l.menu_item_id === target.id)) {
        return prev.map((l) => (l.menu_item_id === target.id ? { ...l, quantity: l.quantity + 10 } : l));
      }
      return [...prev, { menu_item_id: target.id, name: target.name, quantity: 25, notes: "" }];
    });
  };

  async function ensureSignedIn(): Promise<boolean> {
    if (customerToken()) return true;
    const createAccount = await confirm({
      title: "Sign in to request catering",
      message: "Create a free account or sign in to submit a catering enquiry and follow its progress.",
      confirmLabel: "Create account",
    });
    if (createAccount) navigate("/account/register");
    return false;
  }

  async function submit(event: FormEvent) {
    event.preventDefault();

    if (!await ensureSignedIn()) return;

    setSubmitting(true);
    setError("");
    try {
      const res = await api.post<{ data: { reference: string } }>("/catering/requests", {
        request_type: requestType,
        event_name: eventName.trim() || `${eventType} enquiry`,
        event_type: requestType === "event" ? eventType : undefined,
        event_date: eventDate,
        service_time: serviceTime || undefined,
        guest_count: requestType === "event" ? guestCount : undefined,
        venue_name: venueName.trim() || undefined,
        venue_address: venueAddress.trim() || undefined,
        fulfilment_method: fulfilmentMethod,
        delivery_zone_id: fulfilmentMethod === "delivery" && deliveryZoneId ? Number(deliveryZoneId) : undefined,
        contact_name: contactName,
        contact_email: contactEmail,
        contact_phone: contactPhone,
        additional_info: [requestType === "event" ? serviceStyle : "Bulk Order", notes].filter(Boolean).join(" · "),
        items: lines.length > 0
          ? lines.map((l) => ({ menu_item_id: l.menu_item_id, quantity: l.quantity, notes: l.notes.trim() || undefined }))
          : undefined,
        idempotency_key: `cat-${eventDate}-${contactEmail.trim().toLowerCase()}-${Date.now()}`,
      });
      setCreatedRef(res.data.data.reference);
    } catch (err: unknown) {
      const response = (err as { response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } } })?.response;
      const firstFieldError = response?.data?.errors ? Object.values(response.data.errors)[0]?.[0] : undefined;
      setError(firstFieldError || response?.data?.message || "Could not submit your catering enquiry. Please check required fields.");
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <MotionPage className="max-w-[1440px] mx-auto px-4 md:px-6 lg:px-10 py-10 md:py-12">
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
              <p className="text-sm text-[var(--color-text)]">
                Your enquiry reference is <strong className="font-mono">{createdRef}</strong>. Please copy and save it — our catering coordinator will prepare a bespoke quotation shortly.
              </p>
              <div className="flex flex-wrap items-center gap-3">
                <CopyButton value={createdRef} label="Copy Reference" />
                <Link to={`/catering/track?ref=${encodeURIComponent(createdRef)}&email=${encodeURIComponent(contactEmail)}`} className="btn-accent">Track Status</Link>
                <button type="button" onClick={() => setCreatedRef("")} className="btn-ghost">Submit Another</button>
              </div>
            </div>
          ) : (
            <form onSubmit={submit} className="pub-card p-6 md:p-8 space-y-6 shadow-[var(--shadow-sm)]">
              {error && <p role="alert" className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3.5 text-sm text-rose-700 dark:text-rose-300">{error}</p>}

              <div className="grid grid-cols-2 gap-3" role="tablist" aria-label="Request type">
                {([
                  { id: "event", label: "Event Catering" },
                  { id: "bulk", label: "Bulk Food Order" },
                ] as const).map((opt) => (
                  <button
                    key={opt.id}
                    type="button"
                    role="tab"
                    aria-selected={requestType === opt.id}
                    onClick={() => setRequestType(opt.id)}
                    className={`rounded-2xl border p-3.5 text-left text-sm font-extrabold transition-all ${
                      requestType === opt.id
                        ? "border-[var(--color-accent)] bg-[var(--accent-bg)] text-[var(--color-text)]"
                        : "border-[var(--color-border)] text-[var(--color-text-secondary)]"
                    }`}
                  >
                    {opt.label}
                  </button>
                ))}
              </div>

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
                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Event / Order Title
                  <input value={eventName} onChange={(e) => setEventName(e.target.value)} className="pub-input mt-1.5" placeholder="Annual Founders Luncheon" />
                </label>
                {requestType === "event" ? (
                  <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Event Type
                    <select value={eventType} onChange={(e) => setEventType(e.target.value)} className="pub-input mt-1.5">
                      {(eventTypes.length ? eventTypes : ["Corporate Summit", "Wedding Reception", "Birthday Celebration"]).map((t) => (
                        <option key={t} value={t}>{t}</option>
                      ))}
                    </select>
                  </label>
                ) : (
                  <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Fulfilment
                    <select value={fulfilmentMethod} onChange={(e) => setFulfilmentMethod(e.target.value as "collection" | "delivery")} className="pub-input mt-1.5">
                      <option value="collection">Restaurant Collection</option>
                      <option value="delivery">Venue Delivery</option>
                    </select>
                  </label>
                )}

                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Event Date *
                  <input type="date" min={minDate} required value={eventDate} onChange={(e) => setEventDate(e.target.value)} className="pub-input mt-1.5" />
                </label>
                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Service Time
                  <input type="time" value={serviceTime} onChange={(e) => setServiceTime(e.target.value)} className="pub-input mt-1.5" />
                </label>

                {requestType === "event" && (
                  <>
                    <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Service Style
                      <select value={serviceStyle} onChange={(e) => setServiceStyle(e.target.value)} className="pub-input mt-1.5">
                        {(serviceStyles.length ? serviceStyles : ["Buffet & Chafing Service", "Plated Fine Dining", "Drop-off Executive Trays"]).map((s) => (
                          <option key={s} value={s}>{s}</option>
                        ))}
                      </select>
                    </label>
                    <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Estimated Guests *
                      <input type="number" min={1} required value={guestCount} onChange={(e) => setGuestCount(Number(e.target.value))} className="pub-input mt-1.5" />
                    </label>
                    <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Fulfilment Method
                      <select value={fulfilmentMethod} onChange={(e) => setFulfilmentMethod(e.target.value as "collection" | "delivery")} className="pub-input mt-1.5">
                        <option value="collection">Collection / TBD</option>
                        <option value="delivery">Delivery to Venue</option>
                      </select>
                    </label>
                  </>
                )}

                {fulfilmentMethod === "delivery" && zones.length > 0 && (
                  <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Delivery Zone *
                    <select value={deliveryZoneId} onChange={(e) => setDeliveryZoneId(e.target.value)} className="pub-input mt-1.5">
                      {zones.map((z) => (
                        <option key={z.id} value={z.id}>{z.name} — {formatCedis(z.delivery_fee)}</option>
                      ))}
                    </select>
                  </label>
                )}
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Venue Name
                  <input value={venueName} onChange={(e) => setVenueName(e.target.value)} className="pub-input mt-1.5" placeholder="Accra International Conference Centre" />
                </label>
                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                  Venue Address {fulfilmentMethod === "delivery" ? "*" : ""}
                  <input required={fulfilmentMethod === "delivery"} value={venueAddress} onChange={(e) => setVenueAddress(e.target.value)} className="pub-input mt-1.5" placeholder="Conference hall or street address in Accra" />
                </label>
              </div>

              {menuItems.length > 0 && (
                <div className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/50 p-4 space-y-3">
                  <p className="text-xs font-bold uppercase tracking-wider text-[var(--color-accent)]">Requested Dishes &amp; Packages (Optional)</p>
                  <div className="flex flex-col sm:flex-row gap-2">
                    <select
                      aria-label="Select dish or package"
                      value={selectedDishId}
                      onChange={(e) => setSelectedDishId(e.target.value)}
                      className="pub-input flex-1"
                    >
                      {menuItems.map((m) => (
                        <option key={m.id} value={m.id}>{m.name} ({formatCedis(m.price)})</option>
                      ))}
                    </select>
                    <button type="button" onClick={addDishLine} className="btn-ghost shrink-0">
                      <Plus size={15} /> Add Dish
                    </button>
                  </div>
                  {lines.length > 0 && (
                    <ul className="space-y-2 pt-1">
                      {lines.map((line, index) => (
                        <li key={line.menu_item_id} className="flex flex-wrap items-center gap-2 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] p-2.5 text-sm">
                          <span className="font-bold flex-1 min-w-[140px]">{line.name}</span>
                          <input
                            type="number"
                            min={1}
                            value={line.quantity}
                            onChange={(e) => {
                              const nextQty = Math.max(1, Number(e.target.value) || 1);
                              setLines((prev) => prev.map((l, i) => (i === index ? { ...l, quantity: nextQty } : l)));
                            }}
                            aria-label={`Quantity for ${line.name}`}
                            className="pub-input !w-20 !py-1.5 text-center tabular-nums"
                          />
                          <input
                            value={line.notes}
                            onChange={(e) => {
                              const val = e.target.value;
                              setLines((prev) => prev.map((l, i) => (i === index ? { ...l, notes: val } : l)));
                            }}
                            placeholder="Portion or spice note"
                            className="pub-input !w-44 !py-1.5 text-xs"
                          />
                          <button
                            type="button"
                            onClick={() => setLines((prev) => prev.filter((_, i) => i !== index))}
                            aria-label={`Remove ${line.name}`}
                            className="h-8 w-8 rounded-lg text-[var(--color-danger)] flex items-center justify-center hover:bg-rose-500/10"
                          >
                            <Trash2 size={14} />
                          </button>
                        </li>
                      ))}
                    </ul>
                  )}
                </div>
              )}

              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Menu Preferences &amp; Dietary Notes
                <textarea rows={4} value={notes} onChange={(e) => setNotes(e.target.value)} className="pub-input mt-1.5" placeholder="Preferred dishes, vegetarian counts, beverage service..." />
              </label>

              <motion.button
                type="submit"
                onClick={(event) => {
                  if (customerToken()) return;
                  event.preventDefault();
                  void ensureSignedIn();
                }}
                disabled={submitting}
                whileHover={reduce || submitting ? undefined : { y: -1 }}
                whileTap={reduce || submitting ? undefined : { scale: 0.98 }}
                transition={SD_SPRING}
                className="btn-accent w-full sm:w-auto"
              >
                <ChefHat size={16} /> {submitting ? "Submitting..." : "Request Catering Quote"}
              </motion.button>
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
    </MotionPage>
  );
}
