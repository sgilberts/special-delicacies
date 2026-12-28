import { useCallback, useEffect, useRef, useState, type ReactNode } from "react";
import { RefreshCw, X } from "lucide-react";
import api from "@/lib/api";
import type { ReservationRecord } from "@/types/reservations";
import {
  ErrorBanner, LoadingState, Modal, StatusPill, buttonSecondary,
} from "@/components/inventory/InventoryUi";
import {
  actorLabel, depositChangeSummary, eventTypeLabel, financialsVisible, formatDate, formatDuration, formatTimestamp,
  hasLifecycleHistory, paymentStatusLabel, paymentStatusTone, reservationStatusText, resourceLabel, statusChangeText,
} from "@/lib/reservationDetail";
import { sectionFailureState, type SectionLoadState } from "@/lib/sectionLoad";
import ServiceFinancialCard from "@/components/services/ServiceFinancialCard";
import ReservationInvoicePanel from "./ReservationInvoicePanel";

interface ReservationDetailModalProps {
  reservationId: number;
  /** Incremented by the list page after a status action so open details re-read. */
  refreshSignal?: number;
  onClose: () => void;
}

function toneFor(status: string) {
  if (status === "confirmed" || status === "completed") return "success" as const;
  if (["cancelled", "declined", "expired"].includes(status)) return "danger" as const;
  return "warning" as const;
}

function Section({ title, children }: { title: string; children: ReactNode }) {
  return (
    <section className="space-y-2">
      <h3 className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">{title}</h3>
      {children}
    </section>
  );
}

function Detail({ label, value }: { label: string; value: ReactNode }) {
  return (
    <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3">
      <dt className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">{label}</dt>
      <dd className="mt-0.5 break-words text-sm font-semibold text-[var(--color-text)]">{value}</dd>
    </div>
  );
}

function EmptyNote({ children }: { children: ReactNode }) {
  return (
    <p className="rounded-xl border border-dashed border-[var(--color-border)] p-3 text-sm text-[var(--color-text-secondary)]">
      {children}
    </p>
  );
}

/**
 * Phase 15 follow-up — the staff reservation detail surface. It reads the
 * authorized `GET /admin/reservations/{id}` payload and renders only what the
 * API actually returned: status events, deposit changes and payment records.
 */
export default function ReservationDetailModal({ reservationId, refreshSignal = 0, onClose }: ReservationDetailModalProps) {
  const [record, setRecord] = useState<ReservationRecord | null>(null);
  const [state, setState] = useState<SectionLoadState>("loading");
  const [refreshing, setRefreshing] = useState(false);
  const [refreshError, setRefreshError] = useState("");
  const lastSignal = useRef(refreshSignal);

  const load = useCallback(async (quiet = false) => {
    if (quiet) {
      setRefreshing(true);
      setRefreshError("");
    } else {
      setState("loading");
    }
    try {
      const response = await api.get<{ data: ReservationRecord }>(`/admin/reservations/${reservationId}`);
      setRecord(response.data.data);
      setState("ready");
    } catch (cause) {
      if (quiet) {
        setRefreshError("The latest reservation details could not be loaded.");
      } else {
        setRecord(null);
        setState(sectionFailureState(cause));
      }
    } finally {
      setRefreshing(false);
    }
  }, [reservationId]);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    if (refreshSignal === lastSignal.current) return;
    lastSignal.current = refreshSignal;
    void load(true);
  }, [refreshSignal, load]);

  const financials = record && financialsVisible(record) ? record.financials : null;
  const currency = financials?.currency ?? "GHS";

  return (
    <Modal
      title={record ? `Reservation ${record.reference}` : "Reservation details"}
      onClose={onClose}
      wide
      footer={
        <div className="flex flex-wrap justify-end gap-2">
          <button type="button" className={buttonSecondary} onClick={() => void load(true)} disabled={state === "loading" || refreshing}>
            <RefreshCw className={`h-4 w-4 ${refreshing ? "animate-spin" : ""}`} /> Refresh
          </button>
          <button type="button" className={buttonSecondary} onClick={onClose}>
            <X className="h-4 w-4" /> Close
          </button>
        </div>
      }
    >
      {state === "loading" ? (
        <LoadingState label="Loading reservation details…" />
      ) : state === "forbidden" ? (
        <p className="rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm font-semibold text-amber-800 dark:text-amber-300">
          You do not have permission to view this reservation.
        </p>
      ) : state === "error" || !record ? (
        <div className="space-y-3">
          <ErrorBanner message="This reservation could not be loaded." />
          <button type="button" className={buttonSecondary} onClick={() => void load()}>Retry</button>
        </div>
      ) : (
        <div className="space-y-5">
          {refreshError && <ErrorBanner message={refreshError} />}

          {record.financial_summary && <ServiceFinancialCard serviceStatus={record.status_label} financials={record.financial_summary} />}

          <Section title="Reservation">
            <dl className="grid grid-cols-1 gap-2 sm:grid-cols-2">
              <Detail label="Reference" value={<span className="font-mono text-xs">{record.reference}</span>} />
              <Detail label="Status" value={<StatusPill label={record.status_label} tone={toneFor(record.status)} />} />
              <Detail label="Reservation type" value={record.category.name ?? "—"} />
              <Detail label="Seating" value={resourceLabel(record)} />
              <Detail label="Date" value={formatDate(record.starts_at)} />
              <Detail label="Guests" value={`${record.party_size} guest${record.party_size === 1 ? "" : "s"}`} />
              <Detail label="Start" value={formatTimestamp(record.starts_at)} />
              <Detail label="End" value={formatTimestamp(record.ends_at)} />
              <Detail label="Duration" value={formatDuration(record.starts_at, record.ends_at)} />
              <Detail label="Payment status" value={record.payment_status_label} />
              <Detail label="Created" value={formatTimestamp(record.created_at)} />
              <Detail label="Updated" value={formatTimestamp(record.updated_at)} />
            </dl>
          </Section>

          <Section title="Customer">
            <dl className="grid grid-cols-1 gap-2 sm:grid-cols-2">
              <Detail label="Name" value={record.contact.name} />
              <Detail label="Phone" value={record.contact.phone} />
              <Detail label="Email" value={record.contact.email ?? "—"} />
              <Detail label="Customer account" value={record.customer_id ? `Linked (#${record.customer_id})` : "Not linked"} />
            </dl>
            {record.special_requests && (
              <p className="rounded-xl bg-[var(--color-surface-secondary)] p-3 text-sm text-[var(--color-text)]">
                <strong className="font-bold">Special requests:</strong> {record.special_requests}
              </p>
            )}
            {record.internal_notes && (
              <p className="rounded-xl bg-[var(--color-surface-secondary)] p-3 text-sm text-[var(--color-text)]">
                <strong className="font-bold">Internal notes:</strong> {record.internal_notes}
              </p>
            )}
            {record.decision_reason && (
              <p className="rounded-xl bg-[var(--color-surface-secondary)] p-3 text-sm text-[var(--color-text)]">
                <strong className="font-bold">Decision reason:</strong> {record.decision_reason}
              </p>
            )}
            {record.cancellation_reason && (
              <p className="rounded-xl bg-[var(--color-surface-secondary)] p-3 text-sm text-[var(--color-text)]">
                <strong className="font-bold">Cancellation reason:</strong> {record.cancellation_reason}
              </p>
            )}
          </Section>

          <Section title="Lifecycle history">
            {!hasLifecycleHistory(record) ? (
              <EmptyNote>No lifecycle events have been recorded for this reservation.</EmptyNote>
            ) : (
              <ol className="space-y-2">
                {record.events?.map((event, index) => {
                  const change = statusChangeText(event.from_status, event.to_status);
                  return (
                    <li
                      key={`${event.event_type}-${event.created_at ?? "unknown"}-${index}`}
                      className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3"
                    >
                      <div className="flex flex-wrap items-center justify-between gap-1.5">
                        <p className="text-sm font-bold text-[var(--color-text)]">{eventTypeLabel(event.event_type)}</p>
                        <span className="text-[11px] text-[var(--color-text-secondary)]">{formatTimestamp(event.created_at)}</span>
                      </div>
                      {change && <p className="mt-0.5 text-xs text-[var(--color-text-secondary)]">{change}</p>}
                      <p className="mt-0.5 text-[11px] font-semibold text-[var(--color-text-secondary)]">
                        {actorLabel(event.actor_type, event.actor_id)}
                      </p>
                      {event.notes && (
                        <p className="mt-1 rounded-lg bg-[var(--color-surface-secondary)] p-2 text-xs text-[var(--color-text)]">{event.notes}</p>
                      )}
                    </li>
                  );
                })}
              </ol>
            )}
          </Section>

          <Section title="Deposit and payments">
            {!financials ? (
              <EmptyNote>Financial details are hidden for your role.</EmptyNote>
            ) : (
              <div className="space-y-4">
                <dl className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                  <Detail label="Deposit requirement" value={`${financials.deposit_percentage}% of the total`} />
                  <Detail label="Deposit required" value={`${currency} ${financials.deposit_required}`} />
                  <Detail label="Deposit status" value={record.payment_status_label} />
                  <Detail label="Amount paid" value={`${currency} ${financials.amount_paid}`} />
                  <Detail label="Outstanding deposit" value={`${currency} ${financials.deposit_outstanding}`} />
                  <Detail label="Balance" value={`${currency} ${financials.balance}`} />
                </dl>

                <div className="space-y-2">
                  <h4 className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Deposit changes</h4>
                  {(record.deposit_changes?.length ?? 0) === 0 ? (
                    <EmptyNote>No deposit changes have been recorded.</EmptyNote>
                  ) : (
                    <ul className="space-y-2">
                      {record.deposit_changes?.map((change, index) => (
                        <li key={`${change.created_at ?? "unknown"}-${index}`} className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3 text-sm">
                          <p className="font-semibold text-[var(--color-text)]">{depositChangeSummary(change, currency)}</p>
                          <p className="mt-0.5 text-[11px] text-[var(--color-text-secondary)]">
                            {actorLabel("staff", change.actor_user_id)} · {formatTimestamp(change.created_at)}
                          </p>
                          {change.reason && (
                            <p className="mt-1 rounded-lg bg-[var(--color-surface-secondary)] p-2 text-xs text-[var(--color-text)]">{change.reason}</p>
                          )}
                        </li>
                      ))}
                    </ul>
                  )}
                </div>

                <div className="space-y-2">
                  <h4 className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Payment transactions</h4>
                  {(record.payments?.length ?? 0) === 0 ? (
                    <EmptyNote>No payment transactions have been recorded.</EmptyNote>
                  ) : (
                    <ul className="space-y-2">
                      {record.payments?.map((payment, index) => (
                        <li key={`${payment.transaction_reference}-${index}`} className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3">
                          <div className="flex flex-wrap items-center justify-between gap-1.5">
                            <p className="font-mono text-xs font-bold text-[var(--color-text)]">{payment.transaction_reference}</p>
                            <StatusPill label={paymentStatusLabel(payment.status)} tone={paymentStatusTone(payment.status)} />
                          </div>
                          <p className="mt-1 text-sm font-semibold text-[var(--color-text)]">
                            {payment.currency} {payment.amount}
                          </p>
                          <p className="text-[11px] text-[var(--color-text-secondary)]">
                            {payment.payment_method.replace(/_/g, " ")}
                            {payment.provider ? ` · ${payment.provider}` : ""}
                          </p>
                          <p className="text-[11px] text-[var(--color-text-secondary)]">
                            Created {formatTimestamp(payment.created_at)} ·{" "}
                            {payment.verified_at ? `Verified ${formatTimestamp(payment.verified_at)}` : "Not verified"}
                          </p>
                        </li>
                      ))}
                    </ul>
                  )}
                </div>
              </div>
            )}
          </Section>

          {financials && (
            <ReservationInvoicePanel reservation={record} onChanged={() => void load(true)} />
          )}

          <p className="text-[11px] text-[var(--color-text-secondary)]">
            Current status: {reservationStatusText(record.status)}. History is read from the reservation&rsquo;s recorded events.
          </p>
        </div>
      )}
    </Modal>
  );
}
