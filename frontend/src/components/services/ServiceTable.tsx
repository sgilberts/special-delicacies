import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { Search } from "lucide-react";
import api from "@/lib/api";
import { EmptyState, ErrorBanner, LoadingState, StatusPill } from "@/components/inventory/InventoryUi";
import { formatCedis } from "@/lib/hospitality";
import { FINANCIAL_LABELS, financialTone, scheduleLabel } from "@/lib/serviceFinancials";
import type { ServiceKind, ServiceRow, ServiceState } from "@/types/services";
import PaymentHistoryDialog from "./PaymentHistoryDialog";

type Meta = { current_page: number; last_page: number; total: number };

const STATES: Array<{ value: ServiceState; label: string }> = [
  { value: "pending", label: "Pending" },
  { value: "confirmed", label: "Confirmed / in progress" },
  { value: "completed", label: "Completed" },
  { value: "closed", label: "Cancelled / declined" },
];
const STATE_TONES = { pending: "warning", confirmed: "neutral", completed: "success", closed: "danger" } as const;

export default function ServiceTable({ kind, money, refresh }: { kind: ServiceKind; money: boolean; refresh: number }) {
  const [rows, setRows] = useState<ServiceRow[] | null>(null);
  const [meta, setMeta] = useState<Meta | null>(null);
  const [failed, setFailed] = useState(false);
  const [search, setSearch] = useState("");
  const [query, setQuery] = useState("");
  const [state, setState] = useState("");
  const [payment, setPayment] = useState("");
  const [page, setPage] = useState(1);
  const [history, setHistory] = useState<ServiceRow | null>(null);

  // Search once typing pauses rather than on every key.
  useEffect(() => {
    const timer = window.setTimeout(() => { setQuery(search.trim()); setPage(1); }, 300);
    return () => window.clearTimeout(timer);
  }, [search]);

  const load = useCallback(async (isCurrent: () => boolean) => {
    try {
      const response = await api.get<{ data: ServiceRow[]; meta: Meta }>(`/admin/dashboard/services/${kind}`, {
        params: {
          page,
          per_page: 8,
          ...(query ? { search: query } : {}),
          ...(state ? { state } : {}),
          ...(payment === "outstanding" ? { outstanding: 1 } : payment ? { financial_status: payment } : {}),
        },
      });
      if (!isCurrent()) return;
      setRows(response.data.data);
      setMeta(response.data.meta);
      setFailed(false);
    } catch {
      if (isCurrent()) setFailed(true);
    }
  }, [kind, page, query, state, payment]);

  useEffect(() => {
    let current = true;
    void load(() => current);
    return () => { current = false; };
  }, [load, refresh]);

  return (
    <div>
      <div className="mb-4 grid gap-2 sm:grid-cols-[minmax(0,1fr)_auto_auto]">
        <label className="relative">
          <span className="sr-only">Search records</span>
          <Search size={15} className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]" aria-hidden="true" />
          <input type="search" value={search} onChange={(event) => setSearch(event.target.value)} placeholder={money ? "Reference, customer, phone or invoice" : "Reference, customer or phone"} className="sd-input sd-input--icon" />
        </label>
        <select aria-label="Service status" value={state} onChange={(event) => { setState(event.target.value); setPage(1); }} className="sd-select">
          <option value="">All service statuses</option>
          {STATES.map(({ value, label }) => <option key={value} value={value}>{label}</option>)}
        </select>
        {money && (
          <select aria-label="Payment status" value={payment} onChange={(event) => { setPayment(event.target.value); setPage(1); }} className="sd-select">
            <option value="">All payment statuses</option>
            <option value="outstanding">Any outstanding balance</option>
            {Object.entries(FINANCIAL_LABELS).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
          </select>
        )}
      </div>

      {failed ? <ErrorBanner message="These records could not be loaded. Refresh to try again." />
        : rows === null ? <LoadingState label="Loading records…" />
          : rows.length === 0 ? <EmptyState message="No records match these filters." />
            : (
              <div className="sd-table-wrap">
                <table className="sd-table md:[&_td]:!px-3 md:[&_th]:!px-3">
                  <thead>
                    <tr>
                      <th>Reference</th>
                      <th>Customer</th>
                      <th>Date</th>
                      <th>Service</th>
                      {money && <><th>Paid of total</th><th>Outstanding</th><th>Payment</th></>}
                    </tr>
                  </thead>
                  <tbody>
                    {rows.map((row) => (
                      <tr key={`${row.source}-${row.id}`}>
                        <td data-card-title={row.reference}>
                          <Link to={row.path} className="inline-block max-w-[9rem] break-all font-mono text-xs font-bold text-[var(--color-accent)] hover:underline max-md:max-w-none">{row.reference}</Link>
                          {kind === "bulk" && <span className="mt-0.5 block text-sm font-normal">{row.detail}</span>}
                        </td>
                        <td data-label="Customer">
                          <span className="flex flex-col items-end md:items-start">
                            <span className="font-semibold">{row.customer ?? "Guest"}</span>
                            <span className="text-xs text-[var(--color-text-secondary)]">{row.contact_phone}</span>
                          </span>
                        </td>
                        <td data-label="Date">
                          <span className="flex flex-col items-end md:items-start">
                            <span className="whitespace-nowrap">{scheduleLabel(row.scheduled_on, null)}</span>
                            <span className="text-xs capitalize text-[var(--color-text-secondary)]">{[row.scheduled_time, row.fulfilment, row.party_size ? `${row.party_size} guests` : null].filter(Boolean).join(" · ")}</span>
                          </span>
                        </td>
                        <td data-label="Service"><StatusPill label={row.status.replace(/_/g, " ")} tone={STATE_TONES[row.state]} /></td>
                        {money && (row.financials ? (
                          <>
                            <td data-label="Paid of total" className="tabular-nums">
                              {row.financials.status === "not_billed" ? "—" : (
                                <span className="flex flex-col items-end md:items-start">
                                  <span className="whitespace-nowrap font-semibold">{formatCedis(row.financials.paid)}</span>
                                  <span className="whitespace-nowrap text-xs text-[var(--color-text-secondary)]">of {formatCedis(row.financials.total)}</span>
                                  {Number(row.financials.deposit) > 0 && <span className="whitespace-nowrap text-xs text-[var(--color-text-secondary)]">Deposit {formatCedis(row.financials.deposit)}</span>}
                                </span>
                              )}
                            </td>
                            <td data-label="Outstanding" className="whitespace-nowrap font-bold tabular-nums">
                              {row.financials.status === "not_billed" || row.state === "closed" ? "—" : formatCedis(row.financials.outstanding)}
                            </td>
                            <td data-label="Payment">
                              <span className="flex flex-col items-end gap-1.5 whitespace-nowrap md:items-start">
                                <StatusPill label={row.financials.status_label} tone={financialTone(row.financials.status)} />
                                <button type="button" onClick={() => setHistory(row)} aria-label={`Payment history for ${row.reference}`} className="min-h-8 text-xs font-semibold text-[var(--color-accent)] hover:underline">
                                  Payment history
                                </button>
                              </span>
                            </td>
                          </>
                        ) : <td colSpan={3} data-label="Payment" className="text-xs text-[var(--color-text-secondary)]">Requires financial access</td>)}
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}

      {meta && meta.last_page > 1 && !failed && (
        <div className="mt-4 flex flex-wrap items-center justify-between gap-3 text-xs text-[var(--color-text-secondary)]">
          <span>Page {meta.current_page} of {meta.last_page} · {meta.total} records</span>
          <div className="flex gap-2">
            <button type="button" className="sd-btn sd-btn--secondary sd-btn--sm" disabled={meta.current_page <= 1} onClick={() => setPage(meta.current_page - 1)}>Previous</button>
            <button type="button" className="sd-btn sd-btn--secondary sd-btn--sm" disabled={meta.current_page >= meta.last_page} onClick={() => setPage(meta.current_page + 1)}>Next</button>
          </div>
        </div>
      )}
      {history && <PaymentHistoryDialog row={history} onClose={() => setHistory(null)} />}
    </div>
  );
}
