import { useCallback, useEffect, useState } from "react";
import { Loader2, RefreshCw } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { apiMessage } from "@/lib/inventory";
import {
  EmptyState,
  ErrorBanner,
  LoadingState,
  PageHeader,
  Panel,
  StatCard,
  TableShell,
  Td,
  Th,
  buttonSecondary,
} from "@/components/inventory/InventoryUi";
import {
  DefinitionList,
  ForecastMethodPanel,
  ForecastTrend,
  Metric,
  PeriodControls,
  WarningsPanel,
  periodParams,
  type PeriodState,
} from "@/components/intelligence/IntelligenceUi";
import { formatPercent, type EventResult, type ReservationResult } from "@/lib/intelligence";

// Phase 27 — reservation and event demand trends. Reservation and event
// permissions are separate, so each section loads only when it is allowed.

export default function AdminReservationTrendsPage() {
  const { user } = useAuth();
  const permissions = user?.permissions ?? [];
  const canViewReservations = hasAnyPermission(permissions, ["business_intelligence.reservations.view"], user?.roles);
  const canViewEvents = hasAnyPermission(permissions, ["business_intelligence.events.view"], user?.roles);

  const [period, setPeriod] = useState<PeriodState>({ preset: "this_month", from: "", to: "" });
  const [reservations, setReservations] = useState<ReservationResult | null>(null);
  const [events, setEvents] = useState<EventResult | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const params = periodParams(period);
      if (canViewReservations) {
        const response = await api.get("/admin/intelligence/reservations", { params });
        setReservations(response.data.data ?? null);
      }
      if (canViewEvents) {
        const response = await api.get("/admin/intelligence/events", { params });
        setEvents(response.data.data ?? null);
      }
    } catch (cause) {
      setError(apiMessage(cause, "Reservation and event trends could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [period, canViewReservations, canViewEvents]);

  useEffect(() => {
    void load();
  }, [load]);

  return (
    <div>
      <PageHeader
        title="Reservation and event trends"
        subtitle="Recorded reservation and catering demand with conversion and confirmed-event outlook."
        actions={
          <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading}>
            {loading ? <Loader2 className="h-4 w-4 animate-spin" /> : <RefreshCw className="h-4 w-4" />} Refresh
          </button>
        }
      />

      <ErrorBanner message={error} />
      <PeriodControls value={period} onChange={setPeriod} />

      {loading && !reservations && !events ? <LoadingState label="Reading reservation and event records…" /> : null}

      {!canViewReservations && !canViewEvents && !loading && (
        <EmptyState message="Your role does not include reservation or event intelligence access." />
      )}

      {reservations && (
        <>
          <WarningsPanel warnings={reservations.warnings} />
          <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard label="Requests" value={reservations.reservations.requests} hint={reservations.period.label} />
            <StatCard label="Confirmed" value={reservations.reservations.confirmed} tone="success" />
            <StatCard label="Cancelled" value={reservations.reservations.cancelled} tone="warning" />
            <StatCard label="Conversion" value={formatPercent(reservations.reservations.conversion_percentage)} />
          </div>

          <Panel className="mb-4">
            <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Reservations by status</h2>
            {reservations.reservations.by_status.length === 0 ? (
              <EmptyState message="No reservations recorded for this period." />
            ) : (
              <TableShell>
                <thead>
                  <tr>
                    <Th>Status</Th>
                    <Th>Requests</Th>
                    <Th>Guests</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {reservations.reservations.by_status.map((row) => (
                    <tr key={row.status}>
                      <Td className="font-medium">{row.status}</Td>
                      <Td>{row.requests}</Td>
                      <Td>{row.guests}</Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            )}
            <p className="mt-2 text-xs text-[var(--color-text-secondary)]">{reservations.reservations.note}</p>
          </Panel>
        </>
      )}

      {events && (
        <>
          <WarningsPanel warnings={events.warnings} />
          <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard label="Confirmed events" value={events.events.confirmed_events_in_period} hint={events.period.label} />
            <StatCard label="Confirmed guests" value={events.events.confirmed_guests_in_period} tone="info" />
            <StatCard label="Quotation acceptance" value={formatPercent(events.events.quotation_acceptance_percentage)} hint={`${events.events.quotations_accepted} of ${events.events.quotations_issued} issued`} />
            <StatCard label="Upcoming confirmed" value={events.upcoming.confirmed_events} hint={`${events.upcoming.confirmed_guests} guests · ${events.upcoming.from} to ${events.upcoming.to}`} />
          </div>

          <Panel className="mb-4">
            <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Event enquiries by status</h2>
            {events.events.by_status.length === 0 ? (
              <EmptyState message="No event enquiries recorded for this period." />
            ) : (
              <TableShell>
                <thead>
                  <tr>
                    <Th>Status</Th>
                    <Th>Requests</Th>
                    <Th>Guests</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {events.events.by_status.map((row) => (
                    <tr key={row.status}>
                      <Td className="font-medium">{row.status}</Td>
                      <Td>{row.requests}</Td>
                      <Td>{row.guests}</Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            )}
            <p className="mt-2 text-xs text-[var(--color-text-secondary)]">{events.events.note}</p>
          </Panel>

          <ForecastMethodPanel forecast={events.forecast} extra="Confirmed events only; enquiries and unaccepted quotations are excluded." />

          <Panel className="mb-4">
            <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Event demand outlook</h2>
            <ForecastTrend points={events.forecast.points} unit="guests" />
            <div className="mt-3 grid gap-2 sm:grid-cols-2">
              <Metric label="Forecast guests" value={events.forecast.total} />
              <Metric label="Daily average" value={events.forecast.daily_average} />
            </div>
          </Panel>

          <DefinitionList items={events.definitions} />
        </>
      )}

      {reservations && <DefinitionList items={reservations.definitions} />}
    </div>
  );
}
