import { useEffect, useMemo, useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import { Minus, Plus, PartyPopper, UtensilsCrossed } from "lucide-react";
import { cachedGet } from "@/lib/api";
import customerApi from "@/lib/customerApi";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import type { ApiResponse, DeliveryZone, MenuCategory, MenuItem } from "@/types/api";

type CateringOptions = { event_types: string[]; min_lead_days: number; request_types: string[]; fulfilment_methods: string[] };
type SelectedLine = { menu_item_id: number; name: string; price: string; quantity: number };
type Result = { reference: string; access_token: string | null; signed_in: boolean };

const field = "min-h-11 w-full rounded-xl border bg-[var(--color-surface)] px-3 text-sm text-[var(--color-text)] outline-none focus:border-[var(--color-accent)]";
const border = { borderColor: "var(--color-border)" } as const;
const label = "text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]";

const eventTypeLabels: Record<string, string> = {
  wedding: "Wedding", funeral: "Funeral", birthday: "Birthday party", conference: "Conference",
  corporate_function: "Corporate function", church_programme: "Church programme",
  private_event: "Private event", family_gathering: "Family gathering", bulk_order: "Bulk food order", other: "Other",
};

function money(value: number): string {
  return `GH₵ ${value.toFixed(2)}`;
}

export default function CateringRequestPage() {
  const { content } = useRestaurantContent();
  const [options, setOptions] = useState<CateringOptions>({ event_types: [], min_lead_days: 0, request_types: [], fulfilment_methods: [] });
  const [categories, setCategories] = useState<MenuCategory[]>([]);
  const [zones, setZones] = useState<DeliveryZone[]>([]);
  const [lines, setLines] = useState<Record<number, SelectedLine>>({});
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [result, setResult] = useState<Result | null>(null);
  const [form, setForm] = useState({
    request_type: "event", event_name: "", event_type: "wedding", event_date: "", service_time: "",
    guest_count: "", venue_name: "", venue_address: "", area: "", fulfilment_method: "delivery",
    delivery_zone_id: "", contact_name: "", contact_phone: "", contact_email: "",
    additional_info: "", special_instructions: "",
  });

  useEffect(() => {
    void cachedGet<ApiResponse<CateringOptions>>("/catering/options").then((r) => setOptions(r.data.data)).catch(() => undefined);
    void cachedGet<ApiResponse<MenuCategory[]>>("/menu").then((r) => setCategories(r.data.data)).catch(() => undefined);
    void cachedGet<ApiResponse<DeliveryZone[]>>("/delivery-zones").then((r) => setZones(r.data.data)).catch(() => undefined);
  }, []);

  const minDate = useMemo(() => {
    const date = new Date();
    date.setDate(date.getDate() + (options.min_lead_days || 0));
    return date.toISOString().slice(0, 10);
  }, [options.min_lead_days]);

  const selected = Object.values(lines);
  const estimate = selected.reduce((sum, line) => sum + parseFloat(line.price || "0") * line.quantity, 0);
  const zoneFee = form.fulfilment_method === "delivery"
    ? parseFloat(zones.find((zone) => String(zone.id) === form.delivery_zone_id)?.delivery_fee ?? "0")
    : 0;

  function setValue<K extends keyof typeof form>(key: K, value: string) {
    setForm((current) => ({ ...current, [key]: value }));
  }

  function changeQuantity(item: MenuItem, delta: number) {
    setLines((current) => {
      const existing = current[item.id];
      const quantity = Math.max(0, (existing?.quantity ?? 0) + delta);
      const next = { ...current };
      if (quantity === 0) delete next[item.id];
      else next[item.id] = { menu_item_id: item.id, name: item.name, price: item.price, quantity };
      return next;
    });
  }

  function setQuantity(item: MenuItem, raw: string) {
    const quantity = Math.max(0, Math.min(100000, Math.floor(Number(raw) || 0)));
    setLines((current) => {
      const next = { ...current };
      if (quantity === 0) delete next[item.id];
      else next[item.id] = { menu_item_id: item.id, name: item.name, price: item.price, quantity };
      return next;
    });
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    setError("");
    if (selected.length === 0) {
      setError("Select at least one menu item for your event.");
      return;
    }
    setBusy(true);
    try {
      const payload = {
        ...form,
        guest_count: form.guest_count ? Number(form.guest_count) : undefined,
        delivery_zone_id: form.fulfilment_method === "delivery" ? Number(form.delivery_zone_id) : undefined,
        items: selected.map((line) => ({ menu_item_id: line.menu_item_id, quantity: line.quantity })),
      };
      const response = await customerApi.post<{ data: Result }>("/catering/requests", payload);
      setResult(response.data.data);
      window.scrollTo({ top: 0, behavior: "smooth" });
    } catch (exception: unknown) {
      const data = (exception as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } }).response?.data;
      const firstError = data?.errors ? Object.values(data.errors)[0]?.[0] : undefined;
      setError(firstError || data?.message || "We could not submit your catering request. Please check the details and try again.");
    } finally {
      setBusy(false);
    }
  }

  if (result) {
    return (
      <main className="mx-auto max-w-3xl space-y-5 px-4 py-10 sm:px-6">
        <div className="rounded-2xl border bg-[var(--color-surface)] p-6 text-center" style={border}>
          <PartyPopper className="mx-auto mb-3 text-[var(--color-accent)]" size={40} />
          <h1 className="text-2xl font-bold text-[var(--color-text)]">Your catering request is in</h1>
          <p className="mt-2 text-sm text-[var(--color-text-secondary)]">
            Our team will review your requirements and prepare a quotation. Keep this reference safe.
          </p>
          <p className="mt-4 rounded-xl bg-[var(--color-surface-secondary)] px-4 py-3 font-mono text-lg font-bold tracking-wide text-[var(--color-text)]">{result.reference}</p>
          {result.signed_in ? (
            <p className="mt-3 text-sm text-[var(--color-text-secondary)]">Track it any time from your account.</p>
          ) : (
            <p className="mt-3 text-sm text-[var(--color-text-secondary)]">Use this reference and your email address to follow up or approve a quotation.</p>
          )}
          <div className="mt-5 flex flex-wrap justify-center gap-2">
            <Link to={`/catering/track?reference=${encodeURIComponent(result.reference)}`} className="inline-flex min-h-11 items-center rounded-xl bg-[var(--color-accent)] px-5 text-sm font-semibold text-white no-underline">Track this request</Link>
            <Link to="/menu" className="inline-flex min-h-11 items-center rounded-xl border px-5 text-sm font-semibold text-[var(--color-text)] no-underline" style={border}>Back to menu</Link>
          </div>
        </div>
        <p className="text-center text-xs text-[var(--color-text-secondary)]">
          Need to speak to us? Call {content.restaurant_phone} or email {content.restaurant_email}.
        </p>
      </main>
    );
  }

  return (
    <main className="mx-auto max-w-6xl px-4 py-8 sm:px-6">
      <header className="mb-6">
        <p className="text-xs font-bold uppercase tracking-[0.2em] text-[var(--color-accent)]">Event catering &amp; bulk orders</p>
        <h1 className="mt-2 text-3xl font-bold text-[var(--color-text)]">Plan food for your occasion</h1>
        <p className="mt-2 max-w-2xl text-sm text-[var(--color-text-secondary)]">
          Tell us about your event and choose from our menu. We review every request, confirm availability and send you a quotation to approve.
          {options.min_lead_days > 0 && <span className="block mt-1">Please place requests at least {options.min_lead_days} day(s) before the event.</span>}
        </p>
      </header>

      {error && <p role="alert" className="mb-4 rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}

      <form onSubmit={submit} className="grid gap-6 lg:grid-cols-[1.35fr_1fr]">
        <div className="space-y-5">
          <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={border}>
            <h2 className="mb-4 text-lg font-bold text-[var(--color-text)]">Event details</h2>
            <div className="grid gap-4 sm:grid-cols-2">
              <div className="sm:col-span-2">
                <label className={label} htmlFor="request_type">Request type</label>
                <select id="request_type" className={`${field} mt-1`} style={border} value={form.request_type} onChange={(e) => setValue("request_type", e.target.value)}>
                  <option value="event">Event catering</option>
                  <option value="bulk">One-off bulk food order</option>
                </select>
              </div>
              <div className="sm:col-span-2">
                <label className={label} htmlFor="event_name">Event or order name</label>
                <input id="event_name" className={`${field} mt-1`} style={border} required minLength={2} value={form.event_name} onChange={(e) => setValue("event_name", e.target.value)} placeholder="e.g. Mensah wedding reception" />
              </div>
              <div>
                <label className={label} htmlFor="event_type">Occasion</label>
                <select id="event_type" className={`${field} mt-1`} style={border} value={form.event_type} onChange={(e) => setValue("event_type", e.target.value)}>
                  {(options.event_types.length ? options.event_types : Object.keys(eventTypeLabels)).map((type) => <option key={type} value={type}>{eventTypeLabels[type] ?? type}</option>)}
                </select>
              </div>
              <div>
                <label className={label} htmlFor="event_date">Event date</label>
                <input id="event_date" type="date" className={`${field} mt-1`} style={border} required min={minDate} value={form.event_date} onChange={(e) => setValue("event_date", e.target.value)} />
              </div>
              <div>
                <label className={label} htmlFor="service_time">Service time</label>
                <input id="service_time" type="time" className={`${field} mt-1`} style={border} value={form.service_time} onChange={(e) => setValue("service_time", e.target.value)} />
              </div>
              <div>
                <label className={label} htmlFor="guest_count">Estimated guests</label>
                <input id="guest_count" type="number" min={1} className={`${field} mt-1`} style={border} required={form.request_type === "event"} value={form.guest_count} onChange={(e) => setValue("guest_count", e.target.value)} placeholder="e.g. 120" />
              </div>
              <div className="sm:col-span-2">
                <label className={label} htmlFor="fulfilment_method">Delivery or collection</label>
                <select id="fulfilment_method" className={`${field} mt-1`} style={border} value={form.fulfilment_method} onChange={(e) => setValue("fulfilment_method", e.target.value)}>
                  <option value="delivery">Deliver to the venue</option>
                  <option value="collection">We will collect from the restaurant</option>
                </select>
              </div>
              <div>
                <label className={label} htmlFor="venue_name">Venue name</label>
                <input id="venue_name" className={`${field} mt-1`} style={border} value={form.venue_name} onChange={(e) => setValue("venue_name", e.target.value)} placeholder="e.g. Royal Palm Hall" />
              </div>
              <div>
                <label className={label} htmlFor="area">Area / locality</label>
                <input id="area" className={`${field} mt-1`} style={border} value={form.area} onChange={(e) => setValue("area", e.target.value)} placeholder="e.g. East Legon" />
              </div>
              {form.fulfilment_method === "delivery" && (
                <>
                  <div className="sm:col-span-2">
                    <label className={label} htmlFor="venue_address">Venue address</label>
                    <input id="venue_address" className={`${field} mt-1`} style={border} required value={form.venue_address} onChange={(e) => setValue("venue_address", e.target.value)} placeholder="Street, landmark, directions" />
                  </div>
                  <div className="sm:col-span-2">
                    <label className={label} htmlFor="delivery_zone_id">Delivery zone</label>
                    <select id="delivery_zone_id" className={`${field} mt-1`} style={border} required value={form.delivery_zone_id} onChange={(e) => setValue("delivery_zone_id", e.target.value)}>
                      <option value="">Select the venue zone</option>
                      {zones.map((zone) => <option key={zone.id} value={zone.id}>{zone.name} — {money(parseFloat(zone.delivery_fee))}</option>)}
                    </select>
                  </div>
                </>
              )}
            </div>
          </section>

          <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={border}>
            <h2 className="mb-1 text-lg font-bold text-[var(--color-text)]">Contact details</h2>
            <p className="mb-4 text-sm text-[var(--color-text-secondary)]">We use these to confirm your request and quotation.</p>
            <div className="grid gap-4 sm:grid-cols-2">
              <div>
                <label className={label} htmlFor="contact_name">Contact name</label>
                <input id="contact_name" className={`${field} mt-1`} style={border} required value={form.contact_name} onChange={(e) => setValue("contact_name", e.target.value)} />
              </div>
              <div>
                <label className={label} htmlFor="contact_phone">Phone number</label>
                <input id="contact_phone" className={`${field} mt-1`} style={border} required value={form.contact_phone} onChange={(e) => setValue("contact_phone", e.target.value)} placeholder="024 000 0000" />
              </div>
              <div className="sm:col-span-2">
                <label className={label} htmlFor="contact_email">Email address</label>
                <input id="contact_email" type="email" className={`${field} mt-1`} style={border} required value={form.contact_email} onChange={(e) => setValue("contact_email", e.target.value)} />
              </div>
              <div className="sm:col-span-2">
                <label className={label} htmlFor="additional_info">Anything else we should know?</label>
                <textarea id="additional_info" className="mt-1 min-h-20 w-full rounded-xl border bg-[var(--color-surface)] p-3 text-sm" style={border} maxLength={3000} value={form.additional_info} onChange={(e) => setValue("additional_info", e.target.value)} placeholder="Serving style, dietary needs, venue access…" />
              </div>
              <div className="sm:col-span-2">
                <label className={label} htmlFor="special_instructions">Special instructions</label>
                <textarea id="special_instructions" className="mt-1 min-h-20 w-full rounded-xl border bg-[var(--color-surface)] p-3 text-sm" style={border} maxLength={3000} value={form.special_instructions} onChange={(e) => setValue("special_instructions", e.target.value)} placeholder="Preparation notes for the kitchen" />
              </div>
            </div>
          </section>
        </div>

        <aside className="space-y-4 lg:sticky lg:top-24 lg:self-start">
          <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={border}>
            <h2 className="flex items-center gap-2 text-lg font-bold text-[var(--color-text)]"><UtensilsCrossed size={20} /> Choose your menu</h2>
            <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Prices shown are per item. Your final quotation is confirmed by our team.</p>
            <div className="mt-4 max-h-[26rem] space-y-4 overflow-y-auto pr-1">
              {categories.map((category) => {
                const items = category.available_items ?? [];
                if (items.length === 0) return null;
                return (
                  <div key={category.id}>
                    <h3 className="mb-2 text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">{category.name}</h3>
                    <div className="space-y-2">
                      {items.map((item) => {
                        const line = lines[item.id];
                        return (
                          <div key={item.id} className="rounded-xl border p-3" style={border}>
                            <div className="flex items-start justify-between gap-3">
                              <div>
                                <p className="text-sm font-semibold text-[var(--color-text)]">{item.name}</p>
                                <p className="text-xs text-[var(--color-text-secondary)]">{money(parseFloat(item.price))}</p>
                              </div>
                              <div className="flex items-center gap-1">
                                <button type="button" aria-label={`Remove one ${item.name}`} onClick={() => changeQuantity(item, -1)} className="grid h-8 w-8 place-items-center rounded-lg border" style={border}><Minus size={14} /></button>
                                <input aria-label={`Quantity for ${item.name}`} type="number" min={0} value={line?.quantity ?? 0} onChange={(e) => setQuantity(item, e.target.value)} className="h-8 w-14 rounded-lg border bg-[var(--color-surface)] text-center text-sm" style={border} />
                                <button type="button" aria-label={`Add one ${item.name}`} onClick={() => changeQuantity(item, 1)} className="grid h-8 w-8 place-items-center rounded-lg border" style={border}><Plus size={14} /></button>
                              </div>
                            </div>
                          </div>
                        );
                      })}
                    </div>
                  </div>
                );
              })}
            </div>
          </section>

          <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={border}>
            <h2 className="text-lg font-bold text-[var(--color-text)]">Your selection</h2>
            {selected.length === 0 ? (
              <p className="mt-2 text-sm text-[var(--color-text-secondary)]">No items selected yet.</p>
            ) : (
              <ul className="mt-3 space-y-2 text-sm">
                {selected.map((line) => <li key={line.menu_item_id} className="flex justify-between gap-3"><span className="text-[var(--color-text)]">{line.quantity} × {line.name}</span><span className="font-semibold text-[var(--color-text)]">{money(parseFloat(line.price) * line.quantity)}</span></li>)}
              </ul>
            )}
            <div className="mt-4 space-y-1 border-t pt-3 text-sm" style={{ borderColor: "var(--color-border)" }}>
              <p className="flex justify-between"><span className="text-[var(--color-text-secondary)]">Estimated food</span><span className="font-semibold">{money(estimate)}</span></p>
              {zoneFee > 0 && <p className="flex justify-between"><span className="text-[var(--color-text-secondary)]">Delivery (zone fee)</span><span className="font-semibold">{money(zoneFee)}</span></p>}
              <p className="flex justify-between text-base font-bold"><span>Estimated total</span><span>{money(estimate + zoneFee)}</span></p>
              <p className="pt-1 text-xs text-[var(--color-text-secondary)]">Estimate only — a staff quotation confirms prices, taxes and charges.</p>
            </div>
            <button type="submit" disabled={busy} className="mt-4 min-h-11 w-full rounded-xl bg-[var(--color-accent)] px-4 text-sm font-bold text-white disabled:opacity-60">{busy ? "Sending request…" : "Submit catering request"}</button>
            <p className="mt-3 text-center text-xs text-[var(--color-text-secondary)]">Already sent a request? <Link to="/catering/track" className="font-semibold text-[var(--color-accent)]">Track it here</Link></p>
          </section>
        </aside>
      </form>
    </main>
  );
}
