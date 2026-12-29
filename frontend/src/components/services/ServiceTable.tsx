import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { Search } from "lucide-react";
import api from "@/lib/api";
import { StatusPill } from "@/components/inventory/InventoryUi";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { formatCedis } from "@/lib/hospitality";
import { FINANCIAL_LABELS, financialTone, scheduleLabel } from "@/lib/serviceFinancials";
import { DEFAULT_PAGE_SIZE, serverSortParams, type PageSizeOption, type SortState } from "@/lib/tableModel";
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
  const [perPage, setPerPage] = useState<PageSizeOption>(DEFAULT_PAGE_SIZE);
  const [sort, setSort] = useState<SortState>(null);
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
          per_page: perPage,
          ...(query ? { search: query } : {}),
          ...(state ? { state } : {}),
          ...(payment === "outstanding" ? { outstanding: 1 } : payment ? { financial_status: payment } : {}),
          ...serverSortParams(sort),
        },
      });
      if (!isCurrent()) return;
      setRows(response.data.data);
      setMeta(response.data.meta);
      setFailed(false);
    } catch {
      if (isCurrent()) setFailed(true);
    }
  }, [kind, page, perPage, query, state, payment, sort]);

  useEffect(() => {
    let current = true;
    void load(() => current);
    return () => { current = false; };
  }, [load, refresh]);

  // Each sortable key is one the services API whitelists; the money keys also
  // need access to the amounts, like the columns they belong to.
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
      key: "scheduled_on",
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
      key: "status",
      label: "Service",
      sortValue: (row) => row.status,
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
        key: "financial_status",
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
        rows={rows ?? []}
        rowKey={(row) => `${row.source}-${row.id}`}
        caption={money ? "Services register with payments" : "Services register"}
        loading={rows === null}
        error={failed ? "These records could not be loaded. Refresh to try again." : ""}
        emptyLabel="No records match these filters."
        toolbar={(
          <div className="grid w-full gap-2 sm:grid-cols-[minmax(0,1fr)_auto_auto]">
            <label className="relative">
              <span className="sr-only">Search records</span>
              <Search size={15} className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]" aria-hidden="true" />
              <input type="search" value={search} onChange={(event) => setSearch(event.target.value)} placeholder={money ? "Reference, customer, phone or invoice" : "Reference, customer or phone"} className="sd-input sd-input--icon" />
            </label>
            <Tooltip label="Filter by service status">
              <select aria-label="Service status" value={state} onChange={(event) => { setState(event.target.value); setPage(1); }} className="sd-select">
                <option value="">All service statuses</option>
                {STATES.map(({ value, label }) => <option key={value} value={value}>{label}</option>)}
              </select>
            </Tooltip>
            {money && (
              <Tooltip label="Filter by payment status">
                <select aria-label="Payment status" value={payment} onChange={(event) => { setPayment(event.target.value); setPage(1); }} className="sd-select">
                  <option value="">All payment statuses</option>
                  <option value="outstanding">Any outstanding balance</option>
                  {Object.entries(FINANCIAL_LABELS).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                </select>
              </Tooltip>
            )}
          </div>
        )}
        server={{
          page: meta?.current_page ?? 1,
          pageCount: Math.max(1, meta?.last_page ?? 1),
          total: meta?.total ?? rows?.length ?? 0,
          pageSize: perPage,
          sort,
          onPage: setPage,
          onPageSizeChange: (size) => { setPerPage(size); setPage(1); },
          onSort: (next) => { setSort(next); setPage(1); },
          busy: rows === null,
        }}
      />
      {history && <PaymentHistoryDialog row={history} onClose={() => setHistory(null)} />}
    </div>
  );
}
