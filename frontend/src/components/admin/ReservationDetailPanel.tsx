import { useMemo } from "react";
import {
  AlertTriangle,
  Ban,
  CalendarClock,
  CheckCircle2,
  ClipboardList,
  Pencil,
  ShieldCheck,
  UserX,
  X,
} from "lucide-react";
import { useConfirm, usePrompt } from "@/components/ui/ConfirmDialog";
import ReservationDepositPanel from "@/components/admin/ReservationDepositPanel";
import {
  formatReservationWindow,
  formatTimestamp,
  reservationStatusColor,
  reservationStatusLabel,
} from "@/lib/reservationStatus";
import type { ReservationDetail, ReservationStatus } from "@/types/api";

export type ReservationAction = "review" | "confirm" | "cancel" | "complete" | "no_show";

interface ReservationDetailPanelProps {
  reservation: ReservationDetail;
  busy: boolean;
  conflict: string | null;
  onClose: () => void;
  onAction: (action: ReservationAction, reason?: string) => void;
  onEdit: () => void;
  onReschedule: () => void;
  onDismissConflict: () => void;
}

/**
 * Stage 5.4 — reservation detail with the lifecycle actions the reservation's
 * own transition list permits. Consequential actions always go through the
 * shared confirmation dialog; cancellation records a reason.
 */
export default function ReservationDetailPanel({
  reservation,
  busy,
  conflict,
  onClose,
  onAction,
  onEdit,
  onReschedule,
  onDismissConflict,
}: ReservationDetailPanelProps) {
  const confirm = useConfirm();
  const prompt = usePrompt();

  const allowed = useMemo<ReservationStatus[]>(() => reservation.allowed_transitions ?? [], [reservation]);
  const can = (status: ReservationStatus) => allowed.includes(status);

  const runConfirm = async (action: ReservationAction, title: string, message: string, confirmLabel: string) => {
    if (await confirm({ title, message, confirmLabel })) {
      onAction(action);
    }
  };

  const cancel = async () => {
    const reason = await prompt({
      title: "Cancel reservation",
      message: "Cancelling releases the tables this booking holds. No refund or credit is issued.",
      label: "Cancellation reason",
      placeholder: "Guest called to cancel",
      confirmLabel: "Cancel reservation",
      tone: "danger",
    });

    if (reason !== null) {
      onAction("cancel", reason);
    }
  };

  const activeTables = reservation.tables;
  const releasedAllocations = reservation.allocations.filter((allocation) => allocation.released_at !== null);

  return (
    <div className="fixed inset-0 z-[80] flex justify-end" role="presentation">
      <div
        className="absolute inset-0 bg-slate-950/50 backdrop-blur-sm"
        onMouseDown={onClose}
        role="presentation"
      />

      <section
        role="dialog"
        aria-modal="true"
        aria-labelledby="reservation-detail-title"
        className="relative flex h-full w-full flex-col overflow-hidden border-l border-[var(--color-border)] bg-[var(--color-surface)] shadow-2xl sm:max-w-md"
      >
        <header className="flex items-start justify-between gap-3 border-b border-[var(--color-border)] p-4">
          <div>
            <p className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Reservation</p>
            <h2 id="reservation-detail-title" className="text-lg font-bold text-[var(--color-text)]">
              {reservation.reference}
            </h2>
            <span
              className="mt-2 inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-bold"
              style={{
                borderColor: reservationStatusColor(reservation.status),
                color: reservationStatusColor(reservation.status),
              }}
            >
              {reservationStatusLabel(reservation.status)}
            </span>
          </div>
          <button
            type="button"
            onClick={onClose}
            aria-label="Close reservation details"
            className="rounded-xl p-2 text-[var(--color-text-secondary)] hover:bg-[var(--color-surface-secondary)]"
          >
            <X size={18} />
          </button>
        </header>

        <div className="flex-1 space-y-4 overflow-y-auto p-4">
          {conflict && (
            <div className="rounded-xl border border-[var(--color-danger)]/40 bg-[var(--color-danger)]/10 p-3">
              <p className="flex items-center gap-2 text-sm font-bold text-[var(--color-danger)]">
                <AlertTriangle className="w-4 h-4" /> Table no longer available
              </p>
              <p className="mt-1 text-sm text-[var(--color-text-secondary)]">{conflict}</p>
              <button
                type="button"
                onClick={onDismissConflict}
                className="mt-2 text-xs font-bold text-[var(--color-accent)]"
              >
                Dismiss
              </button>
            </div>
          )}

          <div className="rounded-xl border border-[var(--color-border)] p-3">
            <p className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Booking</p>
            <p className="mt-1 font-bold text-[var(--color-text)]">
              {formatReservationWindow(reservation.reservation_date, reservation.start_time, reservation.end_time)}
            </p>
            <p className="text-sm text-[var(--color-text-secondary)]">
              {reservation.venue?.name ?? "No venue"} · {reservation.guest_count} guest
              {reservation.guest_count === 1 ? "" : "s"}
            </p>
            <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
              {reservation.category === "multiple_tables" ? "Multiple tables" : "Single table"}
              {activeTables.length > 0 ? ` · ${activeTables.map((t) => `Table ${t.table_number}`).join(", ")}` : ""}
            </p>
          </div>

          <ReservationDepositPanel reservationId={reservation.id} />

          <div className="rounded-xl border border-[var(--color-border)] p-3">
            <p className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Customer</p>
            <p className="mt-1 font-bold text-[var(--color-text)]">{reservation.customer?.name ?? "—"}</p>
            <p className="text-sm text-[var(--color-text-secondary)]">
              {reservation.customer?.phone ?? "No phone"}
              {reservation.customer?.email ? ` · ${reservation.customer.email}` : ""}
            </p>
            {reservation.organisation && (
              <p className="text-sm text-[var(--color-text-secondary)]">{reservation.organisation.name}</p>
            )}
          </div>

          {(reservation.special_instructions || reservation.internal_notes) && (
            <div className="rounded-xl border border-[var(--color-border)] p-3 space-y-2">
              {reservation.special_instructions && (
                <div>
                  <p className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">
                    Guest instructions
                  </p>
                  <p className="text-sm text-[var(--color-text)]">{reservation.special_instructions}</p>
                </div>
              )}
              {reservation.internal_notes && (
                <div>
                  <p className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">
                    Internal notes
                  </p>
                  <p className="text-sm text-[var(--color-text)]">{reservation.internal_notes}</p>
                </div>
              )}
            </div>
          )}

          <div className="rounded-xl border border-[var(--color-border)] p-3">
            <p className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">
              Table allocation
            </p>
            {reservation.allocations.length === 0 ? (
              <p className="mt-1 text-sm text-[var(--color-text-secondary)]">No allocation recorded.</p>
            ) : (
              <ul className="mt-2 space-y-1.5">
                {reservation.allocations.map((allocation) => (
                  <li key={allocation.id} className="flex items-center justify-between gap-2 text-sm">
                    <span className="font-semibold text-[var(--color-text)]">
                      Table {allocation.table_number ?? allocation.table_id}
                      {allocation.capacity ? (
                        <span className="ml-1 text-xs font-normal text-[var(--color-text-secondary)]">
                          seats {allocation.capacity}
                        </span>
                      ) : null}
                    </span>
                    <span
                      className="text-xs font-bold"
                      style={{
                        color: allocation.released_at ? "var(--color-text-secondary)" : "var(--color-success)",
                      }}
                    >
                      {allocation.released_at ? "Released" : "Held"}
                    </span>
                  </li>
                ))}
              </ul>
            )}
            {releasedAllocations.length > 0 && (
              <p className="mt-2 text-xs text-[var(--color-text-secondary)]">
                Released allocations are kept for the reservation's history.
              </p>
            )}
          </div>

          <div className="rounded-xl border border-[var(--color-border)] p-3">
            <p className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">History</p>
            <ol className="mt-2 space-y-2">
              {reservation.status_history.map((entry) => (
                <li key={entry.id} className="border-l-2 pl-3" style={{ borderColor: "var(--color-border)" }}>
                  <p className="text-sm font-semibold text-[var(--color-text)]">
                    {entry.action ? entry.action.replace(/_/g, " ") : entry.new_status}
                    {entry.previous_status && entry.previous_status !== entry.new_status
                      ? ` · ${entry.previous_status} → ${entry.new_status}`
                      : ""}
                  </p>
                  <p className="text-xs text-[var(--color-text-secondary)]">
                    {entry.changed_by?.name ?? "System"} · {formatTimestamp(entry.created_at)}
                  </p>
                  {entry.reason && <p className="text-xs italic text-[var(--color-text-secondary)]">“{entry.reason}”</p>}
                </li>
              ))}
            </ol>
          </div>
        </div>

        <footer className="space-y-2 border-t border-[var(--color-border)] p-4">
          <div className="flex flex-wrap gap-2">
            {can("under_review") && (
              <button
                type="button"
                disabled={busy}
                onClick={() =>
                  void runConfirm(
                    "review",
                    "Move into review",
                    "Mark this request as under review so the team can evaluate it?",
                    "Move into review",
                  )
                }
                className="flex items-center gap-1.5 rounded-xl border border-[var(--color-border)] px-3 py-2 text-xs font-bold text-[var(--color-text)] hover:bg-[var(--color-surface-secondary)] disabled:opacity-60"
              >
                <ClipboardList className="w-3.5 h-3.5" /> Review
              </button>
            )}

            {can("confirmed") && (
              <button
                type="button"
                disabled={busy}
                onClick={() =>
                  void runConfirm(
                    "confirm",
                    "Confirm reservation",
                    "Confirm this booking? The held tables are re-checked on the server before the status changes.",
                    "Confirm reservation",
                  )
                }
                className="flex items-center gap-1.5 rounded-xl px-3 py-2 text-xs font-bold text-white hover:opacity-90 disabled:opacity-60"
                style={{ background: "var(--color-success)" }}
              >
                <ShieldCheck className="w-3.5 h-3.5" /> Confirm
              </button>
            )}

            {!reservation.is_terminal && (
              <button
                type="button"
                disabled={busy}
                onClick={onEdit}
                className="flex items-center gap-1.5 rounded-xl border border-[var(--color-border)] px-3 py-2 text-xs font-bold text-[var(--color-text)] hover:bg-[var(--color-surface-secondary)] disabled:opacity-60"
              >
                <Pencil className="w-3.5 h-3.5" /> Edit
              </button>
            )}

            {!reservation.is_terminal && (
              <button
                type="button"
                disabled={busy}
                onClick={onReschedule}
                className="flex items-center gap-1.5 rounded-xl border border-[var(--color-border)] px-3 py-2 text-xs font-bold text-[var(--color-text)] hover:bg-[var(--color-surface-secondary)] disabled:opacity-60"
              >
                <CalendarClock className="w-3.5 h-3.5" /> Reschedule
              </button>
            )}

            {can("completed") && (
              <button
                type="button"
                disabled={busy}
                onClick={() =>
                  void runConfirm(
                    "complete",
                    "Complete reservation",
                    "Mark this reservation as completed? Its tables are released.",
                    "Mark completed",
                  )
                }
                className="flex items-center gap-1.5 rounded-xl border border-[var(--color-border)] px-3 py-2 text-xs font-bold text-[var(--color-text)] hover:bg-[var(--color-surface-secondary)] disabled:opacity-60"
              >
                <CheckCircle2 className="w-3.5 h-3.5" /> Complete
              </button>
            )}

            {can("no_show") && (
              <button
                type="button"
                disabled={busy}
                onClick={() =>
                  void runConfirm(
                    "no_show",
                    "Mark as no-show",
                    "Record that the guests did not arrive? This is a terminal status and releases the tables.",
                    "Mark no-show",
                  )
                }
                className="flex items-center gap-1.5 rounded-xl border border-[var(--color-border)] px-3 py-2 text-xs font-bold text-[var(--color-text)] hover:bg-[var(--color-surface-secondary)] disabled:opacity-60"
              >
                <UserX className="w-3.5 h-3.5" /> No-show
              </button>
            )}

            {can("cancelled") && (
              <button
                type="button"
                disabled={busy}
                onClick={() => void cancel()}
                className="flex items-center gap-1.5 rounded-xl px-3 py-2 text-xs font-bold text-white hover:opacity-90 disabled:opacity-60"
                style={{ background: "var(--color-danger)" }}
              >
                <Ban className="w-3.5 h-3.5" /> Cancel
              </button>
            )}
          </div>

          {reservation.is_terminal && (
            <p className="text-xs text-[var(--color-text-secondary)]">
              This reservation is {reservationStatusLabel(reservation.status).toLowerCase()} and cannot change again.
            </p>
          )}
        </footer>
      </section>
    </div>
  );
}
