import { useEffect, useMemo, useState, type FormEvent } from "react";
import { Link, useNavigate, useParams, useSearchParams } from "react-router-dom";
import customerApi from "@/lib/customerApi";

type MenuItem = { id: number; name: string; description: string | null; unit_price: string; available_days: number[]; is_enabled: boolean };
type Menu = { id: number; title: string; week_start: string; week_end: string; cutoff_passed: boolean; items: MenuItem[] };
type Zone = { id: number; name: string; delivery_fee: string };
type Address = { id: number; label: string | null; address_line: string; area: string | null; city: string | null; is_default: boolean };

/** One actual delivery occurrence: a service date plus the location served. */
type Occurrence = { key: string; date: string; fulfilment: "collection" | "delivery"; zoneId: string; address: string };

function weekDates(start: string, end: string): string[] {
  const dates: string[] = [];
  const from = new Date(`${start}T00:00:00Z`);
  const to = new Date(`${end}T00:00:00Z`);
  for (let cursor = new Date(from); cursor <= to; cursor.setUTCDate(cursor.getUTCDate() + 1)) {
    dates.push(cursor.toISOString().slice(0, 10));
  }
  return dates;
}

function isoWeekday(date: string): number {
  const day = new Date(`${date}T00:00:00Z`).getUTCDay();
  return day === 0 ? 7 : day;
}

function formatDate(date: string): string {
  return new Date(`${date}T00:00:00Z`).toLocaleDateString(undefined, { weekday: "long", day: "numeric", month: "short", timeZone: "UTC" });
}

function newKey(): string {
  return `occ-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
}

export default function CorporateNewOrderPage() {
  const { organisationId } = useParams();
  const [searchParams] = useSearchParams();
  const navigate = useNavigate();

  const [menus, setMenus] = useState<Menu[]>([]);
  const [zones, setZones] = useState<Zone[]>([]);
  const [addresses, setAddresses] = useState<Address[]>([]);
  const [menuId, setMenuId] = useState<number | null>(null);
  const [occurrences, setOccurrences] = useState<Occurrence[]>([]);
  const [quantities, setQuantities] = useState<Record<string, string>>({});
  const [recipients, setRecipients] = useState<Record<string, string>>({});
  const [contact, setContact] = useState({ name: "", phone: "", email: "" });
  const [notes, setNotes] = useState("");
  const [idempotencyKey] = useState(() => `corp-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`);
  const [loading, setLoading] = useState(true);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState("");

  useEffect(() => {
    if (!organisationId) return;
    Promise.all([
      customerApi.get<{ data: Menu[] }>(`/customer/organisations/${organisationId}/weekly-menus`),
      customerApi.get<{ data: Zone[] }>("/delivery-zones"),
      customerApi.get<{ data: Address[] }>("/customer/addresses"),
      customerApi.get<{ data: { name: string; phone: string; email: string | null } }>("/customer/profile"),
    ]).then(([menuResponse, zoneResponse, addressResponse, profileResponse]) => {
      const list = menuResponse.data.data;
      setMenus(list);
      const requested = Number(searchParams.get("menu"));
      const initial = list.find((menu) => menu.id === requested) ?? list[0];
      setMenuId(initial?.id ?? null);
      setZones(zoneResponse.data.data);
      setAddresses(addressResponse.data.data);
      setContact({
        name: profileResponse.data.data.name ?? "",
        phone: profileResponse.data.data.phone ?? "",
        email: profileResponse.data.data.email ?? "",
      });
    }).catch(() => setError("We could not prepare the weekly order form. Please try again."))
      .finally(() => setLoading(false));
  }, [organisationId, searchParams]);

  const menu = menus.find((row) => row.id === menuId) ?? null;
  const availableDates = useMemo(() => {
    if (!menu) return [];
    const today = new Date().toISOString().slice(0, 10);
    return weekDates(menu.week_start, menu.week_end).filter((date) => date >= today);
  }, [menu]);

  const itemsFor = (date: string) =>
    (menu?.items ?? []).filter((item) => item.is_enabled && (item.available_days.length === 0 || item.available_days.includes(isoWeekday(date))));

  const selectedDates = useMemo(
    () => Array.from(new Set(occurrences.map((row) => row.date))).sort(),
    [occurrences],
  );

  const zoneFor = (occurrence: Occurrence) => zones.find((row) => String(row.id) === occurrence.zoneId) ?? null;

  const occurrenceSubtotal = (occurrence: Occurrence) => itemsFor(occurrence.date).reduce((sum, item) => {
    const qty = Number(quantities[`${occurrence.key}|${item.id}`] ?? 0);
    return sum + (qty > 0 ? qty * Number(item.unit_price) : 0);
  }, 0);

  const subtotal = occurrences.reduce((sum, occurrence) => sum + occurrenceSubtotal(occurrence), 0);
  const deliveryOccurrences = occurrences.filter((occurrence) => occurrence.fulfilment === "delivery");
  const deliveryFee = deliveryOccurrences.reduce((sum, occurrence) => sum + Number(zoneFor(occurrence)?.delivery_fee ?? 0), 0);
  const total = subtotal + deliveryFee;

  function addOccurrence(date: string) {
    setOccurrences((current) => [...current, { key: newKey(), date, fulfilment: "collection", zoneId: "", address: "" }]);
  }

  function addDeliveryOn(date: string) {
    setOccurrences((current) => [...current, { key: newKey(), date, fulfilment: "delivery", zoneId: "", address: "" }]);
  }

  function updateOccurrence(key: string, patch: Partial<Occurrence>) {
    setOccurrences((current) => current.map((row) => (row.key === key ? { ...row, ...patch } : row)));
  }

  function removeOccurrence(key: string) {
    setOccurrences((current) => current.filter((row) => row.key !== key));
    setQuantities((current) => Object.fromEntries(Object.entries(current).filter(([id]) => !id.startsWith(`${key}|`))));
    setRecipients((current) => Object.fromEntries(Object.entries(current).filter(([id]) => !id.startsWith(`${key}|`))));
  }

  function toggleDate(date: string) {
    if (selectedDates.includes(date)) {
      setOccurrences((current) => current.filter((row) => row.date !== date));
      return;
    }
    addOccurrence(date);
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (!organisationId || !menu) return;
    setError("");

    const days = occurrences.map((occurrence) => ({
      service_date: occurrence.date,
      fulfilment_method: occurrence.fulfilment,
      delivery_zone_id: occurrence.fulfilment === "delivery" ? Number(occurrence.zoneId) : null,
      delivery_address: occurrence.fulfilment === "delivery" ? occurrence.address.trim() : null,
      items: itemsFor(occurrence.date)
        .map((item) => ({
          weekly_menu_item_id: item.id,
          quantity: Number(quantities[`${occurrence.key}|${item.id}`] ?? 0),
          recipient_name: recipients[`${occurrence.key}|${item.id}`]?.trim() || null,
        }))
        .filter((item) => item.quantity > 0),
    })).filter((day) => day.items.length > 0);

    if (days.length === 0) { setError("Select at least one service date and meal quantity."); return; }
    if (days.some((day) => day.fulfilment_method === "delivery" && (!day.delivery_zone_id || !day.delivery_address))) {
      setError("Choose a delivery zone and enter a delivery address for every delivery location.");
      return;
    }
    if (!contact.name.trim() || !contact.phone.trim()) { setError("Enter the contact name and telephone number for this order."); return; }

    const firstDelivery = days.find((day) => day.fulfilment_method === "delivery");

    setSubmitting(true);
    try {
      const response = await customerApi.post<{ data: { reference: string } }>(`/customer/organisations/${organisationId}/corporate-orders`, {
        weekly_menu_id: menu.id,
        fulfilment_method: firstDelivery ? "delivery" : "collection",
        delivery_zone_id: firstDelivery?.delivery_zone_id ?? null,
        delivery_address: firstDelivery?.delivery_address ?? null,
        contact_name: contact.name.trim(),
        contact_phone: contact.phone.trim(),
        contact_email: contact.email.trim() || null,
        notes: notes.trim() || null,
        idempotency_key: idempotencyKey,
        days,
      });
      navigate(`/account/corporate/${organisationId}/orders/${response.data.data.reference}`);
    } catch (exception) {
      const message = (exception as { response?: { data?: { message?: string } } }).response?.data?.message;
      setError(message ?? "The order could not be submitted. Please review the details and try again.");
    } finally {
      setSubmitting(false);
    }
  }

  if (loading) return <main className="p-10 text-center text-sm text-[var(--color-text-secondary)]">Preparing the weekly order form…</main>;

  return (
    <main className="mx-auto max-w-4xl space-y-5 px-4 py-8 sm:px-6">
      <div>
        <Link to={`/account/corporate/${organisationId}/menu`} className="text-sm font-semibold text-[var(--color-accent)]">← Weekly menus</Link>
        <h1 className="mt-2 text-2xl font-bold text-[var(--color-text)]">New weekly meal order</h1>
        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Choose the service dates, meals and recipients. All prices are confirmed by the restaurant.</p>
      </div>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}

      {menus.length === 0 ? (
        <p className="rounded-xl border bg-[var(--color-surface)] p-5 text-sm text-[var(--color-text-secondary)]" style={{ borderColor: "var(--color-border)" }}>
          No published weekly menu is available for this organisation right now.
        </p>
      ) : (
        <form onSubmit={submit} className="space-y-5">
          <section className="space-y-3 rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
            <label className="block text-sm font-semibold text-[var(--color-text)]">
              Weekly menu
              <select value={menuId ?? ""} onChange={(event) => { setMenuId(Number(event.target.value)); setOccurrences([]); setQuantities({}); setRecipients({}); }}
                className="mt-1 min-h-11 w-full rounded-xl border bg-[var(--color-input-background)] px-3 text-sm" style={{ borderColor: "var(--color-border)" }}>
                {menus.map((row) => <option key={row.id} value={row.id}>{row.title} ({row.week_start} – {row.week_end})</option>)}
              </select>
            </label>
            {menu?.cutoff_passed && <p className="text-sm text-[var(--color-danger)]">Ordering for this menu has closed.</p>}

            <div>
              <p className="text-sm font-semibold text-[var(--color-text)]">Service dates</p>
              <div className="mt-2 flex flex-wrap gap-2">
                {availableDates.map((date) => (
                  <button key={date} type="button" onClick={() => toggleDate(date)}
                    className={`min-h-11 rounded-xl border px-3 text-sm font-semibold ${selectedDates.includes(date) ? "bg-[var(--color-accent)] text-white" : "bg-[var(--color-background)] text-[var(--color-text)]"}`}
                    style={{ borderColor: "var(--color-border)" }}>
                    {formatDate(date)}
                  </button>
                ))}
              </div>
              {availableDates.length === 0 && <p className="mt-2 text-sm text-[var(--color-text-secondary)]">This menu has no remaining service dates.</p>}
            </div>
          </section>

          {selectedDates.map((date) => {
            const dateOccurrences = occurrences.filter((row) => row.date === date);
            const deliveriesOnDate = dateOccurrences.filter((row) => row.fulfilment === "delivery").length;

            return (
              <section key={date} className="space-y-3 rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
                <div className="flex flex-wrap items-start justify-between gap-2">
                  <div>
                    <h2 className="font-bold text-[var(--color-text)]">{formatDate(date)}</h2>
                    <p className="text-xs text-[var(--color-text-secondary)]">
                      {deliveriesOnDate > 1 ? `${deliveriesOnDate} delivery locations on this date` : deliveriesOnDate === 1 ? "1 delivery on this date" : "Collection on this date"}
                    </p>
                  </div>
                  <button type="button" onClick={() => toggleDate(date)} className="text-xs font-semibold text-[var(--color-text-secondary)] underline">Remove date</button>
                </div>

                {dateOccurrences.map((occurrence, index) => (
                  <div key={occurrence.key} className="space-y-3 rounded-xl border p-3" style={{ borderColor: "var(--color-border)" }}>
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <p className="text-sm font-semibold text-[var(--color-text)]">
                        {occurrence.fulfilment === "delivery" ? `Delivery location ${index + 1}` : "Collection"}
                      </p>
                      <div className="flex items-center gap-2">
                        {dateOccurrences.length > 1 && (
                          <button type="button" onClick={() => removeOccurrence(occurrence.key)} className="text-xs font-semibold text-[var(--color-danger)] underline">Remove location</button>
                        )}
                      </div>
                    </div>

                    <div className="flex gap-2">
                      {(["collection", "delivery"] as const).map((method) => (
                        <button key={method} type="button" onClick={() => updateOccurrence(occurrence.key, { fulfilment: method })}
                          className={`min-h-11 flex-1 rounded-xl border px-3 text-sm font-semibold ${occurrence.fulfilment === method ? "bg-[var(--color-accent)] text-white" : "bg-[var(--color-background)] text-[var(--color-text)]"}`}
                          style={{ borderColor: "var(--color-border)" }}>
                          {method === "collection" ? "Collection" : "Delivery"}
                        </button>
                      ))}
                    </div>

                    {occurrence.fulfilment === "delivery" && (
                      <div className="grid gap-3 sm:grid-cols-2">
                        <label className="text-sm font-semibold text-[var(--color-text)]">
                          Delivery zone
                          <select value={occurrence.zoneId} onChange={(event) => updateOccurrence(occurrence.key, { zoneId: event.target.value })}
                            className="mt-1 min-h-11 w-full rounded-xl border bg-[var(--color-input-background)] px-3 text-sm" style={{ borderColor: "var(--color-border)" }}>
                            <option value="">Select a zone</option>
                            {zones.map((row) => <option key={row.id} value={row.id}>{row.name} — GH₵ {row.delivery_fee}</option>)}
                          </select>
                        </label>
                        <label className="text-sm font-semibold text-[var(--color-text)]">
                          Saved address
                          <select defaultValue="" onChange={(event) => {
                            const saved = addresses.find((row) => String(row.id) === event.target.value);
                            if (saved) updateOccurrence(occurrence.key, { address: [saved.address_line, saved.area, saved.city].filter(Boolean).join(", ") });
                          }} className="mt-1 min-h-11 w-full rounded-xl border bg-[var(--color-input-background)] px-3 text-sm" style={{ borderColor: "var(--color-border)" }}>
                            <option value="">Use a saved address…</option>
                            {addresses.map((row) => <option key={row.id} value={row.id}>{row.label ?? "Address"} — {row.address_line}</option>)}
                          </select>
                        </label>
                        <label className="text-sm font-semibold text-[var(--color-text)] sm:col-span-2">
                          Delivery address
                          <textarea value={occurrence.address} onChange={(event) => updateOccurrence(occurrence.key, { address: event.target.value })} rows={2} maxLength={500}
                            className="mt-1 w-full rounded-xl border bg-[var(--color-input-background)] px-3 py-2 text-sm" style={{ borderColor: "var(--color-border)" }} />
                        </label>
                      </div>
                    )}

                    {itemsFor(date).length === 0 && <p className="text-sm text-[var(--color-text-secondary)]">No meals are served on this date.</p>}
                    {itemsFor(date).map((item) => (
                      <div key={item.id} className="grid gap-2 sm:grid-cols-[1fr_auto_auto] sm:items-end">
                        <div>
                          <p className="text-sm font-semibold text-[var(--color-text)]">{item.name}</p>
                          <p className="text-xs text-[var(--color-text-secondary)]">GH₵ {item.unit_price} each</p>
                        </div>
                        <label className="text-xs font-semibold text-[var(--color-text-secondary)]">
                          Quantity
                          <input type="number" min={0} max={100000} inputMode="numeric" value={quantities[`${occurrence.key}|${item.id}`] ?? ""}
                            onChange={(event) => setQuantities((current) => ({ ...current, [`${occurrence.key}|${item.id}`]: event.target.value }))}
                            className="mt-1 block min-h-11 w-full rounded-xl border bg-[var(--color-input-background)] px-3 text-sm sm:w-24" style={{ borderColor: "var(--color-border)" }} />
                        </label>
                        <label className="text-xs font-semibold text-[var(--color-text-secondary)]">
                          Recipient (optional)
                          <input type="text" maxLength={120} value={recipients[`${occurrence.key}|${item.id}`] ?? ""}
                            onChange={(event) => setRecipients((current) => ({ ...current, [`${occurrence.key}|${item.id}`]: event.target.value }))}
                            placeholder="Employee name"
                            className="mt-1 block min-h-11 w-full rounded-xl border bg-[var(--color-input-background)] px-3 text-sm sm:w-48" style={{ borderColor: "var(--color-border)" }} />
                        </label>
                      </div>
                    ))}

                    <p className="text-xs text-[var(--color-text-secondary)]">
                      {occurrence.fulfilment === "delivery"
                        ? `Delivery charge GH₵ ${Number(zoneFor(occurrence)?.delivery_fee ?? 0).toFixed(2)} for this location`
                        : "No delivery charge for collection"}
                    </p>
                  </div>
                ))}

                <button type="button" onClick={() => addDeliveryOn(date)}
                  className="min-h-11 w-full rounded-xl border px-4 text-sm font-semibold text-[var(--color-text)]"
                  style={{ borderColor: "var(--color-border)" }}>
                  + Add another delivery location on this date
                </button>
              </section>
            );
          })}

          <section className="space-y-3 rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
            <h2 className="font-bold text-[var(--color-text)]">Order contact</h2>
            <div className="grid gap-3 sm:grid-cols-3">
              <label className="text-sm font-semibold text-[var(--color-text)]">Contact name
                <input value={contact.name} onChange={(event) => setContact((current) => ({ ...current, name: event.target.value }))} required maxLength={120}
                  className="mt-1 min-h-11 w-full rounded-xl border bg-[var(--color-input-background)] px-3 text-sm" style={{ borderColor: "var(--color-border)" }} />
              </label>
              <label className="text-sm font-semibold text-[var(--color-text)]">Telephone
                <input value={contact.phone} onChange={(event) => setContact((current) => ({ ...current, phone: event.target.value }))} required maxLength={30}
                  className="mt-1 min-h-11 w-full rounded-xl border bg-[var(--color-input-background)] px-3 text-sm" style={{ borderColor: "var(--color-border)" }} />
              </label>
              <label className="text-sm font-semibold text-[var(--color-text)]">Email
                <input type="email" value={contact.email} onChange={(event) => setContact((current) => ({ ...current, email: event.target.value }))} maxLength={180}
                  className="mt-1 min-h-11 w-full rounded-xl border bg-[var(--color-input-background)] px-3 text-sm" style={{ borderColor: "var(--color-border)" }} />
              </label>
            </div>
            <label className="block text-sm font-semibold text-[var(--color-text)]">Notes for the restaurant
              <textarea value={notes} onChange={(event) => setNotes(event.target.value)} rows={2} maxLength={2000}
                className="mt-1 w-full rounded-xl border bg-[var(--color-input-background)] px-3 py-2 text-sm" style={{ borderColor: "var(--color-border)" }} />
            </label>
          </section>

          <section className="space-y-2 rounded-2xl border bg-[var(--color-surface-secondary)] p-5" style={{ borderColor: "var(--color-border)" }}>
            <h2 className="font-bold text-[var(--color-text)]">Review</h2>
            <dl className="grid grid-cols-2 gap-1 text-sm">
              <dt className="text-[var(--color-text-secondary)]">Service dates</dt><dd className="text-right font-semibold">{selectedDates.length}</dd>
              <dt className="text-[var(--color-text-secondary)]">Delivery locations</dt><dd className="text-right font-semibold">{deliveryOccurrences.length}</dd>
              <dt className="text-[var(--color-text-secondary)]">Meals subtotal</dt><dd className="text-right font-semibold">GH₵ {subtotal.toFixed(2)}</dd>
              <dt className="text-[var(--color-text-secondary)]">Delivery</dt><dd className="text-right font-semibold">GH₵ {deliveryFee.toFixed(2)}</dd>
              <dt className="text-[var(--color-text)]">Total</dt><dd className="text-right text-base font-bold">GH₵ {total.toFixed(2)}</dd>
            </dl>
            <p className="text-xs text-[var(--color-text-secondary)]">Each delivery location on a date is charged once, however many employees it serves. The restaurant recalculates and confirms these totals when the order is received.</p>
          </section>

          <button type="submit" disabled={submitting || menu?.cutoff_passed}
            className="min-h-12 w-full rounded-xl bg-[var(--color-accent)] px-4 text-sm font-bold text-white disabled:opacity-60">
            {submitting ? "Submitting…" : "Submit weekly meal order"}
          </button>
        </form>
      )}
    </main>
  );
}
