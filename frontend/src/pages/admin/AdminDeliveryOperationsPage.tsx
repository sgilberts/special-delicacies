import { useCallback, useEffect, useState } from "react";
import { RefreshCw } from "lucide-react";
import api from "@/lib/api";
import { useToast } from "@/components/ui/useToast";
import { apiMessage, type FleetDashboard } from "@/lib/deliveryApi";

const cardClass = "rounded-2xl border bg-[var(--color-surface)] p-4 sm:p-5";
const borderStyle = { borderColor: "var(--color-border)" } as const;
const fieldClass =
  "min-h-11 w-full rounded-xl border bg-[var(--color-surface)] px-3 text-sm text-[var(--color-text)] outline-none focus:border-[var(--color-accent)]";
const buttonClass =
  "inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border px-3 text-sm font-semibold text-[var(--color-text)] disabled:cursor-not-allowed disabled:opacity-50";

type Operations = {
  totals: Record<string, number>;
  drivers: { id: number; name: string; deliveries: number }[];
  zones: { name: string; deliveries: number }[];
  fleet: FleetDashboard;
};

/** Phase 24 (P24.9) — delivery operations dashboard. Operational counts only. */
export default function AdminDeliveryOperationsPage() {
  const { error: toastError } = useToast();
  const [dateFrom, setDateFrom] = useState("");
  const [dateTo, setDateTo] = useState("");
  const [data, setData] = useState<Operations | null>(null);
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    setBusy(true);
    try {
      const response = await api.get("/admin/delivery/operations", {
        params: { date_from: dateFrom || undefined, date_to: dateTo || undefined },
      });
      setData(response.data.data);
    } catch (error) {
      toastError(apiMessage(error, "Could not load delivery operations."));
    } finally {
      setBusy(false);
    }
  }, [dateFrom, dateTo, toastError]);

  useEffect(() => {
    void load();
  }, [load]);

  const totals = data?.totals ?? {};

  return (
    <div className="space-y-4 sm:space-y-6">
      <header className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-xl font-semibold text-[var(--color-text)] sm:text-2xl">Delivery Operations</h1>
          <p className="mt-1 text-sm text-[var(--color-text-muted)]">
            Delivery volumes, driver workload and exceptions. Operational figures only — no revenue or accounting totals.
          </p>
        </div>
        <button type="button" className={buttonClass} style={borderStyle} onClick={() => void load()} disabled={busy}>
          <RefreshCw className={`h-4 w-4 ${busy ? "animate-spin" : ""}`} /> Refresh
        </button>
      </header>

      <div className={`${cardClass} grid gap-2 sm:grid-cols-2 lg:grid-cols-4`} style={borderStyle}>
        <label className="text-sm text-[var(--color-text-muted)]">
          From
          <input type="date" className={`${fieldClass} mt-1`} style={borderStyle} value={dateFrom} onChange={(event) => setDateFrom(event.target.value)} />
        </label>
        <label className="text-sm text-[var(--color-text-muted)]">
          To
          <input type="date" className={`${fieldClass} mt-1`} style={borderStyle} value={dateTo} onChange={(event) => setDateTo(event.target.value)} />
        </label>
      </div>

      <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-6">
        {[
          ["Deliveries", totals.deliveries],
          ["Awaiting dispatch", totals.awaiting_dispatch],
          ["Assigned", totals.assigned],
          ["In progress", totals.in_transit],
          ["Completed", totals.completed],
          ["Failed", totals.failed],
        ].map(([label, value]) => (
          <div key={String(label)} className="rounded-xl border p-3" style={borderStyle}>
            <p className="text-[11px] uppercase tracking-wide text-[var(--color-text-muted)]">{label}</p>
            <p className="mt-1 text-xl font-semibold text-[var(--color-text)]">{Number(value ?? 0)}</p>
          </div>
        ))}
      </div>

      <div className="grid gap-3 lg:grid-cols-2">
        <section className={cardClass} style={borderStyle} aria-label="Deliveries by driver">
          <h2 className="text-base font-semibold text-[var(--color-text)]">Deliveries by driver</h2>
          {data && data.drivers.length > 0 ? (
            <ul className="mt-3 space-y-2">
              {data.drivers.map((driver) => (
                <li key={driver.id} className="flex items-center justify-between gap-2 border-b pb-2 text-sm last:border-b-0" style={borderStyle}>
                  <span className="truncate text-[var(--color-text)]">{driver.name}</span>
                  <span className="font-semibold text-[var(--color-text)]">{driver.deliveries}</span>
                </li>
              ))}
            </ul>
          ) : (
            <p className="mt-2 text-sm text-[var(--color-text-muted)]">No assigned deliveries in this period.</p>
          )}
        </section>

        <section className={cardClass} style={borderStyle} aria-label="Deliveries by zone">
          <h2 className="text-base font-semibold text-[var(--color-text)]">Deliveries by zone</h2>
          {data && data.zones.length > 0 ? (
            <ul className="mt-3 space-y-2">
              {data.zones.map((zone) => (
                <li key={zone.name} className="flex items-center justify-between gap-2 border-b pb-2 text-sm last:border-b-0" style={borderStyle}>
                  <span className="truncate text-[var(--color-text)]">{zone.name}</span>
                  <span className="font-semibold text-[var(--color-text)]">{zone.deliveries}</span>
                </li>
              ))}
            </ul>
          ) : (
            <p className="mt-2 text-sm text-[var(--color-text-muted)]">No zoned deliveries in this period.</p>
          )}
        </section>
      </div>

      <section className={cardClass} style={borderStyle} aria-label="Fleet readiness">
        <h2 className="text-base font-semibold text-[var(--color-text)]">Fleet readiness</h2>
        <div className="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-4">
          {[
            ["Available drivers", data?.fleet.drivers.available],
            ["On delivery", data?.fleet.drivers.on_delivery],
            ["Active vehicles", data?.fleet.vehicles.active],
            ["Open exceptions", totals.exceptions_open],
          ].map(([label, value]) => (
            <div key={String(label)} className="rounded-xl border p-3" style={borderStyle}>
              <p className="text-[11px] uppercase tracking-wide text-[var(--color-text-muted)]">{label}</p>
              <p className="mt-1 text-xl font-semibold text-[var(--color-text)]">{Number(value ?? 0)}</p>
            </div>
          ))}
        </div>
      </section>
    </div>
  );
}
