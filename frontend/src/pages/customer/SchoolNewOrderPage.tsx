import { useEffect, useMemo, useState, type FormEvent } from "react";
import { Link, useNavigate, useParams, useSearchParams } from "react-router-dom";
import { ArrowLeft } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import { borderStyle, cardClass, inputClass, labelClass, primaryButtonClass, secondaryButtonClass } from "@/components/school/ui";

type MenuItem = { id: number; name: string; unit_price: string; available_days: number[]; capacity: number | null; is_enabled: boolean; dietary_tags: string[] };
type Menu = { id: number; title: string; week_start: string; week_end: string; service_dates: string[]; cutoff_passed: boolean; items: MenuItem[] };
type Location = { id: number; label: string; delivery_zone: string | null; delivery_zone_id: number | null; address_line: string | null; is_active: boolean; is_default: boolean };
type Zone = { id: number; name: string; delivery_fee: string };
type Group = { id: number; label: string; headcount: number | null; is_active: boolean };
type Student = { id: number; display_label: string; meal_group_id: number | null; is_active: boolean; safety_critical_count: number };

type Line = {
  key: string;
  menuItemId: string;
  quantity: string;
  allocation: "school" | "group" | "student";
  groupId: string;
  studentId: string;
  notes: string;
};

type Occurrence = {
  key: string;
  date: string;
  fulfilment: "collection" | "delivery";
  locationId: string;
  instructions: string;
  lines: Line[];
};

function isoWeekday(date: string): number {
  const day = new Date(`${date}T00:00:00Z`).getUTCDay();
  return day === 0 ? 7 : day;
}

function formatDate(date: string): string {
  return new Date(`${date}T00:00:00Z`).toLocaleDateString(undefined, {
    weekday: "long", day: "numeric", month: "short", timeZone: "UTC",
  });
}

function key(prefix: string): string {
  return `${prefix}-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
}

function newLine(): Line {
  return { key: key("line"), menuItemId: "", quantity: "1", allocation: "school", groupId: "", studentId: "", notes: "" };
}

export default function SchoolNewOrderPage() {
  const { organisationId } = useParams();
  const [searchParams] = useSearchParams();
  const navigate = useNavigate();

  const [menus, setMenus] = useState<Menu[]>([]);
  const [locations, setLocations] = useState<Location[]>([]);
  const [groups, setGroups] = useState<Group[]>([]);
  const [students, setStudents] = useState<Student[]>([]);
  const [zones, setZones] = useState<Zone[]>([]);
  const [menuId, setMenuId] = useState<number | null>(null);
  const [occurrences, setOccurrences] = useState<Occurrence[]>([]);
  const [contact, setContact] = useState({ name: "", phone: "", email: "" });
  const [notes, setNotes] = useState("");
  const [idempotencyKey] = useState(() => `school-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`);
  const [loading, setLoading] = useState(true);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState("");

  useEffect(() => {
    if (!organisationId) return;
    Promise.all([
      customerApi.get<{ data: Menu[] }>(`/customer/organisations/${organisationId}/school/weekly-menus`),
      customerApi.get<{ data: { locations: Location[] } }>(`/customer/organisations/${organisationId}/school`),
      customerApi.get<{ data: { meal_groups: Group[]; students: Student[] } }>(`/customer/organisations/${organisationId}/school/students`),
      customerApi.get<{ data: { name: string; phone: string; email: string | null } }>("/customer/profile"),
      customerApi.get<{ data: Zone[] }>("/delivery-zones"),
    ]).then(([menuResponse, schoolResponse, studentResponse, profileResponse, zoneResponse]) => {
      const list = menuResponse.data.data;
      setMenus(list);
      const requested = Number(searchParams.get("menu"));
      const initial = list.find((menu) => menu.id === requested) ?? list[0];
      setMenuId(initial?.id ?? null);
      setLocations(schoolResponse.data.data.locations.filter((location) => location.is_active));
      setGroups(studentResponse.data.data.meal_groups.filter((group) => group.is_active));
      setStudents(studentResponse.data.data.students.filter((student) => student.is_active));
      setZones(zoneResponse.data.data);
      setContact({
        name: profileResponse.data.data.name ?? "",
        phone: profileResponse.data.data.phone ?? "",
        email: profileResponse.data.data.email ?? "",
      });
    }).catch(() => setError("We could not prepare the school meal order form. Please try again."))
      .finally(() => setLoading(false));
  }, [organisationId, searchParams]);

  const menu = menus.find((row) => row.id === menuId) ?? null;
  const itemsFor = (date: string) =>
    (menu?.items ?? []).filter((item) => item.is_enabled && (item.available_days.length === 0 || item.available_days.includes(isoWeekday(date))));
  const priceOf = (menuItemId: string) => Number(menu?.items.find((item) => String(item.id) === menuItemId)?.unit_price ?? 0);

  const subtotal = occurrences.reduce(
    (sum, occurrence) => sum + occurrence.lines.reduce((lineSum, line) => lineSum + priceOf(line.menuItemId) * Number(line.quantity || 0), 0),
    0,
  );
  const deliveryFee = occurrences
    .filter((occurrence) => occurrence.fulfilment === "delivery")
    .reduce((sum, occurrence) => {
      const location = locations.find((row) => String(row.id) === occurrence.locationId);
      const zone = zones.find((row) => row.id === location?.delivery_zone_id);
      return sum + Number(zone?.delivery_fee ?? 0);
    }, 0);

  const selectedDates = useMemo(() => Array.from(new Set(occurrences.map((row) => row.date))).sort(), [occurrences]);

  function addOccurrence(date: string, fulfilment: "collection" | "delivery") {
    const defaultLocation = locations.find((location) => location.is_default) ?? locations[0];
    setOccurrences((current) => [...current, {
      key: key("occ"), date, fulfilment, locationId: defaultLocation ? String(defaultLocation.id) : "", instructions: "", lines: [newLine()],
    }]);
  }

  function updateOccurrence(occurrenceKey: string, patch: Partial<Occurrence>) {
    setOccurrences((current) => current.map((row) => (row.key === occurrenceKey ? { ...row, ...patch } : row)));
  }

  function updateLine(occurrenceKey: string, lineKey: string, patch: Partial<Line>) {
    setOccurrences((current) => current.map((row) => (row.key === occurrenceKey
      ? { ...row, lines: row.lines.map((line) => (line.key === lineKey ? { ...line, ...patch } : line)) }
      : row)));
  }

  function addLine(occurrenceKey: string) {
    setOccurrences((current) => current.map((row) => (row.key === occurrenceKey ? { ...row, lines: [...row.lines, newLine()] } : row)));
  }

  function removeLine(occurrenceKey: string, lineKey: string) {
    setOccurrences((current) => current.map((row) => (row.key === occurrenceKey
      ? { ...row, lines: row.lines.filter((line) => line.key !== lineKey) }
      : row)));
  }

  function removeOccurrence(occurrenceKey: string) {
    setOccurrences((current) => current.filter((row) => row.key !== occurrenceKey));
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (!organisationId || !menu) return;
    setError("");

    const days = occurrences.map((occurrence) => ({
      service_date: occurrence.date,
      fulfilment_method: occurrence.fulfilment,
      school_delivery_location_id: occurrence.fulfilment === "delivery" ? Number(occurrence.locationId) : null,
      delivery_instructions: occurrence.instructions || null,
      items: occurrence.lines
        .filter((line) => line.menuItemId && Number(line.quantity) > 0)
        .map((line) => ({
          weekly_menu_item_id: Number(line.menuItemId),
          quantity: Number(line.quantity),
          meal_group_id: line.allocation === "group" ? Number(line.groupId) : null,
          student_id: line.allocation === "student" ? Number(line.studentId) : null,
          notes: line.notes || null,
        })),
    }));

    if (days.some((day) => day.items.length === 0)) {
      setError("Every service date needs at least one meal.");
      return;
    }
    if (days.some((day) => day.fulfilment_method === "delivery" && !day.school_delivery_location_id)) {
      setError("Choose a delivery location for every delivery.");
      return;
    }

    setSubmitting(true);
    try {
      const response = await customerApi.post<{ data: { reference: string; status: string } }>(
        `/customer/organisations/${organisationId}/school/orders`,
        {
          weekly_menu_id: menu.id,
          contact_name: contact.name,
          contact_phone: contact.phone,
          contact_email: contact.email || null,
          notes: notes || null,
          idempotency_key: idempotencyKey,
          days,
        },
      );
      navigate(`/account/schools/${organisationId}/orders/${response.data.data.reference}`);
    } catch (requestError) {
      const message = (requestError as { response?: { data?: { message?: string } } }).response?.data?.message;
      setError(message ?? "We could not submit this order. Please review it and try again.");
    } finally {
      setSubmitting(false);
    }
  }

  if (loading) return <div className="sd-container py-10 text-sm text-[var(--color-text-secondary)]">Loading the order form…</div>;

  if (!menu) {
    return (
      <div className="sd-container max-w-3xl py-8">
        <p className="sd-panel text-sm text-[var(--color-text-secondary)]">
          There is no published school menu to order from right now.
        </p>
        <Link to={`/account/schools/${organisationId}`} className="sd-btn sd-btn--ghost sd-btn--sm mt-4">School account</Link>
      </div>
    );
  }

  return (
    <div>
      <PageHeader
        eyebrow="School meal order"
        title="New school meal order"
        subtitle={`${menu.title} · ${menu.week_start} – ${menu.week_end}`}
        align="start"
        actions={
          <Link to={`/account/schools/${organisationId}/menus`} className="sd-btn sd-btn--ghost sd-btn--sm">
            <ArrowLeft size={15} aria-hidden="true" /> Weekly menus
          </Link>
        }
      />

      <div className="sd-container grid max-w-5xl gap-5 py-8 sm:py-10">
      {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error}</p>}

      <form onSubmit={submit} className="grid gap-5">
        <section className={cardClass} style={borderStyle}>
          <h2 className="sd-headline-md">Service dates</h2>
          <p className="text-sm text-[var(--color-text-secondary)]">
            Choose each date you need meals. One delivery per date and location; add another delivery only when the
            meals go to a different location that day.
          </p>
          <div className="flex flex-wrap gap-2">
            {(menu.service_dates ?? []).map((date) => (
              <button
                key={date}
                type="button"
                onClick={() => addOccurrence(date, "collection")}
                className={`${secondaryButtonClass} min-h-11`}
              >
                + {formatDate(date)}
              </button>
            ))}
          </div>
          {locations.length > 0 && (
            <div className="flex flex-wrap gap-2">
              {(menu.service_dates ?? []).map((date) => (
                <button key={`d-${date}`} type="button" onClick={() => addOccurrence(date, "delivery")} className={`${secondaryButtonClass} min-h-11`}>
                  + Delivery on {new Date(`${date}T00:00:00Z`).toLocaleDateString(undefined, { weekday: "short", day: "numeric", month: "short", timeZone: "UTC" })}
                </button>
              ))}
            </div>
          )}
        </section>

        {occurrences.map((occurrence) => (
          <section key={occurrence.key} className={cardClass} style={borderStyle}>
            <div className="flex flex-wrap items-start justify-between gap-2">
              <div>
                <h3 className="sd-headline-sm">{formatDate(occurrence.date)}</h3>
                <p className="text-xs text-[var(--color-text-secondary)]">
                  {occurrence.fulfilment === "delivery" ? "Delivery" : "Collection from the restaurant"}
                </p>
              </div>
              <button type="button" onClick={() => removeOccurrence(occurrence.key)} className={secondaryButtonClass}>Remove date</button>
            </div>

            {occurrence.fulfilment === "delivery" && (
              <div className="grid gap-3 sm:grid-cols-2">
                <label className="space-y-1">
                  <span className={labelClass}>Delivery location</span>
                  <select value={occurrence.locationId} onChange={(event) => updateOccurrence(occurrence.key, { locationId: event.target.value })} className={inputClass} style={borderStyle}>
                    <option value="">Select a location</option>
                    {locations.map((location) => (
                      <option key={location.id} value={location.id}>
                        {location.label}{location.delivery_zone ? ` · ${location.delivery_zone}` : ""}
                      </option>
                    ))}
                  </select>
                </label>
                <label className="space-y-1">
                  <span className={labelClass}>Delivery instructions</span>
                  <input value={occurrence.instructions} onChange={(event) => updateOccurrence(occurrence.key, { instructions: event.target.value })} className={inputClass} style={borderStyle} placeholder="Gate, serving window, contact" />
                </label>
              </div>
            )}

            <div className="space-y-3">
              {occurrence.lines.map((line) => {
                const available = itemsFor(occurrence.date);
                return (
                  <div key={line.key} className="sd-inset grid gap-2 p-3 sm:grid-cols-2 lg:grid-cols-4">
                    <label className="space-y-1 lg:col-span-2">
                      <span className={labelClass}>Meal</span>
                      <select value={line.menuItemId} onChange={(event) => updateLine(occurrence.key, line.key, { menuItemId: event.target.value })} className={inputClass} style={borderStyle}>
                        <option value="">Select a meal</option>
                        {available.map((item) => (
                          <option key={item.id} value={item.id}>
                            {item.name} · GH₵ {item.unit_price}{item.capacity !== null ? ` · max ${item.capacity}` : ""}
                          </option>
                        ))}
                      </select>
                    </label>
                    <label className="space-y-1">
                      <span className={labelClass}>Quantity</span>
                      <input type="number" min={1} value={line.quantity} onChange={(event) => updateLine(occurrence.key, line.key, { quantity: event.target.value })} className={inputClass} style={borderStyle} />
                    </label>
                    <label className="space-y-1">
                      <span className={labelClass}>Allocate to</span>
                      <select value={line.allocation} onChange={(event) => updateLine(occurrence.key, line.key, { allocation: event.target.value as Line["allocation"] })} className={inputClass} style={borderStyle}>
                        <option value="school">Whole school</option>
                        <option value="group">Class / meal group</option>
                        <option value="student">Individual student</option>
                      </select>
                    </label>
                    {line.allocation === "group" && (
                      <label className="space-y-1">
                        <span className={labelClass}>Class / group</span>
                        <select value={line.groupId} onChange={(event) => updateLine(occurrence.key, line.key, { groupId: event.target.value })} className={inputClass} style={borderStyle}>
                          <option value="">Select a group</option>
                          {groups.map((group) => <option key={group.id} value={group.id}>{group.label}</option>)}
                        </select>
                      </label>
                    )}
                    {line.allocation === "student" && (
                      <label className="space-y-1">
                        <span className={labelClass}>Student</span>
                        <select value={line.studentId} onChange={(event) => updateLine(occurrence.key, line.key, { studentId: event.target.value })} className={inputClass} style={borderStyle}>
                          <option value="">Select a student</option>
                          {students.map((student) => (
                            <option key={student.id} value={student.id}>
                              {student.display_label}{student.safety_critical_count > 0 ? " · allergy on file" : ""}
                            </option>
                          ))}
                        </select>
                      </label>
                    )}
                    <label className="space-y-1 sm:col-span-2">
                      <span className={labelClass}>Note for this meal</span>
                      <input value={line.notes} onChange={(event) => updateLine(occurrence.key, line.key, { notes: event.target.value })} className={inputClass} style={borderStyle} />
                    </label>
                    <div className="flex items-end">
                      <button type="button" onClick={() => removeLine(occurrence.key, line.key)} className={secondaryButtonClass}>Remove meal</button>
                    </div>
                  </div>
                );
              })}
              <button type="button" onClick={() => addLine(occurrence.key)} className={secondaryButtonClass}>+ Add another meal</button>
            </div>
          </section>
        ))}

        <section className={cardClass} style={borderStyle}>
          <h2 className="sd-headline-md">Contact and review</h2>
          <div className="grid gap-3 sm:grid-cols-3">
            <label className="space-y-1">
              <span className={labelClass}>Contact name</span>
              <input required value={contact.name} onChange={(event) => setContact({ ...contact, name: event.target.value })} className={inputClass} style={borderStyle} />
            </label>
            <label className="space-y-1">
              <span className={labelClass}>Contact phone</span>
              <input required value={contact.phone} onChange={(event) => setContact({ ...contact, phone: event.target.value })} className={inputClass} style={borderStyle} />
            </label>
            <label className="space-y-1">
              <span className={labelClass}>Contact email</span>
              <input type="email" value={contact.email} onChange={(event) => setContact({ ...contact, email: event.target.value })} className={inputClass} style={borderStyle} />
            </label>
          </div>
          <label className="space-y-1">
            <span className={labelClass}>Order notes</span>
            <textarea value={notes} onChange={(event) => setNotes(event.target.value)} rows={3} className={`${inputClass} py-3`} style={borderStyle} />
          </label>

          <div className="sd-inset p-4 text-sm">
            <div className="flex justify-between"><span>Meals subtotal</span><span className="font-semibold">GH₵ {subtotal.toFixed(2)}</span></div>
            <div className="flex justify-between"><span>Delivery</span><span className="font-semibold">GH₵ {deliveryFee.toFixed(2)}</span></div>
            <div className="mt-2 flex justify-between text-base font-bold"><span>Estimated total</span><span>GH₵ {(subtotal + deliveryFee).toFixed(2)}</span></div>
            <p className="mt-2 text-xs text-[var(--color-text-secondary)]">
              The restaurant confirms final prices from the published menu and the delivery zone. Delivery is charged once
              per actual delivery, never per student or per meal.
            </p>
          </div>

          <div className="rounded-[var(--radius-md)] border border-[color-mix(in_srgb,var(--accent-saffron)_45%,transparent)] bg-[color-mix(in_srgb,var(--accent-saffron)_10%,var(--color-surface))] p-4 text-sm text-[var(--color-text)]">
            <p className="font-semibold">Dietary and allergy review</p>
            <p className="mt-1 text-[var(--color-text-secondary)]">
              Your school-wide requirements, each class's summary and every student allergy on file are attached to the
              matching meal lines when you submit. Changing a student's record later never rewrites an order that was
              already sent; contact the restaurant if an in-flight order must change.
            </p>
          </div>

          <div className="flex flex-wrap gap-3">
            <button type="submit" disabled={submitting || occurrences.length === 0} className={`${primaryButtonClass} disabled:opacity-60`}>
              {submitting ? "Submitting…" : "Submit meal order"}
            </button>
            <span className="self-center text-xs text-[var(--color-text-secondary)]">
              {selectedDates.length} service date{selectedDates.length === 1 ? "" : "s"} selected
            </span>
          </div>
        </section>
      </form>
      </div>
    </div>
  );
}
