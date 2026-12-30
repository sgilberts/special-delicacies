import { useEffect, useMemo, useRef, useState } from "react";
import { Link } from "react-router-dom";
import { Search } from "lucide-react";
import { StatusPill } from "@/components/inventory/InventoryUi";
import { useCollection } from "@/hooks/useCollection";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { formatCedis } from "@/lib/hospitality";
import { FINANCIAL_LABELS, financialTone, scheduleLabel } from "@/lib/serviceFinancials";
import type { ServiceKind, ServiceRow, ServiceState } from "@/types/services";
import PaymentHistoryDialog from "./PaymentHistoryDialog";

const STATES: Array<{ value: ServiceState; label: string }> = [
  { value: "pending", label: "Pending" },
  { value: "confirmed", label: "Confirmed / in progress" },
  { value: "completed", label: "Completed" },
  { value: "closed", label: "Cancelled / declined" },
];
const STATE_TONES = { pending: "warning", confirmed: "neutral", completed: "success", closed: "danger" } as const;

export default function ServiceTable({ kind, money, refresh }: { kind: ServiceKind; money: boolean; refresh: number }) {
  // Every record in this section is read once into the browser cache; paging,
  // sorting, searching and filtering then happen in the browser, so the table
  // never reloads and never re-reads the database.
  const { rows, loading, error, refresh: refreshCollection } = useCollection<ServiceRow>(`/admin/dashboard/services/${kind}`);
  const [search, setSearch] = useState("");
  const [state, setState] = useState("");
  const [payment, setPayment] = useState("");
  const [history, setHistory] = useState<ServiceRow | null>(null);

  // The parent can still ask for an explicit refresh when a payment lands.
  const lastRefresh = useRef(refresh);
  useEffect(() => {
    if (lastRefresh.current === refresh) return;
    lastRefresh.current = refresh;
    void refreshCollection();
  }, [refresh, refreshCollection]);

  // The same fields the endpoint searched, matched against the cached rows.
  const visibleRows = useMemo(() => {
    const term = search.trim().toLowerCase();
    return rows.filter((row) => {
      if (state && row.state !== state) return false;
      if (payment === "outstanding") {
        // Declined and cancelled work is never collectable, so it is not owed.
        if (!row.financials || row.financials.status === "not_billed" || row.state === "closed") return false;
        if (Number(row.financials.outstanding) <= 0) return false;
      } else if (payment && row.financials?.status !== payment) {
        return false;
      }
      if (!term) return true;
      return [row.reference, row.customer, row.contact_phone, row.invoice?.number]
        .some((value) => (value ?? "").toLowerCase().includes(term));
    });
  }, [rows, search, state, payment]);

  const columns: DataTableColumn<ServiceRow>[] = [
    {
      key: "reference",
      label: "Reference",
      cardTitle: true,
      sortValue: (row) => row.reference,
      sortType: "reference",
      render: (row) => (
        <>
          <Link to={row.path} className="inline-block max-w-[9rem] break-all font-mono text-xs font-bold text-[var(--color-accent)] hover:underline max-md:max-w-none">{row.reference}</Link>
          {kind === "bulk" && <span className="mt-0.5 block text-sm font-normal">{row.detail}</span>}
        </>
      ),
    },
    {
      key: "customer",
      label: "Customer",
      sortValue: (row) => row.customer,
      sortType: "text",
      render: (row) => (
        <span className="flex flex-col items-end md:items-start">
          <span className="font-semibold">{row.customer ?? "Guest"}</span>
          <span className="text-xs text-[var(--color-text-secondary)]">{row.contact_phone}</span>
        </span>
      ),
    },
    {
      key: "date",
      label: "Date",
      sortValue: (row) => row.scheduled_on,
      sortType: "date",
      render: (row) => (
        <span className="flex flex-col items-end md:items-start">
          <span className="whitespace-nowrap">{scheduleLabel(row.scheduled_on, null)}</span>
          <span className="text-xs capitalize text-[var(--color-text-secondary)]">{[row.scheduled_time, row.fulfilment, row.party_size ? `${row.party_size} guests` : null].filter(Boolean).join(" · ")}</span>
        </span>
      ),
    },
    {
      key: "service",
      label: "Service",
      sortValue: (row) => row.status.replace(/_/g, " "),
      sortType: "status",
      render: (row) => <StatusPill label={row.status.replace(/_/g, " ")} tone={STATE_TONES[row.state]} />,
    },
  ];

  if (money) {
    columns.push(
      {
        key: "paid",
        label: "Paid of total",
        align: "right",
        sortValue: (row) => row.financials?.paid,
        sortType: "currency",
        render: (row) => (row.financials ? (
          row.financials.status === "not_billed" ? "—" : (
            <span className="flex flex-col items-end whitespace-nowrap">
              <span className="font-semibold tabular-nums">{formatCedis(row.financials.paid)}</span>
              <span className="text-xs text-[var(--color-text-secondary)]">of {formatCedis(row.financials.total)}</span>
              {Number(row.financials.deposit) > 0 && <span className="text-xs text-[var(--color-text-secondary)]">Deposit {formatCedis(row.financials.deposit)}</span>}
            </span>
          )
        ) : "—"),
      },
      {
        key: "outstanding",
        label: "Outstanding",
        align: "right",
        sortValue: (row) => row.financials?.outstanding,
        sortType: "currency",
        render: (row) => (
          <span className="whitespace-nowrap font-bold tabular-nums">
            {!row.financials || row.financials.status === "not_billed" || row.state === "closed" ? "—" : formatCedis(row.financials.outstanding)}
          </span>
        ),
      },
      {
        key: "payment",
        label: "Payment",
        sortValue: (row) => row.financials?.status_label,
        sortType: "status",
        render: (row) => (row.financials ? (
          <span className="flex flex-col items-end gap-1.5 whitespace-nowrap md:items-start">
            <StatusPill label={row.financials.status_label} tone={financialTone(row.financials.status)} />
            <Tooltip label={`View payment history for ${row.reference}`}>
              <button type="button" onClick={() => setHistory(row)} aria-label={`Payment history for ${row.reference}`} className="min-h-8 text-xs font-semibold text-[var(--color-accent)] hover:underline">
                Payment history
              </button>
            </Tooltip>
          </span>
        ) : (
          <span className="text-xs text-[var(--color-text-secondary)]">Requires financial access</span>
        )),
      },
    );
  }

  return (
    <div>
      <DataTable
        columns={columns}
        rows={visibleRows}
        rowKey={(row) => `${row.source}-${row.id}`}
        caption={money ? "Services register with payments" : "Services register"}
        loading={loading}
        error={error}
        emptyLabel="No records match these filters."
        toolbar={(
          <div className="grid w-full gap-2 sm:grid-cols-[minmax(0,1fr)_auto_auto]">
            <label className="relative">
              <span className="sr-only">Search records</span>
              <Search size={15} className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]" aria-hidden="true" />
              <input type="search" value={search} onChange={(event) => setSearch(event.target.value)} placeholder={money ? "Reference, customer, phone or invoice" : "Reference, customer or phone"} className="sd-input sd-input--icon" />
            </label>
            <Tooltip label="Filter by service status">
              <select aria-label="Service status" value={state} onChange={(event) => setState(event.target.value)} className="sd-select">
                <option value="">All service statuses</option>
                {STATES.map(({ value, label }) => <option key={value} value={value}>{label}</option>)}
              </select>
            </Tooltip>
            {money && (
              <Tooltip label="Filter by payment status">
                <select aria-label="Payment status" value={payment} onChange={(event) => setPayment(event.target.value)} className="sd-select">
                  <option value="">All payment statuses</option>
                  <option value="outstanding">Any outstanding balance</option>
                  {Object.entries(FINANCIAL_LABELS).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                </select>
              </Tooltip>
            )}
          </div>
        )}
      />
      {history && <PaymentHistoryDialog row={history} onClose={() => setHistory(null)} />}
    </div>
  );
}
