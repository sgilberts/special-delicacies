import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { AlertTriangle, ArrowRight, Bell, CalendarCheck2 } from "lucide-react";
import api from "@/lib/api";
import { ErrorBanner } from "@/components/inventory/InventoryUi";
import { STAFF_NOTIFICATIONS_UPDATED_EVENT } from "@/lib/notifications";
import { formatCedis } from "@/lib/hospitality";
import { combinedMoney } from "@/lib/serviceFinancials";
import type { ServiceKind, ServiceSummary } from "@/types/services";
import ServiceTable from "./ServiceTable";

const KINDS: Array<{ id: ServiceKind; label: string; manage: string }> = [
  { id: "reservations", label: "Reservations", manage: "/admin/reservations" },
  { id: "bookings", label: "Venue bookings", manage: "/admin/reservations" },
  { id: "bulk", label: "Kitchen bulk orders", manage: "/admin/catering" },
];

function Figure({ label, value, hint, alert }: { label: string; value: string | number; hint?: string; alert?: boolean }) {
  return (
    <div className="sd-inset min-w-0 p-3.5 max-lg:odd:last:col-span-2">
      <p className="text-xs font-semibold text-[var(--color-text-secondary)]">{label}</p>
      <p className={`mt-1 whitespace-nowrap font-display text-base sm:text-lg font-bold tabular-nums ${alert ? "text-[var(--color-danger)]" : "text-[var(--color-text)]"}`}>{value}</p>
      {hint && <p className="mt-0.5 text-xs text-[var(--color-text-secondary)]">{hint}</p>}
    </div>
  );
}

/**
 * Reservations, venue bookings and kitchen bulk orders on the dashboard. Every
 * figure is the server's; sections and amounts the viewer may not see are not
 * in the response at all.
 */
export default function ServiceOverview({ refresh }: { refresh: number }) {
  const [data, setData] = useState<ServiceSummary | null>(null);
  const [failed, setFailed] = useState(false);
  const [chosen, setChosen] = useState<ServiceKind | null>(null);
  const [live, setLive] = useState(0);

  const load = useCallback(async () => {
    try {
      const response = await api.get<{ data: ServiceSummary }>("/admin/dashboard/services");
      setData(response.data.data);
      setFailed(false);
    } catch {
      setFailed(true);
    }
  }, []);

  useEffect(() => { void load(); }, [load, refresh, live]);
  // A payment notification means these figures have changed.
  useEffect(() => {
    const onNotification = () => setLive((count) => count + 1);
    window.addEventListener(STAFF_NOTIFICATIONS_UPDATED_EVENT, onNotification);
    return () => window.removeEventListener(STAFF_NOTIFICATIONS_UPDATED_EVENT, onNotification);
  }, []);

  if (failed && !data) return <ErrorBanner message="Reservations and bulk orders could not be loaded. Refresh to try again." />;
  if (!data) return <div className="sd-panel h-64" aria-busy="true" aria-label="Loading reservations and bulk orders" />;

  const kinds = KINDS.filter(({ id }) => data.sections[id] !== null);
  if (kinds.length === 0) return null;
  const active = kinds.find(({ id }) => id === chosen) ?? kinds[0];
  const section = data.sections[active.id]!;
  const money = combinedMoney(data.sections);

  return (
    <section className="sd-panel space-y-5" aria-labelledby="service-overview-title">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h2 id="service-overview-title" className="sd-headline-sm flex items-center gap-2 text-[var(--color-text)]">
          <CalendarCheck2 size={18} className="text-[var(--color-accent)]" aria-hidden="true" />
          Reservations, bookings &amp; bulk orders
        </h2>
        <Link to={active.manage} className="sd-btn sd-btn--ghost sd-btn--sm">
          Manage {active.label.toLowerCase()} <ArrowRight size={14} aria-hidden="true" />
        </Link>
      </div>

      {money && (
        <>
          <div className="grid grid-cols-2 gap-3 lg:grid-cols-5">
            <Figure label="Invoiced" value={formatCedis(money.invoiced)} hint={`${money.invoices} invoice${money.invoices === 1 ? "" : "s"}`} />
            <Figure label="Verified payments" value={formatCedis(money.paid)} />
            <Figure label="Outstanding" value={formatCedis(money.outstanding)} hint={`${money.owing} with a balance`} alert={money.owing > 0} />
            <Figure label="Partially paid" value={money.partially_paid} hint="Includes deposits" />
            <Figure label="Fully paid" value={money.fully_paid} />
          </div>
          {money.completed_owing > 0 && (
            <p className="flex items-start gap-2 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-warning)_14%,transparent)] p-3 text-sm font-semibold text-[var(--color-text)]">
              <AlertTriangle size={16} className="mt-0.5 shrink-0 text-[var(--color-warning)]" aria-hidden="true" />
              {money.completed_owing} completed service{money.completed_owing === 1 ? " still has" : "s still have"} an unpaid balance.
            </p>
          )}
        </>
      )}

      <div className="sd-tabs" role="tablist" aria-label="Type of service">
        {kinds.map(({ id, label }) => (
          <button key={id} type="button" role="tab" id={`service-tab-${id}`} aria-controls="service-panel" aria-selected={active.id === id} onClick={() => setChosen(id)} className="sd-tab">
            {label} <span className="tabular-nums">({data.sections[id]?.total})</span>
          </button>
        ))}
      </div>

      <div id="service-panel" role="tabpanel" aria-labelledby={`service-tab-${active.id}`} className="space-y-5">
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
          <Figure label="Pending" value={section.pending} />
          <Figure label={active.id === "bulk" ? "Confirmed / in progress" : "Confirmed"} value={section.confirmed} />
          <Figure label="Completed" value={section.completed} />
          <Figure label="Upcoming" value={section.upcoming} hint="Pending or confirmed" />
        </div>
        <ServiceTable key={active.id} kind={active.id} money={section.money !== null} refresh={refresh + live} />
      </div>

      {data.recent_payments.length > 0 && (
        <div className="border-t border-[var(--color-border)] pt-4">
          <h3 className="mb-2 flex items-center gap-2 text-sm font-bold text-[var(--color-text)]"><Bell size={15} aria-hidden="true" /> Recent payments</h3>
          <ul className="divide-y divide-[var(--color-border)]">
            {data.recent_payments.map((payment) => (
              <li key={payment.id}>
                <Link to={`/admin/notifications/${payment.id}`} className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-0.5 py-2.5 text-sm no-underline hover:underline">
                  <span className={`text-[var(--color-text)] ${payment.read ? "" : "font-bold"}`}>{payment.title}</span>
                  <span className="text-xs text-[var(--color-text-secondary)]">{payment.body}</span>
                </Link>
              </li>
            ))}
          </ul>
        </div>
      )}
    </section>
  );
}
