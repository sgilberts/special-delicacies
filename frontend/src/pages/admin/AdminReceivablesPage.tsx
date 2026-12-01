import { useCallback, useEffect, useState } from "react";
import { Download, Loader2, RefreshCw } from "lucide-react";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useToast } from "@/components/ui/useToast";
import {
  Definitions,
  EmptyState,
  ErrorBanner,
  Field,
  Figure,
  LoadingState,
  Modal,
  PageHeader,
  Pager,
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
import { financeApi, type FinanceMeta, type ReceivableDetail, type ReceivableInvoice, type ReceivablesSummary } from "@/lib/finance";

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
  const [rows, setRows] = useState<ReceivableInvoice[]>([]);
  const [meta, setMeta] = useState<FinanceMeta | null>(null);
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState("open");
  const [search, setSearch] = useState("");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const [detail, setDetail] = useState<ReceivableDetail | null>(null);
  const [detailLoading, setDetailLoading] = useState(false);

  const filters = { status, search: search || undefined, from: from || undefined, to: to || undefined };

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const [summaryResponse, listResponse] = await Promise.all([
        financeApi.receivables.summary({}),
        financeApi.receivables.list({ ...filters, page, per_page: 20 }),
      ]);
      setSummary(summaryResponse.data.data ?? null);
      setRows(listResponse.data.data ?? []);
      setMeta(listResponse.data.meta ?? null);
    } catch (caught) {
      setError(apiMessage(caught, "Receivables could not be loaded."));
    } finally {
      setLoading(false);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [page, status, search, from, to]);

  useEffect(() => {
    void load();
  }, [load]);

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

  return (
    <div className="space-y-4">
      <PageHeader
        title="Accounts Receivable"
        subtitle="Outstanding issued invoices with partial payments, applied credit and ageing. Balances come from the payment allocation engine."
        actions={
          <>
            <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading}>
              {loading ? <Loader2 className="h-4 w-4 animate-spin" /> : <RefreshCw className="h-4 w-4" />} Refresh
            </button>
            {canExport && (
              <a className={buttonPrimary} href={financeApi.receivables.exportUrl(filters)}>
                <Download className="h-4 w-4" /> Export CSV
              </a>
            )}
          </>
        }
      />

      {error && <ErrorBanner message={error} />}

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
        <div className="mb-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
          <input
            className={inputClass}
            placeholder="Search invoice or payer"
            value={search}
            onChange={(event) => {
              setSearch(event.target.value);
              setPage(1);
            }}
            aria-label="Search receivables"
          />
          <select
            className={inputClass}
            value={status}
            onChange={(event) => {
              setStatus(event.target.value);
              setPage(1);
            }}
            aria-label="Filter by payment state"
          >
            {STATUS_OPTIONS.map((option) => (
              <option key={option.value} value={option.value}>{option.label}</option>
            ))}
          </select>
          <input type="date" className={inputClass} value={from} onChange={(event) => { setFrom(event.target.value); setPage(1); }} aria-label="Issued from" />
          <input type="date" className={inputClass} value={to} onChange={(event) => { setTo(event.target.value); setPage(1); }} aria-label="Issued to" />
        </div>

        {loading && rows.length === 0 ? (
          <LoadingState label="Loading receivables…" />
        ) : rows.length === 0 ? (
          <EmptyState message="No invoices match these filters." />
        ) : (
          <TableShell>
            <thead>
              <tr>
                <Th>Invoice</Th>
                <Th>Payer</Th>
                <Th className="hidden md:table-cell">Issued</Th>
                <Th className="hidden md:table-cell">Due</Th>
                <Th className="text-right">Total</Th>
                <Th className="hidden lg:table-cell text-right">Allocated</Th>
                <Th className="hidden lg:table-cell text-right">Credit</Th>
                <Th className="text-right">Outstanding</Th>
                <Th>State</Th>
              </tr>
            </thead>
            <tbody>
              {rows.map((invoice) => (
                <tr
                  key={invoice.id}
                  className="cursor-pointer hover:bg-[var(--color-surface-secondary)]"
                  onClick={() => void openDetail(invoice.id)}
                  tabIndex={0}
                  onKeyDown={(event) => {
                    if (event.key === "Enter" || event.key === " ") void openDetail(invoice.id);
                  }}
                >
                  <Td><span className="font-mono text-xs">{invoice.document_number}</span></Td>
                  <Td>{invoice.payer ?? "—"}</Td>
                  <Td className="hidden md:table-cell">{formatDate(invoice.issue_date)}</Td>
                  <Td className="hidden md:table-cell">
                    {formatDate(invoice.due_date)}
                    {invoice.days_overdue !== null && invoice.days_overdue > 0 && (
                      <span className="ml-1 text-xs text-[var(--color-danger)]">+{invoice.days_overdue}d</span>
                    )}
                  </Td>
                  <Td className="text-right">{formatMoney(invoice.invoice_total, invoice.currency)}</Td>
                  <Td className="hidden lg:table-cell text-right">{formatMoney(invoice.allocated_amount, invoice.currency)}</Td>
                  <Td className="hidden lg:table-cell text-right">{formatMoney(invoice.credit_applied_amount, invoice.currency)}</Td>
                  <Td className="text-right font-semibold">{formatMoney(invoice.outstanding_balance, invoice.currency)}</Td>
                  <Td><StatusPill label={humanize(invoice.payment_state)} tone={statusTone(invoice.payment_state)} /></Td>
                </tr>
              ))}
            </tbody>
          </TableShell>
        )}

        <Pager meta={meta} onPage={setPage} />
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
