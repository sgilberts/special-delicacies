import { useCallback, useEffect, useState } from "react";
import { Bike, Car, Plus, RefreshCw, Truck, UserRound } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useToast } from "@/components/ui/useToast";
import {
  DRIVER_STATUSES,
  VEHICLE_STATUSES,
  apiMessage,
  type DriverRow,
  type FleetDashboard,
  type VehicleRow,
} from "@/lib/deliveryApi";

const cardClass = "rounded-2xl border bg-[var(--color-surface)] p-4 sm:p-5";
const borderStyle = { borderColor: "var(--color-border)" } as const;
const fieldClass =
  "min-h-11 w-full rounded-xl border bg-[var(--color-surface)] px-3 text-sm text-[var(--color-text)] outline-none focus:border-[var(--color-accent)]";
const buttonClass =
  "inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border px-3 text-sm font-semibold text-[var(--color-text)] disabled:cursor-not-allowed disabled:opacity-50";
const primaryButtonClass =
  "inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-[var(--color-accent)] px-4 text-sm font-semibold text-[var(--color-accent-contrast,#fff)] disabled:cursor-not-allowed disabled:opacity-50";

type Tab = "overview" | "drivers" | "vehicles";
type StaffCandidate = { id: number; name: string; email: string };

function Stat({ label, value }: { label: string; value: number | undefined }) {
  return (
    <div className="rounded-xl border p-3" style={borderStyle}>
      <p className="text-xs uppercase tracking-wide text-[var(--color-text-muted)]">{label}</p>
      <p className="mt-1 text-2xl font-semibold text-[var(--color-text)]">{value ?? 0}</p>
    </div>
  );
}

/** Phase 24 (P24.3) — delivery fleet: drivers, vehicles and their availability. */
export default function AdminFleetPage() {
  const { user } = useAuth();
  const { success, error: toastError } = useToast();
  const permissions = user?.permissions ?? [];

  const canManageDrivers = hasAnyPermission(permissions, ["fleet.manage_drivers"], user?.roles);
  const canManageVehicles = hasAnyPermission(permissions, ["fleet.manage_vehicles"], user?.roles);
  const canManageAvailability = hasAnyPermission(permissions, ["fleet.manage_availability"], user?.roles);

  const [tab, setTab] = useState<Tab>("overview");
  const [dashboard, setDashboard] = useState<FleetDashboard | null>(null);
  const [drivers, setDrivers] = useState<DriverRow[]>([]);
  const [vehicles, setVehicles] = useState<VehicleRow[]>([]);
  const [candidates, setCandidates] = useState<StaffCandidate[]>([]);
  const [busy, setBusy] = useState(false);

  const [newDriver, setNewDriver] = useState({ user_id: "", display_name: "", contact_phone: "" });
  const [newVehicle, setNewVehicle] = useState({ vehicle_type: "", registration_number: "", description: "" });

  const load = useCallback(async () => {
    setBusy(true);
    try {
      const [dash, driverList, vehicleList] = await Promise.all([
        api.get("/admin/fleet/dashboard"),
        api.get("/admin/fleet/drivers"),
        api.get("/admin/fleet/vehicles"),
      ]);
      setDashboard(dash.data.data);
      setDrivers(driverList.data.data ?? []);
      setVehicles(vehicleList.data.data ?? []);
      if (canManageDrivers) {
        const list = await api.get("/admin/fleet/driver-candidates");
        setCandidates(list.data.data ?? []);
      }
    } catch (error) {
      toastError(apiMessage(error, "Could not load the delivery fleet."));
    } finally {
      setBusy(false);
    }
  }, [canManageDrivers, toastError]);

  useEffect(() => {
    void load();
  }, [load]);

  const createDriver = async () => {
    if (!newDriver.user_id) {
      toastError("Select the staff account this driver signs in with.");
      return;
    }
    try {
      await api.post("/admin/fleet/drivers", {
        user_id: Number(newDriver.user_id),
        display_name: newDriver.display_name || undefined,
        contact_phone: newDriver.contact_phone || undefined,
      });
      setNewDriver({ user_id: "", display_name: "", contact_phone: "" });
      success("Driver profile created.");
      await load();
    } catch (error) {
      toastError(apiMessage(error, "Could not create the driver profile."));
    }
  };

  const changeDriverStatus = async (driver: DriverRow, status: string) => {
    try {
      await api.patch(`/admin/fleet/drivers/${driver.id}/status`, { status });
      success(`${driver.display_name} is now ${status}.`);
      await load();
    } catch (error) {
      toastError(apiMessage(error, "Could not change the driver status."));
    }
  };

  const changeAvailability = async (driver: DriverRow, availability: string) => {
    try {
      await api.patch(`/admin/fleet/drivers/${driver.id}/availability`, { availability });
      success(`${driver.display_name} is ${availability.replace(/_/g, " ")}.`);
      await load();
    } catch (error) {
      toastError(apiMessage(error, "Could not change the driver availability."));
    }
  };

  const createVehicle = async () => {
    if (!newVehicle.vehicle_type || !newVehicle.registration_number) {
      toastError("A vehicle type and registration number are required.");
      return;
    }
    try {
      await api.post("/admin/fleet/vehicles", newVehicle);
      setNewVehicle({ vehicle_type: "", registration_number: "", description: "" });
      success("Vehicle added to the fleet.");
      await load();
    } catch (error) {
      toastError(apiMessage(error, "Could not add the vehicle."));
    }
  };

  const changeVehicleStatus = async (vehicle: VehicleRow, operational_status: string) => {
    try {
      await api.put(`/admin/fleet/vehicles/${vehicle.id}`, { operational_status });
      success(`${vehicle.registration_number} is now ${operational_status.replace(/_/g, " ")}.`);
      await load();
    } catch (error) {
      toastError(apiMessage(error, "Could not update the vehicle."));
    }
  };

  const tabs: { id: Tab; label: string }[] = [
    { id: "overview", label: "Overview" },
    { id: "drivers", label: "Drivers" },
    { id: "vehicles", label: "Vehicles" },
  ];

  return (
    <div className="space-y-4 sm:space-y-6">
      <header className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-xl font-semibold text-[var(--color-text)] sm:text-2xl">Delivery Fleet</h1>
          <p className="mt-1 text-sm text-[var(--color-text-muted)]">
            Drivers, vehicles and availability. A driver profile attaches to an existing staff account — no separate login.
          </p>
        </div>
        <button type="button" className={buttonClass} style={borderStyle} onClick={() => void load()} disabled={busy}>
          <RefreshCw className={`h-4 w-4 ${busy ? "animate-spin" : ""}`} /> Refresh
        </button>
      </header>

      <div role="tablist" aria-label="Fleet sections" className="flex flex-wrap gap-2">
        {tabs.map((item) => (
          <button
            key={item.id}
            type="button"
            role="tab"
            aria-selected={tab === item.id}
            onClick={() => setTab(item.id)}
            className={`${buttonClass} ${tab === item.id ? "border-[var(--color-accent)]" : ""}`}
            style={borderStyle}
          >
            {item.label}
          </button>
        ))}
      </div>

      {tab === "overview" && (
        <section className={cardClass} style={borderStyle} aria-label="Fleet overview">
          <h2 className="text-base font-semibold text-[var(--color-text)]">Today at a glance</h2>
          <div className="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-4">
            <Stat label="Active drivers" value={dashboard?.drivers.active} />
            <Stat label="Available" value={dashboard?.drivers.available} />
            <Stat label="Assigned" value={dashboard?.drivers.assigned} />
            <Stat label="On delivery" value={dashboard?.drivers.on_delivery} />
            <Stat label="Suspended" value={dashboard?.drivers.suspended} />
            <Stat label="Active vehicles" value={dashboard?.vehicles.active} />
            <Stat label="Active deliveries" value={dashboard?.workload.active_deliveries} />
            <Stat label="Awaiting dispatch" value={dashboard?.workload.awaiting_dispatch} />
          </div>
        </section>
      )}

      {tab === "drivers" && (
        <section className="space-y-4" aria-label="Drivers">
          {canManageDrivers && (
            <div className={cardClass} style={borderStyle}>
              <h2 className="flex items-center gap-2 text-base font-semibold text-[var(--color-text)]">
                <Plus className="h-4 w-4" /> Add a driver
              </h2>
              <div className="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                <label className="text-sm text-[var(--color-text-muted)]">
                  Staff account
                  <select
                    className={`${fieldClass} mt-1`}
                    style={borderStyle}
                    value={newDriver.user_id}
                    onChange={(event) => setNewDriver({ ...newDriver, user_id: event.target.value })}
                  >
                    <option value="">Select a staff account</option>
                    {candidates.map((candidate) => (
                      <option key={candidate.id} value={candidate.id}>
                        {candidate.name} — {candidate.email}
                      </option>
                    ))}
                  </select>
                </label>
                <label className="text-sm text-[var(--color-text-muted)]">
                  Display name
                  <input
                    className={`${fieldClass} mt-1`}
                    style={borderStyle}
                    value={newDriver.display_name}
                    onChange={(event) => setNewDriver({ ...newDriver, display_name: event.target.value })}
                    placeholder="Defaults to the staff name"
                  />
                </label>
                <label className="text-sm text-[var(--color-text-muted)]">
                  Contact phone
                  <input
                    className={`${fieldClass} mt-1`}
                    style={borderStyle}
                    value={newDriver.contact_phone}
                    onChange={(event) => setNewDriver({ ...newDriver, contact_phone: event.target.value })}
                    inputMode="tel"
                  />
                </label>
                <div className="flex items-end">
                  <button type="button" className={`${primaryButtonClass} w-full`} onClick={() => void createDriver()}>
                    Add driver
                  </button>
                </div>
              </div>
            </div>
          )}

          <div className="grid gap-3 md:grid-cols-2">
            {drivers.length === 0 && (
              <p className="text-sm text-[var(--color-text-muted)]">No driver profiles yet.</p>
            )}
            {drivers.map((driver) => (
              <article key={driver.id} className={cardClass} style={borderStyle}>
                <div className="flex items-start justify-between gap-2">
                  <div>
                    <p className="font-semibold text-[var(--color-text)]">{driver.display_name}</p>
                    <p className="text-xs text-[var(--color-text-muted)]">
                      {driver.reference} · {driver.staff?.email ?? "no staff account"}
                    </p>
                  </div>
                  <span className="rounded-full border px-2 py-1 text-xs font-semibold" style={borderStyle}>
                    {driver.status_label}
                  </span>
                </div>

                <dl className="mt-3 grid grid-cols-2 gap-2 text-sm">
                  <div>
                    <dt className="text-xs text-[var(--color-text-muted)]">Availability</dt>
                    <dd className="font-medium text-[var(--color-text)]">{driver.availability_label}</dd>
                  </div>
                  <div>
                    <dt className="text-xs text-[var(--color-text-muted)]">Active deliveries</dt>
                    <dd className="font-medium text-[var(--color-text)]">{driver.active_deliveries}</dd>
                  </div>
                </dl>

                {canManageAvailability && driver.status === "active" && (
                  <label className="mt-3 block text-xs text-[var(--color-text-muted)]">
                    Availability
                    <select
                      className={`${fieldClass} mt-1`}
                      style={borderStyle}
                      value={["on_break", "unavailable"].includes(driver.availability) ? driver.availability : ""}
                      onChange={(event) => event.target.value && void changeAvailability(driver, event.target.value)}
                    >
                      <option value="">Automatic ({driver.availability_label.toLowerCase()})</option>
                      <option value="on_break">On break</option>
                      <option value="unavailable">Unavailable</option>
                    </select>
                  </label>
                )}

                {canManageDrivers && (
                  <label className="mt-2 block text-xs text-[var(--color-text-muted)]">
                    Account status
                    <select
                      className={`${fieldClass} mt-1`}
                      style={borderStyle}
                      value={driver.status}
                      onChange={(event) => void changeDriverStatus(driver, event.target.value)}
                    >
                      {DRIVER_STATUSES.map((status) => (
                        <option key={status} value={status}>
                          {status}
                        </option>
                      ))}
                    </select>
                  </label>
                )}
              </article>
            ))}
          </div>
        </section>
      )}

      {tab === "vehicles" && (
        <section className="space-y-4" aria-label="Vehicles">
          {canManageVehicles && (
            <div className={cardClass} style={borderStyle}>
              <h2 className="flex items-center gap-2 text-base font-semibold text-[var(--color-text)]">
                <Car className="h-4 w-4" /> Add a vehicle
              </h2>
              <div className="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                <label className="text-sm text-[var(--color-text-muted)]">
                  Type
                  <input
                    className={`${fieldClass} mt-1`}
                    style={borderStyle}
                    value={newVehicle.vehicle_type}
                    onChange={(event) => setNewVehicle({ ...newVehicle, vehicle_type: event.target.value })}
                    placeholder="Motorbike, van…"
                  />
                </label>
                <label className="text-sm text-[var(--color-text-muted)]">
                  Registration
                  <input
                    className={`${fieldClass} mt-1`}
                    style={borderStyle}
                    value={newVehicle.registration_number}
                    onChange={(event) => setNewVehicle({ ...newVehicle, registration_number: event.target.value })}
                  />
                </label>
                <label className="text-sm text-[var(--color-text-muted)]">
                  Description
                  <input
                    className={`${fieldClass} mt-1`}
                    style={borderStyle}
                    value={newVehicle.description}
                    onChange={(event) => setNewVehicle({ ...newVehicle, description: event.target.value })}
                  />
                </label>
                <div className="flex items-end">
                  <button type="button" className={`${primaryButtonClass} w-full`} onClick={() => void createVehicle()}>
                    Add vehicle
                  </button>
                </div>
              </div>
            </div>
          )}

          <div className="grid gap-3 md:grid-cols-2">
            {vehicles.length === 0 && <p className="text-sm text-[var(--color-text-muted)]">No vehicles recorded yet.</p>}
            {vehicles.map((vehicle) => (
              <article key={vehicle.id} className={cardClass} style={borderStyle}>
                <div className="flex items-start justify-between gap-2">
                  <div>
                    <p className="flex items-center gap-2 font-semibold text-[var(--color-text)]">
                      {vehicle.vehicle_type === "Motorbike" ? <Bike className="h-4 w-4" /> : <Truck className="h-4 w-4" />}
                      {vehicle.registration_number}
                    </p>
                    <p className="text-xs text-[var(--color-text-muted)]">
                      {vehicle.reference} · {vehicle.assigned_driver ? `Assigned to ${vehicle.assigned_driver.display_name}` : "No driver"}
                    </p>
                  </div>
                  <span className="rounded-full border px-2 py-1 text-xs font-semibold" style={borderStyle}>
                    {vehicle.is_active ? vehicle.status_label : "Inactive"}
                  </span>
                </div>
                {canManageVehicles && (
                  <label className="mt-3 block text-xs text-[var(--color-text-muted)]">
                    Operational status
                    <select
                      className={`${fieldClass} mt-1`}
                      style={borderStyle}
                      value={vehicle.operational_status}
                      onChange={(event) => void changeVehicleStatus(vehicle, event.target.value)}
                    >
                      {VEHICLE_STATUSES.map((status) => (
                        <option key={status} value={status}>
                          {status}
                        </option>
                      ))}
                    </select>
                  </label>
                )}
              </article>
            ))}
          </div>
        </section>
      )}

      <p className="flex items-center gap-2 text-xs text-[var(--color-text-muted)]">
        <UserRound className="h-3 w-3" /> Driver availability changes automatically with the deliveries in progress.
      </p>
    </div>
  );
}
