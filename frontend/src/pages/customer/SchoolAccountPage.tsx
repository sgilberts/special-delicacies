import { useCallback, useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { ArrowLeft, MapPin, Plus, UserPlus, Utensils } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import { MotionPage } from "@/components/ui/MotionPrimitives";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import Tooltip from "@/components/ui/Tooltip";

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

  if (loading) return <div className="sd-container py-10 text-sm text-[var(--color-text-secondary)]">Loading school account…</div>;
  if (!school) {
    return (
      <div className="sd-container max-w-3xl py-8">
        <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error || "School account not found."}</p>
        <Link to="/account/schools" className="sd-btn sd-btn--ghost sd-btn--sm mt-4">All school accounts</Link>
      </div>
    );
  }

  return (
    <div>
      <PageHeader
        eyebrow="School account"
        title={school.name}
        subtitle={`${school.reference}${school.requires_order_approval ? " · Approval required" : ""}`}
        align="start"
        actions={
          <>
            <Link to={`/account/schools/${school.id}/students`} className="sd-btn sd-btn--secondary sd-btn--sm">
              <UserPlus size={15} aria-hidden="true" /> Students & dietary
            </Link>
            {abilities.view_menus && (
              <Link to={`/account/schools/${school.id}/menus`} className="sd-btn sd-btn--secondary sd-btn--sm">
                <Utensils size={15} aria-hidden="true" /> Weekly menus
              </Link>
            )}
            {abilities.view_orders && (
              <Link to={`/account/schools/${school.id}/orders`} className="sd-btn sd-btn--secondary sd-btn--sm">
                Meal orders{pendingApprovals > 0 ? ` · ${pendingApprovals} awaiting approval` : ""}
              </Link>
            )}
            {abilities.place_orders && (
              <Link to={`/account/schools/${school.id}/orders/new`} className="sd-btn sd-btn--primary sd-btn--sm">
                <Plus size={15} aria-hidden="true" /> Place a meal order
              </Link>
            )}
            <Link to="/account/schools" className="sd-btn sd-btn--ghost sd-btn--sm">
              <ArrowLeft size={15} aria-hidden="true" /> School accounts
            </Link>
          </>
        }
      />

      <MotionPage className="sd-container grid max-w-5xl gap-6 py-8 sm:py-10">
        {notice && <p role="status" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-3 text-sm text-[var(--color-success)]">{notice}</p>}
        {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error}</p>}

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
      </MotionPage>
    </div>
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

  const field = (key: keyof typeof form, label: string, type = "text", span = false) => (
    <label className={`sd-field ${span ? "sm:col-span-2" : ""}`}>
      <span className="sd-field-label">{label}</span>
      <input type={type} min={type === "number" ? 0 : undefined} className="sd-input" value={form[key]} onChange={set(key)} disabled={!editable} required={key === "name"} />
    </label>
  );

  return (
    <section className="sd-panel">
      <h2 className="sd-eyebrow">School profile</h2>
      <form
        className="mt-4 grid gap-4 sm:grid-cols-2"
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
        {field("name", "School name")}
        {field("registration_reference", "Registration reference")}
        {field("address", "School address")}
        {field("student_population", "Student population", "number")}
        {field("business_email", "Account email", "email")}
        {field("business_phone", "Account phone")}
        {field("meal_coordinator_name", "Meal coordinator")}
        {field("meal_coordinator_phone", "Coordinator phone")}
        <label className="sd-field sm:col-span-2">
          <span className="sd-field-label">Meal service notes</span>
          <textarea className="sd-textarea" rows={3} value={form.meal_service_notes} onChange={set("meal_service_notes")} disabled={!editable} />
        </label>
        <label className="sd-field sm:col-span-2">
          <span className="sd-field-label">Packaging and labelling instructions</span>
          <textarea className="sd-textarea" rows={3} value={form.packaging_instructions} onChange={set("packaging_instructions")} disabled={!editable} />
        </label>
        {editable && (
          <div className="sm:col-span-2">
            <button type="submit" className="sd-btn sd-btn--primary">Save profile</button>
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
    <section className="sd-panel">
      <h2 className="sd-eyebrow flex items-center gap-2"><MapPin size={14} aria-hidden="true" /> Delivery locations</h2>
      <ul className="mt-3 grid gap-2">
        {school.locations.length === 0 && <li className="text-sm text-[var(--color-text-secondary)]">No delivery locations recorded yet.</li>}
        {school.locations.map((location) => (
          <li key={location.id} className="sd-inset flex flex-wrap items-center justify-between gap-2 p-3 text-sm">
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
              <button type="button" onClick={() => onDeactivate(location.id)} className="sd-btn sd-btn--ghost sd-btn--sm text-[var(--color-danger)]">Deactivate</button>
            )}
          </li>
        ))}
      </ul>

      {editable && (
        <form
          className="mt-4 grid gap-3 sm:grid-cols-2"
          onSubmit={(event) => {
            event.preventDefault();
            onAdd(form);
            setForm({ label: "", address_line: "", city: "", area: "", delivery_instructions: "" });
          }}
        >
          <label className="sd-field">
            <span className="sd-field-label">Label</span>
            <input className="sd-input" value={form.label} onChange={(e) => setForm({ ...form, label: e.target.value })} required />
          </label>
          <label className="sd-field">
            <span className="sd-field-label">City</span>
            <input className="sd-input" value={form.city} onChange={(e) => setForm({ ...form, city: e.target.value })} required />
          </label>
          <label className="sd-field">
            <span className="sd-field-label">Address</span>
            <input className="sd-input" value={form.address_line} onChange={(e) => setForm({ ...form, address_line: e.target.value })} required />
          </label>
          <label className="sd-field">
            <span className="sd-field-label">Area</span>
            <input className="sd-input" value={form.area} onChange={(e) => setForm({ ...form, area: e.target.value })} />
          </label>
          <label className="sd-field sm:col-span-2">
            <span className="sd-field-label">Delivery instructions</span>
            <input className="sd-input" value={form.delivery_instructions} onChange={(e) => setForm({ ...form, delivery_instructions: e.target.value })} />
          </label>
          <div className="sm:col-span-2">
            <button type="submit" className="sd-btn sd-btn--primary"><Plus size={15} aria-hidden="true" /> Add location</button>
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
  const restaurantName = useRestaurantName();

  return (
    <section className="sd-panel">
      <h2 className="sd-eyebrow">Authorized representatives</h2>
      <ul className="mt-3 grid gap-2">
        {school.representatives.map((representative) => (
          <li key={representative.id} className="sd-inset flex flex-wrap items-center justify-between gap-2 p-3 text-sm">
            <div>
              <p className="font-semibold text-[var(--color-text)]">{representative.customer?.name ?? "Representative"}</p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {representative.customer?.email ?? representative.customer?.phone ?? ""} · {roleLabels[representative.role] ?? representative.role}
                {representative.status !== "active" && ` · ${representative.status}`}
              </p>
            </div>
            {canManage && representative.role !== "owner" && (
              <div className="flex flex-wrap items-center gap-2">
                <Tooltip label={`Change the role of ${representative.customer?.name ?? "this representative"}`}>
                  <select
                    className="sd-select min-h-9 w-auto py-1.5 text-xs"
                    aria-label={`Role for ${representative.customer?.name ?? "representative"}`}
                    value={representative.role}
                    onChange={(event) => onRole(representative.id, event.target.value)}
                  >
                    {assignableRoles.map((role) => <option key={role} value={role}>{roleLabels[role]}</option>)}
                  </select>
                </Tooltip>
                <button
                  type="button"
                  onClick={() => onStatus(representative.id, representative.status === "active" ? "suspended" : "active")}
                  className="sd-btn sd-btn--secondary sd-btn--sm"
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
          className="mt-4 grid gap-3 sm:grid-cols-3"
          onSubmit={(event) => {
            event.preventDefault();
            onAdd(form);
            setForm({ email: "", role: "meal_coordinator" });
          }}
        >
          <label className="sd-field sm:col-span-2">
            <span className="sd-field-label">Representative email</span>
            <input type="email" className="sd-input" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} required />
          </label>
          <label className="sd-field">
            <span className="sd-field-label">Role</span>
            <select className="sd-select" value={form.role} onChange={(e) => setForm({ ...form, role: e.target.value })}>
              {assignableRoles.map((role) => <option key={role} value={role}>{roleLabels[role]}</option>)}
            </select>
          </label>
          <div className="sm:col-span-3">
            <button type="submit" className="sd-btn sd-btn--primary"><Plus size={15} aria-hidden="true" /> Add representative</button>
            <p className="sd-hint mt-2">The person must already hold a {restaurantName} customer account.</p>
          </div>
        </form>
      )}
    </section>
  );
}
