import { useCallback, useEffect, useState } from "react";
import { CalendarClock, Loader2, Plus, RefreshCw, Search, Users } from "lucide-react";
import api from "@/lib/api";
import { apiErrorMessage } from "@/lib/apiErrorMessage";
import { useAuth } from "@/app/providers/useAuth";
import { useToast } from "@/components/ui/useToast";
import ReservationDetailPanel, { type ReservationAction } from "@/components/admin/ReservationDetailPanel";
import ReservationFormDialog, { type ReservationFormMode } from "@/components/admin/ReservationFormDialog";
import { hasAnyPermission } from "@/lib/permissionAccess";
import {
  formatReservationWindow,
  reservationStatusColor,
  reservationStatusLabel,
} from "@/lib/reservationStatus";
import type {
  ApiResponse,
  PaginatedResponse,
  PaginationMeta,
  ReservationDetail,
  ReservationStatus,
  ReservationSummary,
} from "@/types/api";

const STATUS_OPTIONS: { value: "" | ReservationStatus; label: string }[] = [
  { value: "", label: "All statuses" },
  { value: "requested", label: "Requested" },
  { value: "under_review", label: "Under review" },
  { value: "confirmed", label: "Confirmed" },
  { value: "completed", label: "Completed" },
  { value: "cancelled", label: "Cancelled" },
  { value: "no_show", label: "No-show" },
];

const ACTION_LABELS: Record<ReservationAction, string> = {
  review: "Reservation moved into review.",
  confirm: "Reservation confirmed.",
  cancel: "Reservation cancelled.",
  complete: "Reservation completed.",
  no_show: "Reservation marked as a no-show.",
};

const inputClass =
  "w-full px-3 py-2.5 rounded-xl border border-[var(--color-border)] bg-[var(--color-input-background)] text-sm text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/40";

/**
 * Stage 5.4 — staff reservation register.
 *
 * Listing, filtering, creation, confirmation, editing, rescheduling,
 * cancellation and the terminal transitions. Every mutation is re-validated by
 * the backend; a table that was taken meanwhile comes back as a 409 conflict.
 */
export default function AdminReservationsPage() {
  const { user } = useAuth();
  const { success, error: toastError } = useToast();

  const canCreate = hasAnyPermission(user?.permissions, ["reservations.create"], user?.roles);

  const [rows, setRows] = useState<ReservationSummary[]>([]);
  const [meta, setMeta] = useState<PaginationMeta>({ current_page: 1, last_page: 1, per_page: 15, total: 0 });
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState<"" | ReservationStatus>("");
  const [dateFrom, setDateFrom] = useState("");
  const [dateTo, setDateTo] = useState("");
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");

  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const [detail, setDetail] = useState<ReservationDetail | null>(null);
  const [detailLoading, setDetailLoading] = useState(false);
  const [busy, setBusy] = useState(false);
  const [conflict, setConflict] = useState<string | null>(null);

  const [dialog, setDialog] = useState<{ mode: ReservationFormMode; reservation: ReservationDetail | null } | null>(
    null,
  );

  useEffect(() => {
    const timer = setTimeout(() => {
      setSearch(searchInput.trim());
      setPage(1);
    }, 300);

    return () => clearTimeout(timer);
  }, [searchInput]);

  const load = useCallback(async () => {
    setLoading(true);
    setError("");

    try {
      const response = await api.get<PaginatedResponse<ReservationSummary>>("/admin/reservations", {
        params: {
          page,
          per_page: 15,
          ...(status ? { status } : {}),
          ...(dateFrom ? { date_from: dateFrom } : {}),
          ...(dateTo ? { date_to: dateTo } : {}),
          ...(search ? { search } : {}),
        },
      });

      setRows(response.data.data);
      setMeta(response.data.meta);
    } catch (cause: unknown) {
      const failure = cause as { response?: { status?: number } };
      setRows([]);
      setError(
        failure.response?.status === 403
          ? "You do not have permission to view reservations."
          : apiErrorMessage(cause, "Reservations could not be loaded."),
      );
    } finally {
      setLoading(false);
    }
  }, [page, status, dateFrom, dateTo, search]);

  useEffect(() => {
    void load();
  }, [load]);

  const openDetail = useCallback(async (id: number) => {
    setDetailLoading(true);
    setConflict(null);

    try {
      const response = await api.get<ApiResponse<ReservationDetail>>(`/admin/reservations/${id}`);
      setDetail(response.data.data);
    } catch (cause: unknown) {
      toastError(apiErrorMessage(cause, "The reservation could not be opened."));
    } finally {
      setDetailLoading(false);
    }
  }, [toastError]);

  const refreshDetail = useCallback(async (id: number) => {
    try {
      const response = await api.get<ApiResponse<ReservationDetail>>(`/admin/reservations/${id}`);
      setDetail(response.data.data);
    } catch {
      setDetail(null);
    }
  }, []);

  const perform = async (action: ReservationAction, reason?: string) => {
    if (!detail) return;

    setBusy(true);
    setConflict(null);

    try {
      const path = action === "no_show" ? "no-show" : action;
      await api.post(`/admin/reservations/${detail.id}/${path}`, reason ? { reason } : {});
      success(ACTION_LABELS[action]);
      await Promise.all([refreshDetail(detail.id), load()]);
    } catch (cause: unknown) {
      const statusCode = (cause as { response?: { status?: number } }).response?.status;
      const message = apiErrorMessage(cause, "The reservation could not be updated.");

      if (statusCode === 409) {
        setConflict(message);
        toastError("A table is no longer available for this booking.");
      } else {
        toastError(message);
      }
    } finally {
      setBusy(false);
    }
  };

  const onSaved = async (message: string) => {
    setDialog(null);
    success(message);
    await load();
    if (detail) await refreshDetail(detail.id);
  };

  const resetFilters = () => {
    setStatus("");
    setDateFrom("");
    setDateTo("");
    setSearchInput("");
    setPage(1);
  };

  return (
    <div className="space-y-5">
      <header className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-[var(--color-text)]">Reservations</h1>
          <p className="text-sm text-[var(--color-text-secondary)]">
            Create, confirm, reschedule and close table reservations. Table availability is re-checked on the server
            for every change.
          </p>
        </div>

        <div className="flex items-center gap-2">
          <button
            type="button"
            onClick={() => void load()}
            className="flex items-center gap-2 rounded-xl border border-[var(--color-border)] px-3 py-2.5 text-sm font-bold text-[var(--color-text)] hover:bg-[var(--color-surface-secondary)]"
          >
            <RefreshCw className={`w-4 h-4 ${loading ? "animate-spin" : ""}`} /> Refresh
          </button>
          {canCreate && (
            <button
              type="button"
              onClick={() => setDialog({ mode: "create", reservation: null })}
              className="flex items-center gap-2 rounded-xl px-4 py-2.5 text-sm font-bold text-white transition hover:opacity-90"
              style={{ background: "var(--color-accent)" }}
            >
              <Plus className="w-4 h-4" /> New reservation
            </button>
          )}
        </div>
      </header>

      <section className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4">
        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
          <label className="flex flex-col gap-1 xl:col-span-2">
            <span className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Search</span>
            <span className="flex items-center gap-2 rounded-xl border border-[var(--color-border)] bg-[var(--color-input-background)] px-3">
              <Search className="w-4 h-4 text-[var(--color-text-secondary)]" />
              <input
                value={searchInput}
                onChange={(event) => setSearchInput(event.target.value)}
                placeholder="Reference, customer name or phone"
                aria-label="Search reservations"
                className="w-full bg-transparent py-2.5 text-sm text-[var(--color-text)] focus:outline-none"
              />
            </span>
          </label>

          <label className="flex flex-col gap-1">
            <span className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Status</span>
            <select
              value={status}
              onChange={(event) => {
                setStatus(event.target.value as "" | ReservationStatus);
                setPage(1);
              }}
              className={inputClass}
            >
              {STATUS_OPTIONS.map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </select>
          </label>

          <label className="flex flex-col gap-1">
            <span className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">From</span>
            <input
              type="date"
              value={dateFrom}
              onChange={(event) => {
                setDateFrom(event.target.value);
                setPage(1);
              }}
              className={inputClass}
            />
          </label>

          <label className="flex flex-col gap-1">
            <span className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">To</span>
            <input
              type="date"
              value={dateTo}
              onChange={(event) => {
                setDateTo(event.target.value);
                setPage(1);
              }}
              className={inputClass}
            />
          </label>
        </div>

        {(status || dateFrom || dateTo || search) && (
          <button
            type="button"
            onClick={resetFilters}
            className="mt-3 text-xs font-bold text-[var(--color-accent)]"
          >
            Clear filters
          </button>
        )}
      </section>

      <section className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)]">
        {loading ? (
          <div className="flex items-center justify-center gap-2 py-16 text-sm text-[var(--color-text-secondary)]">
            <Loader2 className="w-4 h-4 animate-spin" /> Loading reservations…
          </div>
        ) : error ? (
          <div className="py-16 text-center">
            <p className="text-sm font-bold text-[var(--color-danger)]">{error}</p>
            <button
              type="button"
              onClick={() => void load()}
              className="mt-2 text-xs font-bold text-[var(--color-accent)]"
            >
              Try again
            </button>
          </div>
        ) : rows.length === 0 ? (
          <div className="py-16 text-center">
            <CalendarClock className="mx-auto w-8 h-8 text-[var(--color-text-secondary)]" />
            <p className="mt-2 text-sm font-bold text-[var(--color-text)]">No reservations match this view</p>
            <p className="text-sm text-[var(--color-text-secondary)]">
              Adjust the filters{canCreate ? " or create a new reservation" : ""}.
            </p>
          </div>
        ) : (
          <>
            {/* Desktop register */}
            <div className="hidden md:block overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b border-[var(--color-border)] text-left text-xs uppercase tracking-wide text-[var(--color-text-secondary)]">
                    <th className="px-4 py-3 font-bold">Reference</th>
                    <th className="px-4 py-3 font-bold">Customer</th>
                    <th className="px-4 py-3 font-bold">Venue</th>
                    <th className="px-4 py-3 font-bold">When</th>
                    <th className="px-4 py-3 font-bold">Guests</th>
                    <th className="px-4 py-3 font-bold">Tables</th>
                    <th className="px-4 py-3 font-bold">Status</th>
                  </tr>
                </thead>
                <tbody>
                  {rows.map((row) => (
                    <tr
                      key={row.id}
                      onClick={() => void openDetail(row.id)}
                      className="cursor-pointer border-b border-[var(--color-border)] last:border-b-0 hover:bg-[var(--color-surface-secondary)]"
                    >
                      <td className="px-4 py-3 font-bold text-[var(--color-text)]">{row.reference}</td>
                      <td className="px-4 py-3 text-[var(--color-text)]">
                        {row.customer?.name ?? "—"}
                        <span className="block text-xs text-[var(--color-text-secondary)]">
                          {row.customer?.phone ?? ""}
                        </span>
                      </td>
                      <td className="px-4 py-3 text-[var(--color-text-secondary)]">{row.venue?.name ?? "—"}</td>
                      <td className="px-4 py-3 text-[var(--color-text-secondary)]">
                        {formatReservationWindow(row.reservation_date, row.start_time, row.end_time)}
                      </td>
                      <td className="px-4 py-3 text-[var(--color-text)]">{row.guest_count}</td>
                      <td className="px-4 py-3 text-[var(--color-text-secondary)]">
                        {row.tables.length > 0
                          ? row.tables.map((table) => table.table_number).join(", ")
                          : "—"}
                      </td>
                      <td className="px-4 py-3">
                        <span
                          className="inline-flex rounded-full border px-2.5 py-1 text-xs font-bold"
                          style={{
                            borderColor: reservationStatusColor(row.status),
                            color: reservationStatusColor(row.status),
                          }}
                        >
                          {reservationStatusLabel(row.status)}
                        </span>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            {/* Mobile register */}
            <ul className="md:hidden divide-y divide-[var(--color-border)]">
              {rows.map((row) => (
                <li key={row.id}>
                  <button
                    type="button"
                    onClick={() => void openDetail(row.id)}
                    className="w-full px-4 py-3 text-left hover:bg-[var(--color-surface-secondary)]"
                  >
                    <div className="flex items-start justify-between gap-2">
                      <div>
                        <p className="font-bold text-[var(--color-text)]">{row.reference}</p>
                        <p className="text-sm text-[var(--color-text)]">{row.customer?.name ?? "—"}</p>
                      </div>
                      <span
                        className="inline-flex shrink-0 rounded-full border px-2.5 py-1 text-xs font-bold"
                        style={{
                          borderColor: reservationStatusColor(row.status),
                          color: reservationStatusColor(row.status),
                        }}
                      >
                        {reservationStatusLabel(row.status)}
                      </span>
                    </div>
                    <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                      {formatReservationWindow(row.reservation_date, row.start_time, row.end_time)}
                    </p>
                    <p className="mt-0.5 flex items-center gap-1 text-xs text-[var(--color-text-secondary)]">
                      <Users className="w-3.5 h-3.5" /> {row.guest_count} guests
                      {row.tables.length > 0
                        ? ` · ${row.tables.map((table) => table.table_number).join(", ")}`
                        : ""}
                    </p>
                  </button>
                </li>
              ))}
            </ul>

            <div className="flex flex-wrap items-center justify-between gap-2 border-t border-[var(--color-border)] px-4 py-3">
              <p className="text-xs text-[var(--color-text-secondary)]">
                Page {meta.current_page} of {meta.last_page} · {meta.total} reservation
                {meta.total === 1 ? "" : "s"}
              </p>
              <div className="flex gap-2">
                <button
                  type="button"
                  disabled={meta.current_page <= 1}
                  onClick={() => setPage((current) => Math.max(1, current - 1))}
                  className="rounded-xl border border-[var(--color-border)] px-3 py-1.5 text-xs font-bold text-[var(--color-text)] disabled:opacity-50"
                >
                  Previous
                </button>
                <button
                  type="button"
                  disabled={meta.current_page >= meta.last_page}
                  onClick={() => setPage((current) => current + 1)}
                  className="rounded-xl border border-[var(--color-border)] px-3 py-1.5 text-xs font-bold text-[var(--color-text)] disabled:opacity-50"
                >
                  Next
                </button>
              </div>
            </div>
          </>
        )}
      </section>

      {detailLoading && (
        <div className="fixed inset-0 z-[85] grid place-items-center bg-slate-950/40">
          <Loader2 className="w-6 h-6 animate-spin text-white" />
        </div>
      )}

      {detail && (
        <ReservationDetailPanel
          reservation={detail}
          busy={busy}
          conflict={conflict}
          onClose={() => setDetail(null)}
          onAction={(action, reason) => void perform(action, reason)}
          onEdit={() => setDialog({ mode: "edit", reservation: detail })}
          onReschedule={() => setDialog({ mode: "reschedule", reservation: detail })}
          onDismissConflict={() => setConflict(null)}
        />
      )}

      {dialog && (
        <ReservationFormDialog
          mode={dialog.mode}
          reservation={dialog.reservation}
          onClose={() => setDialog(null)}
          onSaved={(message) => void onSaved(message)}
        />
      )}
    </div>
  );
}
