import { useCallback, useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import customerApi from "@/lib/customerApi";

type SchoolProfile = {
  registration_reference: string | null;
  student_population: number | null;
  meal_coordinator_name: string | null;
  meal_coordinator_email: string | null;
  meal_coordinator_phone: string | null;
  meal_service_notes: string | null;
  packaging_instructions: string | null;
};

type Location = {
  id: number;
  label: string;
  contact_name: string | null;
  contact_phone: string | null;
  address_line: string;
  area: string | null;
  city: string;
  delivery_zone: string | null;
  delivery_instructions: string | null;
  is_default: boolean;
  is_active: boolean;
};

type Representative = {
  id: number;
  customer: { id: number; name: string; email: string | null; phone: string | null } | null;
  role: string;
  status: string;
};

type SchoolDetail = {
  id: number;
  reference: string;
  name: string;
  status: string;
  business_email: string | null;
  business_phone: string | null;
  address: string | null;
  requires_order_approval: boolean;
  profile: SchoolProfile | null;
  locations: Location[];
  representatives: Representative[];
};

type Abilities = {
  update_profile: boolean;
  manage_locations: boolean;
  manage_representatives: boolean;
  view_menus: boolean;
  view_orders: boolean;
  place_orders: boolean;
  approve_orders: boolean;
};

const emptyAbilities: Abilities = {
  update_profile: false,
  manage_locations: false,
  manage_representatives: false,
  view_menus: false,
  view_orders: false,
  place_orders: false,
  approve_orders: false,
};

const roleLabels: Record<string, string> = {
  owner: "School owner",
  school_administrator: "School administrator",
  meal_coordinator: "Meal coordinator",
  school_representative: "Representative",
};

const assignableRoles = ["school_administrator", "meal_coordinator", "school_representative"];

const inputClass =
  "min-h-11 w-full rounded-xl border bg-[var(--color-surface)] px-3 text-sm text-[var(--color-text)]";
const labelClass = "block text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]";
const cardClass = "space-y-4 rounded-2xl border bg-[var(--color-surface)] p-5";
const borderStyle = { borderColor: "var(--color-border)" };

export default function SchoolAccountPage() {
  const { organisationId } = useParams();
  const [school, setSchool] = useState<SchoolDetail | null>(null);
  const [abilities, setAbilities] = useState<Abilities>(emptyAbilities);
  const [pendingApprovals, setPendingApprovals] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const load = useCallback(async () => {
    try {
      const [detail, accounts] = await Promise.all([
        customerApi.get<{ data: SchoolDetail }>(`/customer/organisations/${organisationId}/school`),
        customerApi.get<{ data: { id: number; abilities: Abilities; pending_approvals: number }[] }>("/customer/schools"),
      ]);
      setSchool(detail.data.data);
      const account = accounts.data.data.find((row) => row.id === Number(organisationId));
      if (account) {
        setAbilities(account.abilities);
        setPendingApprovals(account.pending_approvals);
      }
    } catch {
      setError("We could not load this school account. Please sign in again.");
    } finally {
      setLoading(false);
    }
  }, [organisationId]);

  useEffect(() => {
    void load();
  }, [load]);

  const run = async (action: () => Promise<unknown>, message: string) => {
    setError("");
    try {
      await action();
      setNotice(message);
      await load();
    } catch {
      setNotice("");
      setError("That change was not saved. Check the details and try again.");
    }
  };

  if (loading) return <main className="px-4 py-8 text-sm text-[var(--color-text-secondary)]">Loading school account…</main>;
  if (!school) {
    return (
      <main className="mx-auto max-w-3xl px-4 py-8">
        <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error || "School account not found."}</p>
        <Link to="/account/schools" className="mt-4 inline-block text-sm font-semibold text-[var(--color-accent)]">← All school accounts</Link>
      </main>
    );
  }

  return (
    <main className="mx-auto max-w-5xl space-y-6 px-4 py-8 sm:px-6">
      <div>
        <Link to="/account/schools" className="text-sm font-semibold text-[var(--color-accent)]">← School accounts</Link>
        <h1 className="mt-2 text-2xl font-bold text-[var(--color-text)]">{school.name}</h1>
        <p className="text-xs text-[var(--color-text-secondary)]">{school.reference}</p>
        <div className="mt-3 flex flex-wrap gap-2">
          <Link
            to={`/account/schools/${school.id}/students`}
            className="inline-flex min-h-10 items-center rounded-xl border px-4 text-sm font-semibold text-[var(--color-text)] no-underline"
            style={borderStyle}
          >
            Students & dietary →
          </Link>
          {abilities.view_menus && (
            <Link
              to={`/account/schools/${school.id}/menus`}
              className="inline-flex min-h-10 items-center rounded-xl border px-4 text-sm font-semibold text-[var(--color-text)] no-underline"
              style={borderStyle}
            >
              Weekly menus →
            </Link>
          )}
          {abilities.view_orders && (
            <Link
              to={`/account/schools/${school.id}/orders`}
              className="inline-flex min-h-10 items-center gap-2 rounded-xl border px-4 text-sm font-semibold text-[var(--color-text)] no-underline"
              style={borderStyle}
            >
              Meal orders →
              {pendingApprovals > 0 && (
                <span className="rounded-full bg-[var(--color-warning)]/10 px-2 py-0.5 text-xs font-bold text-[var(--color-warning)]">
                  {pendingApprovals} awaiting approval
                </span>
              )}
            </Link>
          )}
          {abilities.place_orders && (
            <Link
              to={`/account/schools/${school.id}/orders/new`}
              className="inline-flex min-h-10 items-center rounded-xl bg-[var(--color-accent)] px-4 text-sm font-semibold text-white no-underline"
            >
              Place a meal order
            </Link>
          )}
        </div>
      </div>

      {notice && <p className="rounded-xl bg-[var(--color-success)]/10 p-3 text-sm text-[var(--color-success)]">{notice}</p>}
      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}

      <ProfileSection school={school} editable={abilities.update_profile} onSave={(values) => run(
        () => customerApi.patch(`/customer/organisations/${school.id}/school`, values),
        "School profile updated.",
      )} />

      <LocationsSection
        school={school}
        editable={abilities.manage_locations}
        onAdd={(values) => run(
          () => customerApi.post(`/customer/organisations/${school.id}/school/locations`, values),
          "Delivery location added.",
        )}
        onDeactivate={(id) => run(
          () => customerApi.delete(`/customer/organisations/${school.id}/school/locations/${id}`),
          "Delivery location deactivated.",
        )}
      />

      <RepresentativesSection
        school={school}
        canManage={abilities.manage_representatives}
        onAdd={(values) => run(
          () => customerApi.post(`/customer/organisations/${school.id}/school/representatives`, values),
          "Representative added.",
        )}
        onRole={(id, role) => run(
          () => customerApi.patch(`/customer/organisations/${school.id}/school/representatives/${id}/role`, { role }),
          "Representative role updated.",
        )}
        onStatus={(id, status) => run(
          () => customerApi.patch(`/customer/organisations/${school.id}/school/representatives/${id}/status`, { status }),
          "Representative status updated.",
        )}
      />
    </main>
  );
}

function ProfileSection({ school, editable, onSave }: { school: SchoolDetail; editable: boolean; onSave: (values: Record<string, unknown>) => void }) {
  const [form, setForm] = useState({
    name: school.name,
    address: school.address ?? "",
    business_email: school.business_email ?? "",
    business_phone: school.business_phone ?? "",
    registration_reference: school.profile?.registration_reference ?? "",
    student_population: school.profile?.student_population?.toString() ?? "",
    meal_coordinator_name: school.profile?.meal_coordinator_name ?? "",
    meal_coordinator_phone: school.profile?.meal_coordinator_phone ?? "",
    meal_service_notes: school.profile?.meal_service_notes ?? "",
    packaging_instructions: school.profile?.packaging_instructions ?? "",
  });

  const set = (key: keyof typeof form) => (event: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) =>
    setForm((current) => ({ ...current, [key]: event.target.value }));

  return (
    <section className={cardClass} style={borderStyle}>
      <h2 className="text-lg font-bold text-[var(--color-text)]">School profile</h2>
      <form
        className="grid gap-4 sm:grid-cols-2"
        onSubmit={(event) => {
          event.preventDefault();
          onSave({
            ...form,
            student_population: form.student_population === "" ? null : Number(form.student_population),
            business_email: form.business_email || null,
            meal_coordinator_email: school.profile?.meal_coordinator_email ?? null,
          });
        }}
      >
        <label className={labelClass}>School name
          <input className={inputClass} style={borderStyle} value={form.name} onChange={set("name")} disabled={!editable} required />
        </label>
        <label className={labelClass}>Registration reference
          <input className={inputClass} style={borderStyle} value={form.registration_reference} onChange={set("registration_reference")} disabled={!editable} />
        </label>
        <label className={labelClass}>School address
          <input className={inputClass} style={borderStyle} value={form.address} onChange={set("address")} disabled={!editable} />
        </label>
        <label className={labelClass}>Student population
          <input type="number" min={0} className={inputClass} style={borderStyle} value={form.student_population} onChange={set("student_population")} disabled={!editable} />
        </label>
        <label className={labelClass}>Account email
          <input type="email" className={inputClass} style={borderStyle} value={form.business_email} onChange={set("business_email")} disabled={!editable} />
        </label>
        <label className={labelClass}>Account phone
          <input className={inputClass} style={borderStyle} value={form.business_phone} onChange={set("business_phone")} disabled={!editable} />
        </label>
        <label className={labelClass}>Meal coordinator
          <input className={inputClass} style={borderStyle} value={form.meal_coordinator_name} onChange={set("meal_coordinator_name")} disabled={!editable} />
        </label>
        <label className={labelClass}>Coordinator phone
          <input className={inputClass} style={borderStyle} value={form.meal_coordinator_phone} onChange={set("meal_coordinator_phone")} disabled={!editable} />
        </label>
        <label className={`${labelClass} sm:col-span-2`}>Meal service notes
          <textarea className="mt-1 w-full rounded-xl border bg-[var(--color-surface)] p-3 text-sm text-[var(--color-text)]" style={borderStyle} rows={3} value={form.meal_service_notes} onChange={set("meal_service_notes")} disabled={!editable} />
        </label>
        <label className={`${labelClass} sm:col-span-2`}>Packaging and labelling instructions
          <textarea className="mt-1 w-full rounded-xl border bg-[var(--color-surface)] p-3 text-sm text-[var(--color-text)]" style={borderStyle} rows={3} value={form.packaging_instructions} onChange={set("packaging_instructions")} disabled={!editable} />
        </label>
        {editable && (
          <div className="sm:col-span-2">
            <button type="submit" className="inline-flex min-h-11 items-center rounded-xl bg-[var(--color-accent)] px-5 text-sm font-semibold text-white">Save profile</button>
          </div>
        )}
      </form>
    </section>
  );
}

function LocationsSection({ school, editable, onAdd, onDeactivate }: {
  school: SchoolDetail;
  editable: boolean;
  onAdd: (values: Record<string, unknown>) => void;
  onDeactivate: (id: number) => void;
}) {
  const [form, setForm] = useState({ label: "", address_line: "", city: "", area: "", delivery_instructions: "" });

  return (
    <section className={cardClass} style={borderStyle}>
      <h2 className="text-lg font-bold text-[var(--color-text)]">Delivery locations</h2>
      <ul className="space-y-2">
        {school.locations.length === 0 && <li className="text-sm text-[var(--color-text-secondary)]">No delivery locations recorded yet.</li>}
        {school.locations.map((location) => (
          <li key={location.id} className="flex flex-wrap items-center justify-between gap-2 rounded-xl border p-3 text-sm" style={borderStyle}>
            <div>
              <p className="font-semibold text-[var(--color-text)]">
                {location.label}
                {location.is_default && <span className="ml-2 text-xs font-semibold text-[var(--color-accent)]">Default</span>}
                {!location.is_active && <span className="ml-2 text-xs font-semibold text-[var(--color-danger)]">Inactive</span>}
              </p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {location.address_line}, {location.city}
                {location.delivery_zone ? ` · ${location.delivery_zone}` : " · zone not assigned"}
              </p>
            </div>
            {editable && location.is_active && (
              <button type="button" onClick={() => onDeactivate(location.id)} className="min-h-9 rounded-lg border px-3 text-xs font-semibold text-[var(--color-danger)]" style={borderStyle}>
                Deactivate
              </button>
            )}
          </li>
        ))}
      </ul>

      {editable && (
        <form
          className="grid gap-3 sm:grid-cols-2"
          onSubmit={(event) => {
            event.preventDefault();
            onAdd(form);
            setForm({ label: "", address_line: "", city: "", area: "", delivery_instructions: "" });
          }}
        >
          <label className={labelClass}>Label
            <input className={inputClass} style={borderStyle} value={form.label} onChange={(e) => setForm({ ...form, label: e.target.value })} required />
          </label>
          <label className={labelClass}>City
            <input className={inputClass} style={borderStyle} value={form.city} onChange={(e) => setForm({ ...form, city: e.target.value })} required />
          </label>
          <label className={labelClass}>Address
            <input className={inputClass} style={borderStyle} value={form.address_line} onChange={(e) => setForm({ ...form, address_line: e.target.value })} required />
          </label>
          <label className={labelClass}>Area
            <input className={inputClass} style={borderStyle} value={form.area} onChange={(e) => setForm({ ...form, area: e.target.value })} />
          </label>
          <label className={`${labelClass} sm:col-span-2`}>Delivery instructions
            <input className={inputClass} style={borderStyle} value={form.delivery_instructions} onChange={(e) => setForm({ ...form, delivery_instructions: e.target.value })} />
          </label>
          <div className="sm:col-span-2">
            <button type="submit" className="inline-flex min-h-11 items-center rounded-xl bg-[var(--color-accent)] px-5 text-sm font-semibold text-white">Add location</button>
          </div>
        </form>
      )}
    </section>
  );
}

function RepresentativesSection({ school, canManage, onAdd, onRole, onStatus }: {
  school: SchoolDetail;
  canManage: boolean;
  onAdd: (values: Record<string, unknown>) => void;
  onRole: (id: number, role: string) => void;
  onStatus: (id: number, status: string) => void;
}) {
  const [form, setForm] = useState({ email: "", role: "meal_coordinator" });

  return (
    <section className={cardClass} style={borderStyle}>
      <h2 className="text-lg font-bold text-[var(--color-text)]">Authorized representatives</h2>
      <ul className="space-y-2">
        {school.representatives.map((representative) => (
          <li key={representative.id} className="flex flex-wrap items-center justify-between gap-2 rounded-xl border p-3 text-sm" style={borderStyle}>
            <div>
              <p className="font-semibold text-[var(--color-text)]">{representative.customer?.name ?? "Representative"}</p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {representative.customer?.email ?? representative.customer?.phone ?? ""} · {roleLabels[representative.role] ?? representative.role}
                {representative.status !== "active" && ` · ${representative.status}`}
              </p>
            </div>
            {canManage && representative.role !== "owner" && (
              <div className="flex flex-wrap items-center gap-2">
                <select
                  className="min-h-9 rounded-lg border bg-[var(--color-surface)] px-2 text-xs text-[var(--color-text)]"
                  style={borderStyle}
                  value={representative.role}
                  onChange={(event) => onRole(representative.id, event.target.value)}
                >
                  {assignableRoles.map((role) => <option key={role} value={role}>{roleLabels[role]}</option>)}
                </select>
                <button
                  type="button"
                  onClick={() => onStatus(representative.id, representative.status === "active" ? "suspended" : "active")}
                  className="min-h-9 rounded-lg border px-3 text-xs font-semibold"
                  style={borderStyle}
                >
                  {representative.status === "active" ? "Suspend" : "Reactivate"}
                </button>
              </div>
            )}
          </li>
        ))}
      </ul>

      {canManage && (
        <form
          className="grid gap-3 sm:grid-cols-3"
          onSubmit={(event) => {
            event.preventDefault();
            onAdd(form);
            setForm({ email: "", role: "meal_coordinator" });
          }}
        >
          <label className={`${labelClass} sm:col-span-2`}>Representative email
            <input type="email" className={inputClass} style={borderStyle} value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} required />
          </label>
          <label className={labelClass}>Role
            <select className={inputClass} style={borderStyle} value={form.role} onChange={(e) => setForm({ ...form, role: e.target.value })}>
              {assignableRoles.map((role) => <option key={role} value={role}>{roleLabels[role]}</option>)}
            </select>
          </label>
          <div className="sm:col-span-3">
            <button type="submit" className="inline-flex min-h-11 items-center rounded-xl bg-[var(--color-accent)] px-5 text-sm font-semibold text-white">Add representative</button>
            <p className="mt-2 text-xs text-[var(--color-text-secondary)]">The person must already hold a Special Delicacies customer account.</p>
          </div>
        </form>
      )}
    </section>
  );
}
