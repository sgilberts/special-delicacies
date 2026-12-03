import { useCallback, useEffect, useMemo, useState } from "react";
import { AlertTriangle, CheckCircle2, RefreshCw, Truck, XCircle } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { usePrompt } from "@/components/ui/ConfirmDialog";
import { useToast } from "@/components/ui/useToast";
import {
  apiMessage,
  formatDay,
  formatWhen,
  type DeliveryExceptionRow,
  type DispatchRow,
  type DriverOption,
  type VehicleOption,
} from "@/lib/deliveryApi";

const cardClass = "rounded-2xl border bg-[var(--color-surface)] p-4 sm:p-5";
const borderStyle = { borderColor: "var(--color-border)" } as const;
const fieldClass =
  "min-h-11 w-full rounded-xl border bg-[var(--color-surface)] px-3 text-sm text-[var(--color-text)] outline-none focus:border-[var(--color-accent)]";
const buttonClass =
  "inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border px-3 text-sm font-semibold text-[var(--color-text)] disabled:cursor-not-allowed disabled:opacity-50";
const primaryButtonClass =
  "inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-[var(--color-accent)] px-4 text-sm font-semibold text-[var(--color-accent-contrast,#fff)] disabled:cursor-not-allowed disabled:opacity-50";

const DISPATCH_FILTERS = [
  { value: "", label: "All deliveries" },
  { value: "awaiting_dispatch", label: "Awaiting dispatch" },
  { value: "assigned", label: "Assigned" },
  { value: "collected_by_driver", label: "Collected" },
  { value: "in_transit", label: "In transit" },
  { value: "delivered", label: "Delivered" },
  { value: "failed", label: "Failed" },
];

/** Phase 24 (P24.4) — the dispatch command centre on the Phase 17 delivery lane. */
export default function AdminDispatchCentrePage() {
  const { user } = useAuth();
  const prompt = usePrompt();
  const { success, error: toastError } = useToast();
  const permissions = user?.permissions ?? [];

  const canAssign = hasAnyPermission(permissions, ["delivery.dispatch.assign"], user?.roles);
  const canReassign = hasAnyPermission(permissions, ["delivery.dispatch.reassign"], user?.roles);
  const canCancel = hasAnyPermission(permissions, ["delivery.dispatch.cancel_assignment"], user?.roles);
  const canResolve = hasAnyPermission(permissions, ["delivery.dispatch.manage"], user?.roles);

  const [date, setDate] = useState("");
  const [status, setStatus] = useState("");
  const [search, setSearch] = useState("");
  const [rows, setRows] = useState<DispatchRow[]>([]);
  const [counts, setCounts] = useState<Record<string, number>>({});
  const [drivers, setDrivers] = useState<DriverOption[]>([]);
  const [vehicles, setVehicles] = useState<VehicleOption[]>([]);
  const [exceptions, setExceptions] = useState<DeliveryExceptionRow[]>([]);
  const [busy, setBusy] = useState(false);
  const [selection, setSelection] = useState<Record<number, { driver: string; vehicle: string }>>({});

  const load = useCallback(async () => {
    setBusy(true);
    try {
      const [board, exceptionList] = await Promise.all([
        api.get("/admin/delivery/board", { params: { date: date || undefined, dispatch_status: status || undefined, search: search || undefined } }),
        api.get("/admin/delivery/exceptions", { params: { resolution_status: "open" } }),
      ]);
      setRows(board.data.data ?? []);
      setCounts(board.data.counts ?? {});
      setDrivers(board.data.drivers ?? []);
      setVehicles(board.data.vehicles ?? []);
      setExceptions(exceptionList.data.data ?? []);
    } catch (error) {
      toastError(apiMessage(error, "Could not load the dispatch board."));
    } finally {
      setBusy(false);
    }
  }, [date, status, search, toastError]);

  useEffect(() => {
    void load();
  }, [load]);

  const availableVehicles = useMemo(
    () => (driverId: string) => vehicles.filter((vehicle) => !vehicle.assigned_driver_id || String(vehicle.assigned_driver_id) === driverId),
    [vehicles],
  );

  const setChoice = (rowId: number, patch: Partial<{ driver: string; vehicle: string }>) => {
    setSelection((current) => ({ ...current, [rowId]: { ...{ driver: "", vehicle: "" }, ...current[rowId], ...patch } }));
  };

  const assign = async (row: DispatchRow, reassign: boolean) => {
    const choice = selection[row.id];
    if (!choice?.driver) {
      toastError("Select an available driver first.");
      return;
    }
    let reason: string | null = null;
    if (reassign) {
      reason = await prompt({
        title: "Reassign this delivery",
        message: "Record why the delivery is moving to another driver.",
        label: "Reason",
        confirmLabel: "Reassign",
      });
      if (!reason?.trim()) return;
    }
    try {
      await api.post(`/admin/delivery/deliveries/${row.id}/${reassign ? "reassign" : "assign"}`, {
        driver_profile_id: Number(choice.driver),
        delivery_vehicle_id: choice.vehicle ? Number(choice.vehicle) : undefined,
        reason: reason ?? undefined,
      });
      success(reassign ? "Delivery reassigned." : "Delivery assigned.");
      setSelection((current) => ({ ...current, [row.id]: { driver: "", vehicle: "" } }));
      await load();
    } catch (error) {
      toastError(apiMessage(error, "Could not assign the delivery."));
    }
  };

  const cancelAssignment = async (row: DispatchRow) => {
    const reason = await prompt({
      title: "Cancel this assignment",
      message: "The delivery returns to the awaiting-dispatch queue.",
      label: "Reason",
      confirmLabel: "Cancel assignment",
    });
    if (!reason?.trim()) return;
    try {
      await api.post(`/admin/delivery/deliveries/${row.id}/cancel-assignment`, { reason });
      success("Assignment cancelled.");
      await load();
    } catch (error) {
      toastError(apiMessage(error, "Could not cancel the assignment."));
    }
  };

  const resolveException = async (exception: DeliveryExceptionRow, resolution: "resolved" | "dismissed") => {
    const notes = await prompt({
      title: resolution === "resolved" ? "Resolve exception" : "Dismiss exception",
      message: "Record the outcome for the delivery record.",
      label: "Outcome",
      confirmLabel: resolution === "resolved" ? "Resolve" : "Dismiss",
    });
    if (!notes?.trim()) return;
    try {
      await api.patch(`/admin/delivery/exceptions/${exception.id}/resolve`, {
        resolution_status: resolution,
        resolution_notes: notes,
      });
      success("Exception updated.");
      await load();
    } catch (error) {
      toastError(apiMessage(error, "Could not update the exception."));
    }
  };

  return (
    <div className="space-y-4 sm:space-y-6">
      <header className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-xl font-semibold text-[var(--color-text)] sm:text-2xl">Dispatch Centre</h1>
          <p className="mt-1 text-sm text-[var(--color-text-muted)]">
            Deliveries the kitchen has packaged and handed over. Assign an available driver and vehicle, or reassign with a recorded reason.
          </p>
        </div>
        <button type="button" className={buttonClass} style={borderStyle} onClick={() => void load()} disabled={busy}>
          <RefreshCw className={`h-4 w-4 ${busy ? "animate-spin" : ""}`} /> Refresh
        </button>
      </header>

      <div className="grid grid-cols-2 gap-2 sm:grid-cols-4 lg:grid-cols-7">
        {[
          ["Ready to assign", counts.ready_to_assign],
          ["Assigned", counts.assigned],
          ["Collected", counts.collected],
          ["In transit", counts.in_transit],
          ["Delivered", counts.delivered],
          ["Failed", counts.failed],
          ["Open exceptions", counts.exceptions_open],
        ].map(([label, value]) => (
          <div key={String(label)} className="rounded-xl border p-3" style={borderStyle}>
            <p className="text-[11px] uppercase tracking-wide text-[var(--color-text-muted)]">{label}</p>
            <p className="mt-1 text-xl font-semibold text-[var(--color-text)]">{Number(value ?? 0)}</p>
          </div>
        ))}
      </div>

      <div className={`${cardClass} grid gap-2 sm:grid-cols-3`} style={borderStyle}>
        <label className="text-sm text-[var(--color-text-muted)]">
          Fulfilment date
          <input type="date" className={`${fieldClass} mt-1`} style={borderStyle} value={date} onChange={(event) => setDate(event.target.value)} />
        </label>
        <label className="text-sm text-[var(--color-text-muted)]">
          Dispatch state
          <select className={`${fieldClass} mt-1`} style={borderStyle} value={status} onChange={(event) => setStatus(event.target.value)}>
            {DISPATCH_FILTERS.map((option) => (
              <option key={option.value} value={option.value}>
                {option.label}
              </option>
            ))}
          </select>
        </label>
        <label className="text-sm text-[var(--color-text-muted)]">
          Search
          <input
            className={`${fieldClass} mt-1`}
            style={borderStyle}
            value={search}
            onChange={(event) => setSearch(event.target.value)}
            placeholder="Reference or customer"
          />
        </label>
      </div>

      <section className="space-y-3" aria-label="Deliveries">
        {rows.length === 0 && <p className="text-sm text-[var(--color-text-muted)]">No deliveries match this filter.</p>}
        {rows.map((row) => {
          const choice = selection[row.id] ?? { driver: "", vehicle: "" };
          const assigned = Boolean(row.driver);
          return (
            <article key={row.id} className={cardClass} style={borderStyle}>
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                  <p className="truncate font-semibold text-[var(--color-text)]">{row.reference}</p>
                  <p className="truncate text-xs text-[var(--color-text-muted)]">
                    {row.customer_label ?? row.organisation ?? "Delivery"} · {row.delivery_zone ?? "no zone"} · {formatDay(row.fulfilment_date)}
                  </p>
                </div>
                <span className="rounded-full border px-2 py-1 text-xs font-semibold" style={borderStyle}>
                  {row.dispatch_label ?? "Awaiting dispatch"}
                </span>
              </div>

              <dl className="mt-3 grid grid-cols-2 gap-2 text-sm sm:grid-cols-4">
                <div>
                  <dt className="text-xs text-[var(--color-text-muted)]">Driver</dt>
                  <dd className="text-[var(--color-text)]">{row.driver?.display_name ?? "Unassigned"}</dd>
                </div>
                <div>
                  <dt className="text-xs text-[var(--color-text-muted)]">Vehicle</dt>
                  <dd className="text-[var(--color-text)]">{row.vehicle?.registration_number ?? "—"}</dd>
                </div>
                <div>
                  <dt className="text-xs text-[var(--color-text-muted)]">Assigned</dt>
                  <dd className="text-[var(--color-text)]">{formatWhen(row.assigned_at)}</dd>
                </div>
                <div>
                  <dt className="text-xs text-[var(--color-text-muted)]">Delivered</dt>
                  <dd className="text-[var(--color-text)]">{formatWhen(row.delivered_at)}</dd>
                </div>
              </dl>

              {row.failure_reason && (
                <p className="mt-2 flex items-start gap-2 rounded-xl border p-2 text-sm text-[var(--color-text)]" style={borderStyle}>
                  <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" /> {row.failure_reason}
                </p>
              )}

              {(canAssign || canReassign) && row.can_assign && (
                <div className="mt-3 grid gap-2 sm:grid-cols-3">
                  <label className="text-xs text-[var(--color-text-muted)]">
                    Driver
                    <select
                      className={`${fieldClass} mt-1`}
                      style={borderStyle}
                      value={choice.driver}
                      onChange={(event) => setChoice(row.id, { driver: event.target.value, vehicle: "" })}
                    >
                      <option value="">Select an available driver</option>
                      {drivers.map((driver) => (
                        <option key={driver.id} value={driver.id}>
                          {driver.display_name} ({driver.active_deliveries} active)
                        </option>
                      ))}
                    </select>
                  </label>
                  <label className="text-xs text-[var(--color-text-muted)]">
                    Vehicle (optional)
                    <select
                      className={`${fieldClass} mt-1`}
                      style={borderStyle}
                      value={choice.vehicle}
                      onChange={(event) => setChoice(row.id, { vehicle: event.target.value })}
                    >
                      <option value="">No vehicle recorded</option>
                      {availableVehicles(choice.driver).map((vehicle) => (
                        <option key={vehicle.id} value={vehicle.id}>
                          {vehicle.registration_number}
                        </option>
                      ))}
                    </select>
                  </label>
                  <div className="flex items-end gap-2">
                    <button
                      type="button"
                      className={`${primaryButtonClass} flex-1`}
                      onClick={() => void assign(row, assigned)}
                      disabled={assigned ? !canReassign : !canAssign}
                    >
                      <Truck className="h-4 w-4" /> {assigned ? "Reassign" : "Assign"}
                    </button>
                    {canCancel && assigned && row.dispatch_status === "assigned" && (
                      <button type="button" className={buttonClass} style={borderStyle} onClick={() => void cancelAssignment(row)}>
                        <XCircle className="h-4 w-4" /> Cancel
                      </button>
                    )}
                  </div>
                </div>
              )}
            </article>
          );
        })}
      </section>

      <section className={cardClass} style={borderStyle} aria-label="Delivery exceptions">
        <h2 className="flex items-center gap-2 text-base font-semibold text-[var(--color-text)]">
          <AlertTriangle className="h-4 w-4" /> Open delivery exceptions
        </h2>
        {exceptions.length === 0 ? (
          <p className="mt-2 flex items-center gap-2 text-sm text-[var(--color-text-muted)]">
            <CheckCircle2 className="h-4 w-4" /> No open exceptions.
          </p>
        ) : (
          <ul className="mt-3 space-y-2">
            {exceptions.map((exception) => (
              <li key={exception.id} className="rounded-xl border p-3" style={borderStyle}>
                <div className="flex flex-wrap items-start justify-between gap-2">
                  <div className="min-w-0">
                    <p className="font-semibold text-[var(--color-text)]">{exception.category_label}</p>
                    <p className="text-xs text-[var(--color-text-muted)]">
                      {exception.delivery?.reference ?? "Delivery"} · {formatWhen(exception.reported_at)} · {exception.reported_by ?? "Unknown"}
                    </p>
                  </div>
                  <span className="rounded-full border px-2 py-1 text-xs" style={borderStyle}>
                    {exception.resolution_status}
                  </span>
                </div>
                <p className="mt-2 text-sm text-[var(--color-text)]">{exception.description}</p>
                {canResolve && (
                  <div className="mt-2 flex flex-wrap gap-2">
                    <button type="button" className={buttonClass} style={borderStyle} onClick={() => void resolveException(exception, "resolved")}>
                      Resolve
                    </button>
                    <button type="button" className={buttonClass} style={borderStyle} onClick={() => void resolveException(exception, "dismissed")}>
                      Dismiss
                    </button>
                  </div>
                )}
              </li>
            ))}
          </ul>
        )}
        <p className="mt-3 text-xs text-[var(--color-text-muted)]">
          Recording or resolving an exception creates no refund, credit or cancellation.
        </p>
      </section>
    </div>
  );
}
