import { useCallback, useEffect, useState } from "react";
import { School } from "lucide-react";
import api from "@/lib/api";

type SchoolRow = {
  id: number;
  reference: string;
  name: string;
  status: string;
  business_email: string | null;
  business_phone: string | null;
  student_population: number | null;
  requires_order_approval: boolean;
  representatives_count: number;
  locations_count: number;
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
  profile: {
    registration_reference: string | null;
    student_population: number | null;
    meal_coordinator_name: string | null;
    meal_coordinator_phone: string | null;
    meal_service_notes: string | null;
    packaging_instructions: string | null;
  } | null;
  locations: {
    id: number;
    label: string;
    address_line: string;
    city: string;
    delivery_zone: string | null;
    is_default: boolean;
    is_active: boolean;
  }[];
  representatives: {
    id: number;
    customer: { id: number; name: string; email: string | null; phone: string | null } | null;
    role: string;
    status: string;
  }[];
};

type Zone = { id: number; name: string; delivery_fee: string };

const roleLabels: Record<string, string> = {
  owner: "School owner",
  school_administrator: "School administrator",
  meal_coordinator: "Meal coordinator",
  school_representative: "Representative",
};

const assignableRoles = ["school_administrator", "meal_coordinator", "school_representative"];

const inputClass = "min-h-11 w-full rounded-xl border bg-[var(--color-surface)] px-3 text-sm text-[var(--color-text)]";
const labelClass = "block text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]";
const cardClass = "space-y-4 rounded-2xl border bg-[var(--color-surface)] p-5";
const borderStyle = { borderColor: "var(--color-border)" };

export default function AdminSchoolsPage() {
  const [rows, setRows] = useState<SchoolRow[]>([]);
  const [zones, setZones] = useState<Zone[]>([]);
  const [selected, setSelected] = useState<SchoolDetail | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [creating, setCreating] = useState(false);
  const [search, setSearch] = useState("");

  const load = useCallback(async (term = "") => {
    try {
      const response = await api.get<{ data: SchoolRow[] }>("/admin/schools", { params: term ? { search: term } : {} });
      setRows(response.data.data);
    } catch {
      setError("We could not load the school accounts.");
    } finally {
      setLoading(false);
    }
  }, []);

  const openSchool = useCallback(async (id: number) => {
    setError("");
    try {
      const response = await api.get<{ data: SchoolDetail }>(`/admin/schools/${id}`);
      setSelected(response.data.data);
    } catch {
      setError("We could not open that school account.");
    }
  }, []);

  useEffect(() => {
    void load();
    api.get<{ data: { delivery_zones: Zone[] } }>("/admin/schools/options")
      .then((response) => setZones(response.data.data.delivery_zones))
      .catch(() => setZones([]));
  }, [load]);

  const run = async (action: () => Promise<unknown>, message: string, refreshId?: number) => {
    setError("");
    setNotice("");
    try {
      await action();
      setNotice(message);
      await load(search);
      if (refreshId) await openSchool(refreshId);
    } catch {
      setError("That change was not saved. Check the details and try again.");
    }
  };

  return (
    <div className="space-y-6">
      <header className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="flex items-center gap-2 text-2xl font-bold text-[var(--color-text)]">
            <School size={22} aria-hidden /> Schools
          </h1>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
            School accounts, delivery locations and authorized representatives.
          </p>
        </div>
        <button
          type="button"
          onClick={() => setCreating((current) => !current)}
          className="inline-flex min-h-11 items-center rounded-xl bg-[var(--color-accent)] px-5 text-sm font-semibold text-white"
        >
          {creating ? "Close" : "New school account"}
        </button>
      </header>

      {notice && <p className="rounded-xl bg-[var(--color-success)]/10 p-3 text-sm text-[var(--color-success)]">{notice}</p>}
      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}

      {creating && (
        <CreateSchoolForm
          onCreated={async (id) => {
            setCreating(false);
            setNotice("School account created.");
            await load(search);
            await openSchool(id);
          }}
          onError={() => setError("The school account was not created. Check the owner email and try again.")}
        />
      )}

      <section className={cardClass} style={borderStyle}>
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h2 className="text-lg font-bold text-[var(--color-text)]">School accounts</h2>
          <input
            className="min-h-11 w-full max-w-xs rounded-xl border bg-[var(--color-surface)] px-3 text-sm text-[var(--color-text)]"
            style={borderStyle}
            placeholder="Search name or reference"
            value={search}
            onChange={(event) => {
              setSearch(event.target.value);
              void load(event.target.value);
            }}
          />
        </div>

        {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading school accounts…</p>}
        {!loading && rows.length === 0 && <p className="text-sm text-[var(--color-text-secondary)]">No school accounts yet.</p>}

        <ul className="divide-y" style={{ borderColor: "var(--color-border)" }}>
          {rows.map((row) => (
            <li key={row.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
              <div>
                <p className="font-semibold text-[var(--color-text)]">{row.name}</p>
                <p className="text-xs text-[var(--color-text-secondary)]">
                  {row.reference} · {row.representatives_count} representatives · {row.locations_count} locations
                  {row.status !== "active" && " · suspended"}
                </p>
              </div>
              <button
                type="button"
                onClick={() => void openSchool(row.id)}
                className="min-h-10 rounded-lg border px-4 text-sm font-semibold text-[var(--color-text)]"
                style={borderStyle}
              >
                Manage
              </button>
            </li>
          ))}
        </ul>
      </section>

      {selected && (
        <SchoolDetailPanel
          school={selected}
          zones={zones}
          onClose={() => setSelected(null)}
          run={run}
        />
      )}
    </div>
  );
}

function CreateSchoolForm({ onCreated, onError }: { onCreated: (id: number) => void; onError: () => void }) {
  const [form, setForm] = useState({
    name: "",
    owner_email: "",
    registration_reference: "",
    student_population: "",
    meal_coordinator_name: "",
    meal_coordinator_phone: "",
  });

  return (
    <form
      className={`${cardClass} grid gap-4 sm:grid-cols-2`}
      style={borderStyle}
      onSubmit={async (event) => {
        event.preventDefault();
        try {
          const response = await api.post<{ data: { id: number } }>("/admin/schools", {
            ...form,
            student_population: form.student_population === "" ? null : Number(form.student_population),
          });
          onCreated(response.data.data.id);
        } catch {
          onError();
        }
      }}
    >
      <h2 className="text-lg font-bold text-[var(--color-text)] sm:col-span-2">New school account</h2>
      <label className={labelClass}>School name
        <input className={inputClass} style={borderStyle} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required />
      </label>
      <label className={labelClass}>Owner representative email
        <input type="email" className={inputClass} style={borderStyle} value={form.owner_email} onChange={(e) => setForm({ ...form, owner_email: e.target.value })} required />
      </label>
      <label className={labelClass}>Registration reference
        <input className={inputClass} style={borderStyle} value={form.registration_reference} onChange={(e) => setForm({ ...form, registration_reference: e.target.value })} />
      </label>
      <label className={labelClass}>Student population
        <input type="number" min={0} className={inputClass} style={borderStyle} value={form.student_population} onChange={(e) => setForm({ ...form, student_population: e.target.value })} />
      </label>
      <label className={labelClass}>Meal coordinator
        <input className={inputClass} style={borderStyle} value={form.meal_coordinator_name} onChange={(e) => setForm({ ...form, meal_coordinator_name: e.target.value })} />
      </label>
      <label className={labelClass}>Coordinator phone
        <input className={inputClass} style={borderStyle} value={form.meal_coordinator_phone} onChange={(e) => setForm({ ...form, meal_coordinator_phone: e.target.value })} />
      </label>
      <div className="sm:col-span-2">
        <button type="submit" className="inline-flex min-h-11 items-center rounded-xl bg-[var(--color-accent)] px-5 text-sm font-semibold text-white">Create school</button>
        <p className="mt-2 text-xs text-[var(--color-text-secondary)]">The owner must already hold a customer account; that person becomes the school's owner representative.</p>
      </div>
    </form>
  );
}

function SchoolDetailPanel({ school, zones, onClose, run }: {
  school: SchoolDetail;
  zones: Zone[];
  onClose: () => void;
  run: (action: () => Promise<unknown>, message: string, refreshId?: number) => Promise<void>;
}) {
  const [profile, setProfile] = useState({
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
  const [location, setLocation] = useState({ label: "", address_line: "", city: "", delivery_zone_id: "" });
  const [representative, setRepresentative] = useState({ email: "", role: "meal_coordinator" });

  return (
    <section className="space-y-6">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h2 className="text-xl font-bold text-[var(--color-text)]">{school.name}</h2>
        <div className="flex items-center gap-2">
          <button
            type="button"
            onClick={() => void run(
              () => api.patch(`/admin/schools/${school.id}/status`, { status: school.status === "active" ? "suspended" : "active" }),
              school.status === "active" ? "School account suspended." : "School account reactivated.",
              school.id,
            )}
            className="min-h-10 rounded-lg border px-4 text-sm font-semibold"
            style={borderStyle}
          >
            {school.status === "active" ? "Suspend account" : "Reactivate account"}
          </button>
          <button type="button" onClick={onClose} className="min-h-10 rounded-lg border px-4 text-sm font-semibold" style={borderStyle}>Close</button>
        </div>
      </div>

      <form
        className={`${cardClass} grid gap-4 sm:grid-cols-2`}
        style={borderStyle}
        onSubmit={(event) => {
          event.preventDefault();
          void run(
            () => api.patch(`/admin/schools/${school.id}`, {
              ...profile,
              student_population: profile.student_population === "" ? null : Number(profile.student_population),
              business_email: profile.business_email || null,
            }),
            "School account updated.",
            school.id,
          );
        }}
      >
        <h3 className="text-base font-bold text-[var(--color-text)] sm:col-span-2">Profile</h3>
        <label className={labelClass}>School name
          <input className={inputClass} style={borderStyle} value={profile.name} onChange={(e) => setProfile({ ...profile, name: e.target.value })} required />
        </label>
        <label className={labelClass}>Registration reference
          <input className={inputClass} style={borderStyle} value={profile.registration_reference} onChange={(e) => setProfile({ ...profile, registration_reference: e.target.value })} />
        </label>
        <label className={labelClass}>Address
          <input className={inputClass} style={borderStyle} value={profile.address} onChange={(e) => setProfile({ ...profile, address: e.target.value })} />
        </label>
        <label className={labelClass}>Student population
          <input type="number" min={0} className={inputClass} style={borderStyle} value={profile.student_population} onChange={(e) => setProfile({ ...profile, student_population: e.target.value })} />
        </label>
        <label className={labelClass}>Account email
          <input type="email" className={inputClass} style={borderStyle} value={profile.business_email} onChange={(e) => setProfile({ ...profile, business_email: e.target.value })} />
        </label>
        <label className={labelClass}>Account phone
          <input className={inputClass} style={borderStyle} value={profile.business_phone} onChange={(e) => setProfile({ ...profile, business_phone: e.target.value })} />
        </label>
        <label className={labelClass}>Meal coordinator
          <input className={inputClass} style={borderStyle} value={profile.meal_coordinator_name} onChange={(e) => setProfile({ ...profile, meal_coordinator_name: e.target.value })} />
        </label>
        <label className={labelClass}>Coordinator phone
          <input className={inputClass} style={borderStyle} value={profile.meal_coordinator_phone} onChange={(e) => setProfile({ ...profile, meal_coordinator_phone: e.target.value })} />
        </label>
        <label className={`${labelClass} sm:col-span-2`}>Meal service notes
          <textarea rows={2} className="mt-1 w-full rounded-xl border bg-[var(--color-surface)] p-3 text-sm text-[var(--color-text)]" style={borderStyle} value={profile.meal_service_notes} onChange={(e) => setProfile({ ...profile, meal_service_notes: e.target.value })} />
        </label>
        <label className={`${labelClass} sm:col-span-2`}>Packaging and labelling instructions
          <textarea rows={2} className="mt-1 w-full rounded-xl border bg-[var(--color-surface)] p-3 text-sm text-[var(--color-text)]" style={borderStyle} value={profile.packaging_instructions} onChange={(e) => setProfile({ ...profile, packaging_instructions: e.target.value })} />
        </label>
        <div className="sm:col-span-2">
          <button type="submit" className="inline-flex min-h-11 items-center rounded-xl bg-[var(--color-accent)] px-5 text-sm font-semibold text-white">Save school</button>
        </div>
      </form>

      <div className={`${cardClass}`} style={borderStyle}>
        <h3 className="text-base font-bold text-[var(--color-text)]">Delivery locations</h3>
        <ul className="space-y-2">
          {school.locations.length === 0 && <li className="text-sm text-[var(--color-text-secondary)]">No locations yet.</li>}
          {school.locations.map((row) => (
            <li key={row.id} className="flex flex-wrap items-center justify-between gap-2 rounded-xl border p-3 text-sm" style={borderStyle}>
              <div>
                <p className="font-semibold text-[var(--color-text)]">
                  {row.label}
                  {row.is_default && <span className="ml-2 text-xs text-[var(--color-accent)]">Default</span>}
                  {!row.is_active && <span className="ml-2 text-xs text-[var(--color-danger)]">Inactive</span>}
                </p>
                <p className="text-xs text-[var(--color-text-secondary)]">
                  {row.address_line}, {row.city} · {row.delivery_zone ?? "zone not assigned"}
                </p>
              </div>
              {row.is_active && (
                <button
                  type="button"
                  onClick={() => void run(() => api.delete(`/admin/schools/${school.id}/locations/${row.id}`), "Location deactivated.", school.id)}
                  className="min-h-9 rounded-lg border px-3 text-xs font-semibold text-[var(--color-danger)]"
                  style={borderStyle}
                >
                  Deactivate
                </button>
              )}
            </li>
          ))}
        </ul>
        <form
          className="grid gap-3 sm:grid-cols-4"
          onSubmit={(event) => {
            event.preventDefault();
            void run(
              () => api.post(`/admin/schools/${school.id}/locations`, {
                ...location,
                delivery_zone_id: location.delivery_zone_id === "" ? null : Number(location.delivery_zone_id),
              }),
              "Location added.",
              school.id,
            );
            setLocation({ label: "", address_line: "", city: "", delivery_zone_id: "" });
          }}
        >
          <label className={labelClass}>Label
            <input className={inputClass} style={borderStyle} value={location.label} onChange={(e) => setLocation({ ...location, label: e.target.value })} required />
          </label>
          <label className={labelClass}>Address
            <input className={inputClass} style={borderStyle} value={location.address_line} onChange={(e) => setLocation({ ...location, address_line: e.target.value })} required />
          </label>
          <label className={labelClass}>City
            <input className={inputClass} style={borderStyle} value={location.city} onChange={(e) => setLocation({ ...location, city: e.target.value })} required />
          </label>
          <label className={labelClass}>Delivery zone
            <select className={inputClass} style={borderStyle} value={location.delivery_zone_id} onChange={(e) => setLocation({ ...location, delivery_zone_id: e.target.value })}>
              <option value="">Not assigned</option>
              {zones.map((zone) => <option key={zone.id} value={zone.id}>{zone.name}</option>)}
            </select>
          </label>
          <div className="sm:col-span-4">
            <button type="submit" className="inline-flex min-h-11 items-center rounded-xl bg-[var(--color-accent)] px-5 text-sm font-semibold text-white">Add location</button>
          </div>
        </form>
      </div>

      <div className={`${cardClass}`} style={borderStyle}>
        <h3 className="text-base font-bold text-[var(--color-text)]">Authorized representatives</h3>
        <ul className="space-y-2">
          {school.representatives.map((row) => (
            <li key={row.id} className="flex flex-wrap items-center justify-between gap-2 rounded-xl border p-3 text-sm" style={borderStyle}>
              <div>
                <p className="font-semibold text-[var(--color-text)]">{row.customer?.name ?? "Representative"}</p>
                <p className="text-xs text-[var(--color-text-secondary)]">
                  {row.customer?.email ?? row.customer?.phone ?? ""} · {roleLabels[row.role] ?? row.role}
                  {row.status !== "active" && ` · ${row.status}`}
                </p>
              </div>
              {row.role !== "owner" && (
                <div className="flex flex-wrap items-center gap-2">
                  <select
                    className="min-h-9 rounded-lg border bg-[var(--color-surface)] px-2 text-xs text-[var(--color-text)]"
                    style={borderStyle}
                    value={row.role}
                    onChange={(event) => void run(
                      () => api.patch(`/admin/schools/${school.id}/representatives/${row.id}/role`, { role: event.target.value }),
                      "Representative role updated.",
                      school.id,
                    )}
                  >
                    {assignableRoles.map((role) => <option key={role} value={role}>{roleLabels[role]}</option>)}
                  </select>
                  <button
                    type="button"
                    onClick={() => void run(
                      () => api.patch(`/admin/schools/${school.id}/representatives/${row.id}/status`, { status: row.status === "active" ? "suspended" : "active" }),
                      "Representative status updated.",
                      school.id,
                    )}
                    className="min-h-9 rounded-lg border px-3 text-xs font-semibold"
                    style={borderStyle}
                  >
                    {row.status === "active" ? "Suspend" : "Reactivate"}
                  </button>
                </div>
              )}
            </li>
          ))}
        </ul>
        <form
          className="grid gap-3 sm:grid-cols-3"
          onSubmit={(event) => {
            event.preventDefault();
            void run(
              () => api.post(`/admin/schools/${school.id}/representatives`, representative),
              "Representative added.",
              school.id,
            );
            setRepresentative({ email: "", role: "meal_coordinator" });
          }}
        >
          <label className={`${labelClass} sm:col-span-2`}>Representative email
            <input type="email" className={inputClass} style={borderStyle} value={representative.email} onChange={(e) => setRepresentative({ ...representative, email: e.target.value })} required />
          </label>
          <label className={labelClass}>Role
            <select className={inputClass} style={borderStyle} value={representative.role} onChange={(e) => setRepresentative({ ...representative, role: e.target.value })}>
              {assignableRoles.map((role) => <option key={role} value={role}>{roleLabels[role]}</option>)}
            </select>
          </label>
          <div className="sm:col-span-3">
            <button type="submit" className="inline-flex min-h-11 items-center rounded-xl bg-[var(--color-accent)] px-5 text-sm font-semibold text-white">Add representative</button>
          </div>
        </form>
      </div>
    </section>
  );
}
