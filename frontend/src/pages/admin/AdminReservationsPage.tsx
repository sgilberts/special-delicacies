import { useCallback, useEffect, useState } from "react";
import { Check, Eye, RefreshCw, Save, Search, X } from "lucide-react";
import api from "@/lib/api";
import type { ReservationRecord } from "@/types/reservations";
import ReservationDetailModal from "@/components/admin/reservations/ReservationDetailModal";
import {
  EmptyState, ErrorBanner, LoadingState, Modal, PageHeader, Panel, StatCard, StatusPill,
  TableShell, Td, Th, buttonPrimary, buttonSecondary, inputClass,
} from "@/components/inventory/InventoryUi";
import { formatCedis } from "@/lib/hospitality";
import { financialTone } from "@/lib/serviceFinancials";
import { focusRowClass, useFocusHighlight } from "@/hooks/useFocusHighlight";

const STATUSES = ["pending", "awaiting_payment", "confirmed", "declined", "cancelled", "expired", "completed"] as const;

interface SettingsPayload {
  policy: {
    venue_capacity: number;
    venue_description: string;
    venue_enabled: boolean;
    opening_hours: { open: string; close: string } | null;
  };
  values: Record<string, string | number | null>;
}

interface StatsPayload {
  total?: number;
  pending?: number;
  confirmed?: number;
  cancelled?: number;
}

function toneFor(status: string) {
  if (status === "confirmed" || status === "completed") return "success" as const;
  if (["cancelled", "declined", "expired"].includes(status)) return "danger" as const;
  return "warning" as const;
}

/** Payment is shown beside the service status, never as part of it. */
function PaymentState({ reservation }: { reservation: ReservationRecord }) {
  const financials = reservation.financial_summary;
  if (!financials || financials.status === "not_billed") return null;
  return (
    <span className="mt-1.5 flex flex-col items-start gap-1">
      <StatusPill label={financials.status_label} tone={financialTone(financials.status)} />
      {Number(financials.outstanding) > 0 && ["confirmed", "completed"].includes(reservation.status) && (
        <span className="text-xs font-semibold tabular-nums text-[var(--color-text-secondary)]">{formatCedis(financials.outstanding)} outstanding</span>
      )}
    </span>
  );
}

export default function AdminReservationsPage() {
  const [rows, setRows] = useState<ReservationRecord[]>([]);
  const [stats, setStats] = useState<StatsPayload>({});
  const [meta, setMeta] = useState<{ current_page: number; last_page: number; total: number } | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [statusFilter, setStatusFilter] = useState("all");
  const [search, setSearch] = useState("");
  const [page, setPage] = useState(1);
  const [busyId, setBusyId] = useState<number | null>(null);
  const [action, setAction] = useState<{ reservation: ReservationRecord; kind: "decline" | "cancel" } | null>(null);
  const [reason, setReason] = useState("");
  const [detailId, setDetailId] = useState<number | null>(null);
  const [detailRefresh, setDetailRefresh] = useState(0);
  const focusedId = useFocusHighlight("reservation");

  // A notification's contextual action links to `?reservation=<id>`; open that
  // booking's details in the existing workspace instead of a generic list.
  useEffect(() => {
    if (focusedId) setDetailId(focusedId);
  }, [focusedId]);

  const [settings, setSettings] = useState<SettingsPayload | null>(null);
  const [venueCapacity, setVenueCapacity] = useState("");
  const [venueDescription, setVenueDescription] = useState("");
  const [venueEnabled, setVenueEnabled] = useState(true);
  const [settingsSaving, setSettingsSaving] = useState(false);
  const [settingsError, setSettingsError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const params: Record<string, string | number> = { page, per_page: 20 };
      if (statusFilter !== "all") params.status = statusFilter;
      if (search.trim()) params.search = search.trim();
      const res = await api.get<{ data: ReservationRecord[]; meta: typeof meta; stats?: StatsPayload }>("/admin/reservations", { params });
      setRows(res.data.data || []);
      setMeta(res.data.meta ?? null);
      setStats(res.data.stats ?? {});
    } catch {
      setError("We could not load reservations. Please retry.");
    } finally {
      setLoading(false);
    }
  }, [page, statusFilter, search]);

  const loadSettings = useCallback(async () => {
    try {
      const res = await api.get<{ data: SettingsPayload }>("/admin/reservations/settings");
      setSettings(res.data.data);
      setVenueCapacity(String(res.data.data.values.reservation_venue_capacity ?? res.data.data.policy.venue_capacity ?? 0));
      setVenueDescription(String(res.data.data.values.reservation_venue_description ?? res.data.data.policy.venue_description ?? ""));
      setVenueEnabled(Boolean(res.data.data.values.reservation_venue_enabled ?? res.data.data.policy.venue_enabled));
    } catch {
      setSettingsError("Reservation settings could not be loaded.");
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    void loadSettings();
  }, [loadSettings]);

  async function act(reservation: ReservationRecord, kind: "approve" | "confirm" | "complete") {
    setBusyId(reservation.id);
    setError("");
    try {
      const res = await api.post<{ data: ReservationRecord }>(`/admin/reservations/${reservation.id}/${kind}`);
      setRows((current) => current.map((row) => (row.id === reservation.id ? res.data.data : row)));
      setDetailRefresh((current) => current + 1);
      const summary = res.data.data.financial_summary;
      setNotice(`Reservation ${reservation.reference} ${kind === "approve" ? "approved" : kind === "confirm" ? "confirmed" : "completed"}.${
        kind === "complete" && summary?.completed_with_balance ? ` Payment is not complete: ${formatCedis(summary.outstanding)} is still outstanding.` : ""
      }`);
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(message || "That action could not be completed.");
    } finally {
      setBusyId(null);
    }
  }

  async function submitReason() {
    if (!action) return;
    setBusyId(action.reservation.id);
    setError("");
    try {
      const res = await api.post<{ data: ReservationRecord }>(
        `/admin/reservations/${action.reservation.id}/${action.kind}`,
        { reason: reason.trim() || undefined },
      );
      setRows((current) => current.map((row) => (row.id === action.reservation.id ? res.data.data : row)));
      setDetailRefresh((current) => current + 1);
      setNotice(`Reservation ${action.reservation.reference} ${action.kind === "decline" ? "declined" : "cancelled"}.`);
      setAction(null);
      setReason("");
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(message || "That action could not be completed.");
    } finally {
      setBusyId(null);
    }
  }

  async function saveSettings() {
    setSettingsSaving(true);
    setSettingsError("");
    setNotice("");
    try {
      await api.put("/admin/reservations/settings", {
        reservation_venue_capacity: Number(venueCapacity) || 0,
        reservation_venue_description: venueDescription.trim() || null,
        reservation_venue_enabled: venueEnabled,
      });
      // Read back the saved record so the panel shows persisted values only.
      const res = await api.get<{ data: SettingsPayload }>("/admin/reservations/settings");
      setSettings(res.data.data);
      setVenueCapacity(String(res.data.data.values.reservation_venue_capacity ?? 0));
      setVenueDescription(String(res.data.data.values.reservation_venue_description ?? ""));
      setVenueEnabled(Boolean(res.data.data.values.reservation_venue_enabled));
      setNotice("Venue settings saved and reloaded from the server.");
    } catch (err: unknown) {
      const response = (err as { response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } } })?.response;
      const firstFieldError = response?.data?.errors ? Object.values(response.data.errors)[0]?.[0] : undefined;
      setSettingsError(firstFieldError || response?.data?.message || "Venue settings could not be saved.");
    } finally {
      setSettingsSaving(false);
    }
  }

  return (
    <div className="space-y-6">
      <PageHeader
        title="Reservations"
        subtitle="Approve private dining bookings, manage guest arrivals and configure whole-venue hosting."
        actions={
          <button type="button" onClick={() => void load()} className={buttonSecondary}>
            <RefreshCw className="h-4 w-4" /> Refresh
          </button>
        }
      />

      {error && <ErrorBanner message={error} />}
      {notice && (
        <p className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm font-semibold text-emerald-700 dark:text-emerald-300" aria-live="polite">
          {notice}
        </p>
      )}

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatCard label="Reservations" value={stats.total ?? meta?.total ?? rows.length} tone="neutral" />
        <StatCard label="Pending Review" value={stats.pending ?? 0} tone="warning" />
        <StatCard label="Confirmed" value={stats.confirmed ?? 0} tone="success" />
        <StatCard label="Cancelled" value={stats.cancelled ?? 0} tone="danger" />
      </div>

      <Panel>
        <div className="mb-4 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
          <div className="-mx-4 flex gap-2 overflow-x-auto no-scrollbar px-4 pb-1 sm:mx-0 sm:flex-wrap sm:px-0">
            {["all", ...STATUSES].map((value) => (
              <button
                key={value}
                type="button"
                onClick={() => { setStatusFilter(value); setPage(1); }}
                className={`shrink-0 rounded-full border px-3 py-1.5 text-[11px] font-bold uppercase tracking-wider ${
                  statusFilter === value
                    ? "border-[var(--color-accent)] bg-[var(--color-accent)] text-[var(--color-on-accent)]"
                    : "border-[var(--color-border)] text-[var(--color-text-secondary)] hover:border-[var(--color-accent)]"
                }`}
              >
                {value.replace(/_/g, " ")}
              </button>
            ))}
          </div>
          <label className="relative block">
            <span className="sr-only">Search reservations</span>
            <Search size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]" />
            <input
              value={search}
              onChange={(e) => { setSearch(e.target.value); setPage(1); }}
              placeholder="Reference, guest or phone"
              className="min-h-[38px] w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-input-background)] py-1.5 pl-8 pr-3 text-xs font-semibold text-[var(--color-text)] sm:w-56"
            />
          </label>
        </div>

        {loading ? (
          <LoadingState label="Loading reservations…" />
        ) : rows.length === 0 ? (
          <EmptyState message="No reservations match the current view." />
        ) : (
          <>
            <div className="hidden md:block">
              <TableShell>
                <thead>
                  <tr>
                    <Th>Reference</Th>
                    <Th>Guest</Th>
                    <Th>Booking</Th>
                    <Th>Time</Th>
                    <Th>Status</Th>
                    <Th>Actions</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {rows.map((reservation) => (
                    <tr key={reservation.id} data-focus-record={reservation.id} className={`hover:bg-[var(--color-surface-secondary)]/50 ${focusRowClass(focusedId, reservation.id)}`}>
                      <Td className="font-mono text-xs font-bold">{reservation.reference}</Td>
                      <Td>
                        <p className="font-semibold">{reservation.contact.name}</p>
                        <p className="text-xs text-[var(--color-text-secondary)]">{reservation.contact.phone}</p>
                      </Td>
                      <Td className="text-xs">
                        <p className="font-semibold">{reservation.category.name}</p>
                        <p className="text-[var(--color-text-secondary)]">
                          {reservation.party_size} guests · {reservation.resource_mode === "venue"
                            ? "Whole venue"
                            : reservation.resource_mode === "table"
                              ? reservation.tables.map((table) => table.display_name).filter(Boolean).join(", ") || "Tables"
                              : reservation.seating_areas?.map((area) => area.name).filter(Boolean).join(", ") || "Seating area"}
                        </p>
                      </Td>
                      <Td className="text-xs text-[var(--color-text-secondary)]">{new Date(reservation.starts_at).toLocaleString()}</Td>
                      <Td><StatusPill label={reservation.status_label} tone={toneFor(reservation.status)} /><PaymentState reservation={reservation} /></Td>
                      <Td>
                        <div className="flex flex-wrap gap-1.5">
                          <button type="button" onClick={() => setDetailId(reservation.id)} className="inline-flex items-center gap-1 rounded-lg border border-[var(--color-border)] px-2 py-1 text-[11px] font-bold text-[var(--color-text)]">
                            <Eye className="h-3 w-3" /> Details
                          </button>
                          {reservation.status === "pending" && (
                            <>
                              <button type="button" disabled={busyId === reservation.id} onClick={() => void act(reservation, "approve")} className="rounded-lg border border-emerald-500/40 px-2 py-1 text-[11px] font-bold text-emerald-700 dark:text-emerald-300">Approve</button>
                              <button type="button" disabled={busyId === reservation.id} onClick={() => setAction({ reservation, kind: "decline" })} className="rounded-lg border border-rose-500/40 px-2 py-1 text-[11px] font-bold text-rose-700 dark:text-rose-300">Decline</button>
                            </>
                          )}
                          {reservation.status === "awaiting_payment" && (
                            <button type="button" disabled={busyId === reservation.id} onClick={() => void act(reservation, "confirm")} className="rounded-lg border border-emerald-500/40 px-2 py-1 text-[11px] font-bold text-emerald-700 dark:text-emerald-300">Confirm</button>
                          )}
                          {reservation.status === "confirmed" && (
                            <button type="button" disabled={busyId === reservation.id} onClick={() => void act(reservation, "complete")} className="rounded-lg border border-[var(--color-border)] px-2 py-1 text-[11px] font-bold">Complete</button>
                          )}
                          {["pending", "awaiting_payment", "confirmed"].includes(reservation.status) && (
                            <button type="button" disabled={busyId === reservation.id} onClick={() => setAction({ reservation, kind: "cancel" })} className="rounded-lg border border-[var(--color-border)] px-2 py-1 text-[11px] font-bold text-[var(--color-text-secondary)]">Cancel</button>
                          )}
                        </div>
                      </Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            </div>

            <div className="space-y-3 md:hidden">
              {rows.map((reservation) => (
                <div key={reservation.id} data-focus-record={reservation.id} className={`rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 p-4 space-y-2.5 ${focusRowClass(focusedId, reservation.id)}`}>
                  <div className="flex items-start justify-between gap-2">
                    <div>
                      <p className="font-mono text-xs font-bold">{reservation.reference}</p>
                      <p className="mt-1 text-sm font-bold">{reservation.contact.name}</p>
                      <p className="text-xs text-[var(--color-text-secondary)]">{reservation.party_size} guests · {new Date(reservation.starts_at).toLocaleString()}</p>
                    </div>
                    <StatusPill label={reservation.status_label} tone={toneFor(reservation.status)} />
                  </div>
                  <PaymentState reservation={reservation} />
                  <div className="flex flex-wrap gap-1.5">
                    <button type="button" onClick={() => setDetailId(reservation.id)} className="inline-flex items-center gap-1 rounded-lg border border-[var(--color-border)] px-2.5 py-1.5 text-[11px] font-bold text-[var(--color-text)]">
                      <Eye className="h-3 w-3" /> Details
                    </button>
                    {reservation.status === "pending" && (
                      <>
                        <button type="button" onClick={() => void act(reservation, "approve")} className="rounded-lg border border-emerald-500/40 px-2.5 py-1.5 text-[11px] font-bold text-emerald-700 dark:text-emerald-300">Approve</button>
                        <button type="button" onClick={() => setAction({ reservation, kind: "decline" })} className="rounded-lg border border-rose-500/40 px-2.5 py-1.5 text-[11px] font-bold text-rose-700 dark:text-rose-300">Decline</button>
                      </>
                    )}
                    {reservation.status === "awaiting_payment" && (
                      <button type="button" onClick={() => void act(reservation, "confirm")} className="rounded-lg border border-emerald-500/40 px-2.5 py-1.5 text-[11px] font-bold text-emerald-700 dark:text-emerald-300">Confirm</button>
                    )}
                    {reservation.status === "confirmed" && (
                      <button type="button" onClick={() => void act(reservation, "complete")} className="rounded-lg border border-[var(--color-border)] px-2.5 py-1.5 text-[11px] font-bold">Complete</button>
                    )}
                    {["pending", "awaiting_payment", "confirmed"].includes(reservation.status) && (
                      <button type="button" onClick={() => setAction({ reservation, kind: "cancel" })} className="rounded-lg border border-[var(--color-border)] px-2.5 py-1.5 text-[11px] font-bold text-[var(--color-text-secondary)]">Cancel</button>
                    )}
                  </div>
                </div>
              ))}
            </div>

            {meta && meta.last_page > 1 && (
              <div className="mt-4 flex items-center justify-between gap-3 text-xs">
                <span className="text-[var(--color-text-secondary)]">Page {meta.current_page} of {meta.last_page} · {meta.total} reservations</span>
                <div className="flex gap-2">
                  <button type="button" className={buttonSecondary} disabled={meta.current_page <= 1} onClick={() => setPage((current) => Math.max(1, current - 1))}>Previous</button>
                  <button type="button" className={buttonSecondary} disabled={meta.current_page >= meta.last_page} onClick={() => setPage((current) => current + 1)}>Next</button>
                </div>
              </div>
            )}
          </>
        )}
      </Panel>

      <Panel>
        <div className="mb-4">
          <h2 className="font-display text-base font-extrabold text-[var(--color-text)]">Whole-Venue Booking Configuration</h2>
          <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
            These values drive the public whole-venue tab and are enforced by the reservation service.
          </p>
        </div>
        {settingsError && <ErrorBanner message={settingsError} />}
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
            Maximum Venue Capacity
            <input className={`${inputClass} mt-1.5`} type="number" min={0} value={venueCapacity} onChange={(e) => setVenueCapacity(e.target.value)} />
          </label>
          <div className="flex items-end pb-1">
            <label className="flex items-center gap-2 text-sm font-semibold text-[var(--color-text)]">
              <input type="checkbox" checked={venueEnabled} onChange={(e) => setVenueEnabled(e.target.checked)} />
              Accept whole-venue requests online
            </label>
          </div>
        </div>
        <label className="mt-4 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
          Venue Description
          <textarea className={`${inputClass} mt-1.5`} rows={3} value={venueDescription} onChange={(e) => setVenueDescription(e.target.value)} />
        </label>
        {settings?.policy.opening_hours && (
          <p className="mt-2 text-[11px] text-[var(--color-text-secondary)]">
            Available periods are derived from the configured operating hours {settings.policy.opening_hours.open}–{settings.policy.opening_hours.close}.
          </p>
        )}
        <div className="mt-4 flex items-center gap-2">
          <button type="button" className={buttonPrimary} onClick={() => void saveSettings()} disabled={settingsSaving}>
            <Save size={14} /> {settingsSaving ? "Saving…" : "Save Venue Settings"}
          </button>
          {settingsSaving && <span className="text-xs text-[var(--color-text-secondary)]">Saving and reloading…</span>}
        </div>
      </Panel>

      {action && (
        <Modal
          title={action.kind === "decline" ? `Decline ${action.reservation.reference}` : `Cancel ${action.reservation.reference}`}
          onClose={() => { setAction(null); setReason(""); }}
          footer={
            <div className="flex justify-end gap-2">
              <button type="button" className={buttonSecondary} onClick={() => { setAction(null); setReason(""); }}>
                <X size={14} /> Keep Booking
              </button>
              <button type="button" className={buttonPrimary} onClick={() => void submitReason()} disabled={busyId === action.reservation.id}>
                <Check size={14} /> Confirm {action.kind === "decline" ? "Decline" : "Cancellation"}
              </button>
            </div>
          }
        >
          <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
            Reason (shown to the customer)
            <textarea className={`${inputClass} mt-1.5`} rows={3} value={reason} onChange={(e) => setReason(e.target.value)} />
          </label>
        </Modal>
      )}

      {detailId !== null && (
        <ReservationDetailModal
          reservationId={detailId}
          refreshSignal={detailRefresh}
          onClose={() => setDetailId(null)}
        />
      )}
    </div>
  );
}
