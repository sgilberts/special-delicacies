import { useCallback, useEffect, useMemo, useState } from "react";
import { Download, Loader2, RefreshCw } from "lucide-react";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useToast } from "@/components/ui/useToast";
import { useCollection } from "@/hooks/useCollection";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import {
  Definitions,
  ErrorBanner,
  Field,
  Figure,
  LoadingState,
  Modal,
  PageHeader,
  Panel,
  StatusPill,
  TableShell,
  Td,
  Th,
  apiMessage,
  buttonPrimary,
  buttonSecondary,
  formatDate,
  formatMoney,
  humanize,
  inputClass,
  statusTone,
} from "@/components/finance/FinanceUi";
import { financeApi, type ReceivableDetail, type ReceivableInvoice, type ReceivablesSummary } from "@/lib/finance";

const STATUS_OPTIONS = [
  { value: "open", label: "Open (outstanding)" },
  { value: "overdue", label: "Overdue" },
  { value: "partially_paid", label: "Partially paid" },
  { value: "unpaid", label: "Unpaid" },
  { value: "all", label: "All invoices" },
];

export default function AdminReceivablesPage() {
  const { user } = useAuth();
  const { error: toastError } = useToast();
  const permissions = user?.permissions ?? [];
  const canExport = hasAnyPermission(permissions, ["financials.reports.export"], user?.roles);

  const [summary, setSummary] = useState<ReceivablesSummary | null>(null);
  const [summaryLoading, setSummaryLoading] = useState(true);
  const [summaryError, setSummaryError] = useState("");
  const [status, setStatus] = useState("open");
  const [search, setSearch] = useState("");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");

  const [detail, setDetail] = useState<ReceivableDetail | null>(null);
  const [detailLoading, setDetailLoading] = useState(false);

  // Every outstanding invoice is read once into the browser cache. The payment
  // state, search and issue-date range are then applied in the browser, so no
  // filter change sends another list request.
  const { rows: invoices, loading, error, refresh } = useCollection<ReceivableInvoice>("/admin/financials/receivables");

  const filters = { status, search: search || undefined, from: from || undefined, to: to || undefined };

  const loadSummary = useCallback(async () => {
    setSummaryLoading(true);
    setSummaryError("");
    try {
      const response = await financeApi.receivables.summary({});
      setSummary(response.data.data ?? null);
    } catch (caught) {
      setSummaryError(apiMessage(caught, "The receivables summary could not be loaded."));
    } finally {
      setSummaryLoading(false);
    }
  }, []);

  useEffect(() => {
    void loadSummary();
  }, [loadSummary]);

  const reload = () => {
    void refresh();
    void loadSummary();
  };

  const visibleInvoices = useMemo(() => {
    const term = search.trim().toLowerCase();
    return invoices.filter((invoice) => {
      // The register only holds invoices with an outstanding balance; the
      // payment state narrows that set exactly as the API's status filter does.
      if (status === "overdue" && !((invoice.days_overdue ?? 0) > 0)) return false;
      if (status === "partially_paid" && invoice.payment_state !== "partially_paid") return false;
      if (status === "unpaid" && invoice.payment_state !== "unpaid") return false;
      if (from && (!invoice.issue_date || invoice.issue_date < from)) return false;
      if (to && (!invoice.issue_date || invoice.issue_date > to)) return false;
      if (term && ![invoice.document_number, invoice.payer].some((value) => (value ?? "").toLowerCase().includes(term))) {
        return false;
      }
      return true;
    });
  }, [invoices, status, search, from, to]);

  async function openDetail(id: number) {
    setDetailLoading(true);
    try {
      const response = await financeApi.receivables.show(id);
      setDetail(response.data.data);
    } catch (caught) {
      toastError(apiMessage(caught, "The invoice detail could not be loaded."));
    } finally {
      setDetailLoading(false);
    }
  }

  // Every balance stays visible on phones; only the dates are hidden.
  const columns: DataTableColumn<ReceivableInvoice>[] = [
    {
      key: "invoice",
      label: "Invoice",
      cardTitle: true,
      sortValue: (invoice) => invoice.document_number,
      sortType: "reference",
      render: (invoice) => <span className="font-mono text-xs">{invoice.document_number}</span>,
    },
    {
      key: "payer",
      label: "Payer",
      sortValue: (invoice) => invoice.payer,
      sortType: "text",
      render: (invoice) => invoice.payer ?? "—",
    },
    {
      key: "issued",
      label: "Issued",
      hideBelow: "md",
      sortValue: (invoice) => invoice.issue_date ?? null,
      sortType: "date",
      render: (invoice) => formatDate(invoice.issue_date),
    },
    {
      key: "due",
      label: "Due",
      hideBelow: "md",
      sortValue: (invoice) => invoice.due_date ?? null,
      sortType: "date",
      render: (invoice) => (
        <>
          {formatDate(invoice.due_date)}
          {invoice.days_overdue !== null && invoice.days_overdue > 0 && (
            <span className="ml-1 text-xs text-[var(--color-danger)]">+{invoice.days_overdue}d</span>
          )}
        </>
      ),
    },
    {
      key: "total",
      label: "Total",
      align: "right",
      sortValue: (invoice) => invoice.invoice_total,
      sortType: "currency",
      render: (invoice) => <span className="tabular-nums">{formatMoney(invoice.invoice_total, invoice.currency)}</span>,
    },
    {
      key: "allocated",
      label: "Allocated",
      align: "right",
      sortValue: (invoice) => invoice.allocated_amount,
      sortType: "currency",
      render: (invoice) => <span className="tabular-nums">{formatMoney(invoice.allocated_amount, invoice.currency)}</span>,
    },
    {
      key: "credit",
      label: "Credit",
      align: "right",
      sortValue: (invoice) => invoice.credit_applied_amount,
      sortType: "currency",
      render: (invoice) => <span className="tabular-nums">{formatMoney(invoice.credit_applied_amount, invoice.currency)}</span>,
    },
    {
      key: "outstanding",
      label: "Outstanding",
      align: "right",
      sortValue: (invoice) => invoice.outstanding_balance,
      sortType: "currency",
      render: (invoice) => (
        <span className="font-semibold tabular-nums">{formatMoney(invoice.outstanding_balance, invoice.currency)}</span>
      ),
    },
    {
      key: "state",
      label: "State",
      sortValue: (invoice) => invoice.payment_state,
      sortType: "status",
      render: (invoice) => <StatusPill label={humanize(invoice.payment_state)} tone={statusTone(invoice.payment_state)} />,
    },
    {
      key: "actions",
      label: "Actions",
      cardActions: true,
      render: (invoice) => (
        <Tooltip label={`View invoice ${invoice.document_number} and its allocations`}>
          <button type="button" className={buttonSecondary} onClick={() => void openDetail(invoice.id)}>
            View
          </button>
        </Tooltip>
      ),
    },
  ];

  return (
    <div className="space-y-4">
      <PageHeader
        title="Accounts Receivable"
        subtitle="Outstanding issued invoices with partial payments, applied credit and ageing. Balances come from the payment allocation engine."
        actions={
          <>
            <Tooltip label="Reload these receivables">
              <button type="button" className={buttonSecondary} onClick={reload} disabled={loading || summaryLoading}>
                {loading || summaryLoading ? (
                  <Loader2 className="h-4 w-4 animate-spin" />
                ) : (
                  <RefreshCw className="h-4 w-4" />
                )}{" "}
                Refresh
              </button>
            </Tooltip>
            {canExport && (
              <Tooltip label="Export the filtered receivables as CSV">
                <a className={buttonPrimary} href={financeApi.receivables.exportUrl(filters)}>
                  <Download className="h-4 w-4" /> Export CSV
                </a>
              </Tooltip>
            )}
          </>
        }
      />

      {summaryError && <ErrorBanner message={summaryError} />}

      {summary && (
        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
          {summary.currencies.length === 0 && <Figure label="Outstanding" value="—" hint="No open invoices" />}
          {summary.currencies.map((currency) => (
            <Figure key={currency.currency} label={`Outstanding (${currency.currency})`} value={formatMoney(currency.outstanding, currency.currency)} hint={`As at ${summary.as_of} · ${summary.timezone}`} />
          ))}
          <Figure label="Open invoices" value={summary.counts.open_invoices} hint={`${summary.counts.overdue_invoices} overdue`} />
          <Figure label="Partially paid" value={summary.counts.partially_paid_invoices} hint={`${summary.counts.unpaid_invoices} unpaid · ${summary.counts.fully_paid_invoices} settled`} />
        </div>
      )}

      {summary && summary.currencies.length > 0 && (
        <Panel>
          <h2 className="text-sm font-semibold text-[var(--color-text)]">Ageing</h2>
          <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Days past each invoice&apos;s due date, as at {summary.as_of}.</p>
          <div className="mt-3 space-y-3">
            {summary.currencies.map((currency) => (
              <div key={currency.currency}>
                <p className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">{currency.currency}</p>
                <div className="mt-1 grid gap-2 sm:grid-cols-3 lg:grid-cols-5">
                  {currency.buckets.map((bucket) => (
                    <div key={bucket.key} className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)] p-2">
                      <p className="text-[11px] text-[var(--color-text-secondary)]">{bucket.label}</p>
                      <p className="text-sm font-semibold text-[var(--color-text)]">{formatMoney(bucket.amount, currency.currency)}</p>
                    </div>
                  ))}
                </div>
              </div>
            ))}
          </div>
        </Panel>
      )}

      <Panel>
        <DataTable
          columns={columns}
          rows={visibleInvoices}
          rowKey={(invoice) => invoice.id}
          caption="Outstanding issued invoices"
          loading={loading}
          error={error}
          emptyLabel="No invoices match these filters."
          toolbar={
            <div className="grid w-full gap-2 sm:grid-cols-2 lg:grid-cols-4">
              <input
                className={inputClass}
                placeholder="Search invoice or payer"
                value={search}
                onChange={(event) => setSearch(event.target.value)}
                aria-label="Search receivables"
              />
              <select
                className={inputClass}
                value={status}
                onChange={(event) => setStatus(event.target.value)}
                aria-label="Filter by payment state"
              >
                {STATUS_OPTIONS.map((option) => (
                  <option key={option.value} value={option.value}>{option.label}</option>
                ))}
              </select>
              <input type="date" className={inputClass} value={from} onChange={(event) => setFrom(event.target.value)} aria-label="Issued from" />
              <input type="date" className={inputClass} value={to} onChange={(event) => setTo(event.target.value)} aria-label="Issued to" />
            </div>
          }
        />
      </Panel>

      {summary && <Definitions definitions={summary.definitions} />}

      {detailLoading && !detail && (
        <Modal title="Invoice detail" onClose={() => setDetailLoading(false)}>
          <LoadingState label="Loading invoice…" />
        </Modal>
      )}

      {detail && (
        <Modal title={`Invoice ${detail.invoice.document_number}`} onClose={() => setDetail(null)} wide>
          <div className="space-y-4">
            <div className="grid gap-2 sm:grid-cols-3">
              <Field label="Payer"><p className="text-sm">{detail.invoice.organisation ?? detail.invoice.customer ?? "—"}</p></Field>
              <Field label="Issued"><p className="text-sm">{formatDate(detail.invoice.issue_date)}</p></Field>
              <Field label="Due"><p className="text-sm">{formatDate(detail.invoice.due_date)}</p></Field>
            </div>

            <div className="grid gap-2 sm:grid-cols-4">
              <Figure label="Invoice total" value={formatMoney(detail.balance.invoice_total, detail.invoice.currency)} />
              <Figure label="Allocated" value={formatMoney(detail.balance.allocated_amount, detail.invoice.currency)} />
              <Figure label="Credit applied" value={formatMoney(detail.balance.credit_applied_amount, detail.invoice.currency)} />
              <Figure label="Outstanding" value={formatMoney(detail.balance.outstanding_balance, detail.invoice.currency)} hint={humanize(detail.balance.payment_state)} />
            </div>

            <div>
              <h3 className="text-sm font-semibold text-[var(--color-text)]">Payment allocations</h3>
              {detail.allocations.length === 0 ? (
                <p className="mt-1 text-xs text-[var(--color-text-secondary)]">No allocations recorded against this invoice.</p>
              ) : (
                <TableShell>
                  <thead>
                    <tr>
                      <Th>Operation</Th>
                      <Th className="text-right">Amount</Th>
                      <Th>Allocated</Th>
                      <Th className="hidden sm:table-cell">By</Th>
                      <Th>State</Th>
                    </tr>
                  </thead>
                  <tbody>
                    {detail.allocations.map((allocation) => (
                      <tr key={allocation.id}>
                        <Td><span className="font-mono text-xs">{allocation.operation_reference ?? `#${allocation.id}`}</span></Td>
                        <Td className="text-right">{formatMoney(allocation.amount, allocation.currency)}</Td>
                        <Td>{formatDate(allocation.allocated_at)}</Td>
                        <Td className="hidden sm:table-cell">{allocation.allocated_by ?? "—"}</Td>
                        <Td>
                          <StatusPill label={allocation.reversed ? "Reversed" : "Active"} tone={allocation.reversed ? "danger" : "success"} />
                        </Td>
                      </tr>
                    ))}
                  </tbody>
                </TableShell>
              )}
            </div>

            <div className="grid gap-4 sm:grid-cols-2">
              <div>
                <h3 className="text-sm font-semibold text-[var(--color-text)]">Applied credit</h3>
                {detail.credit_entries.length === 0 ? (
                  <p className="mt-1 text-xs text-[var(--color-text-secondary)]">No credit applied.</p>
                ) : (
                  <ul className="mt-1 space-y-1 text-xs">
                    {detail.credit_entries.map((entry) => (
                      <li key={entry.id} className="flex justify-between gap-2 border-b border-[var(--color-border)] py-1">
                        <span>{humanize(entry.entry_type)} · {formatDate(entry.created_at)}</span>
                        <span className="font-semibold">{formatMoney(entry.amount, entry.currency)}</span>
                      </li>
                    ))}
                  </ul>
                )}
              </div>
              <div>
                <h3 className="text-sm font-semibold text-[var(--color-text)]">Credit notes</h3>
                {detail.credit_notes.length === 0 ? (
                  <p className="mt-1 text-xs text-[var(--color-text-secondary)]">No credit notes for this invoice.</p>
                ) : (
                  <ul className="mt-1 space-y-1 text-xs">
                    {detail.credit_notes.map((note) => (
                      <li key={note.id} className="flex justify-between gap-2 border-b border-[var(--color-border)] py-1">
                        <span className="font-mono">{note.document_number} · {humanize(note.status)}</span>
                        <span className="font-semibold">{formatMoney(note.total, note.currency)}</span>
                      </li>
                    ))}
                  </ul>
                )}
              </div>
            </div>

            <p className="text-xs text-[var(--color-text-secondary)]">
              A credit note is not a cash refund, and an allocation is not a receipt: each state above is the state the canonical
              financial record holds.
            </p>
          </div>
        </Modal>
      )}
    </div>
  );
}
