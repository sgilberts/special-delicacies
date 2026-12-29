import { useCallback, useEffect, useMemo, useState } from "react";
import { AlertCircle, CheckCircle2, RefreshCw, Search, WalletCards } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { loadAllPages } from "@/lib/loadAllPages";
import { DEFAULT_PAGE_SIZE, serverSortParams, type PageSizeOption, type SortState } from "@/lib/tableModel";
import type { PaginationMeta } from "@/types/api";
import { hasAnyPermission } from "@/lib/permissionAccess";

type Receipt = {
  id: number; transaction_reference: string; provider_reference: string | null; provider: string | null;
  payment_method: string; amount: string; allocated_amount: string; unallocated_amount: string;
  currency: string; verified_at: string; received_at: string; payer: { type: string; name: string };
};
type Invoice = {
  id: number; document_number: string; issue_date: string | null; currency: string; total: string;
  allocated_amount: string; outstanding_balance: string; payment_state: string; customer: string | null; organisation: string | null;
};
type AllocationHistory = { operation_reference: string; allocated_at: string; allocated_by: string | null; allocations: { id: number; document_id: number; document_number: string; amount: string; currency: string; reversal: { reason: string; reversed_at: string; reversed_by?: string | null } | null }[] };
type ApiData<T> = { data: T };
type ReceiptBalance = { id: number; unallocated_amount: string; allocations: AllocationHistory[]; meta?: PaginationMeta };
type AllocationPreview = {
  payment: { transaction_reference: string; payer: string | null; currency: string; original_amount: string; allocated_amount: string; available_amount: string };
  invoices: { commercial_document_id: number; document_number: string; customer: string | null; organisation: string | null; currency: string; invoice_total: string; allocated_amount: string; proposed_amount: string; resulting_balance: string }[];
  proposed_total: string;
  remaining_unallocated: string;
};
type Page<T> = { data: T[]; meta: PaginationMeta };

const EMPTY_META: PaginationMeta = { current_page: 1, last_page: 1, per_page: DEFAULT_PAGE_SIZE, total: 0 };

/** Every invoice the receipt can settle, with the receipt's own balance and history. */
async function loadReceiptWork(receiptId: number): Promise<{ invoices: Invoice[]; payment: ReceiptBalance }> {
  const [invoices, payment] = await Promise.all([
    loadAllPages<Invoice>(`/admin/financials/payment-allocations/payments/${receiptId}/invoices`),
    api.get<ApiData<ReceiptBalance>>(`/admin/financials/payment-allocations/payments/${receiptId}`),
  ]);
  return { invoices, payment: payment.data.data };
}

const panel = "rounded-2xl border bg-[var(--color-surface)] p-4 text-[var(--color-text)] sm:p-5";
const input = "min-h-11 w-full rounded-xl border bg-[var(--color-background)] px-3 text-sm text-[var(--color-text)]";
const money = (currency: string, amount: string) => `${currency} ${amount}`;

export default function AdminPaymentAllocationsPage() {
  const { user } = useAuth();
  const canManage = hasAnyPermission(user?.permissions, ["financials.allocations.manage"], user?.roles);
  const canReverse = hasAnyPermission(user?.permissions, ["financials.allocations.reverse"], user?.roles);
  const [receipts, setReceipts] = useState<Receipt[]>([]);
  // The whole record is kept, so paging, sorting or searching the list never
  // drops the receipt being allocated or the amounts typed against it.
  const [receipt, setReceipt] = useState<Receipt | null>(null);
  const [meta, setMeta] = useState<PaginationMeta>(EMPTY_META);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState<PageSizeOption>(DEFAULT_PAGE_SIZE);
  const [sort, setSort] = useState<SortState>(null);
  const [reloadKey, setReloadKey] = useState(0);
  const [invoices, setInvoices] = useState<Invoice[]>([]);
  const [amounts, setAmounts] = useState<Record<number, string>>({});
  // The receipt's allocation history is a paged register of its own.
  const [historyRows, setHistoryRows] = useState<AllocationHistory[]>([]);
  const [historyMeta, setHistoryMeta] = useState<PaginationMeta>(EMPTY_META);
  const [historyPage, setHistoryPage] = useState(1);
  const [historyPageSize, setHistoryPageSize] = useState<PageSizeOption>(DEFAULT_PAGE_SIZE);
  const [historySort, setHistorySort] = useState<SortState>(null);
  const [historySearch, setHistorySearch] = useState("");
  const [historyLoading, setHistoryLoading] = useState(false);
  const [historyError, setHistoryError] = useState("");
  const [historyReloadKey, setHistoryReloadKey] = useState(0);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [search, setSearch] = useState("");
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [reason, setReason] = useState("");
  const [preview, setPreview] = useState<AllocationPreview | null>(null);
  const [reverseTarget, setReverseTarget] = useState<{ allocationId: number; documentNumber: string; amount: string; operationReference: string } | null>(null);
  const [reverseReason, setReverseReason] = useState("");
  const [confirmReverse, setConfirmReverse] = useState(false);

  const receiptId = receipt?.id ?? null;
  const proposed = useMemo(() => invoices.flatMap((invoice) => {
    const amount = amounts[invoice.id]?.trim();
    if (!amount || !/^\d+(\.\d{1,2})?$/.test(amount) || Number(amount) <= 0) return [];
    return [{ invoice, amount: Number(amount).toFixed(2) }];
  }), [amounts, invoices]);
  const canPrepare = !!receipt && proposed.length > 0 && !busy;

  const reloadReceipts = useCallback(() => setReloadKey((key) => key + 1), []);

  useEffect(() => {
    let active = true;
    setLoading(true); setError("");
    api.get<Page<Receipt>>("/admin/financials/payment-allocations/payments", {
      params: { page, per_page: pageSize, ...(search ? { search } : {}), ...serverSortParams(sort) },
    }).then(({ data }) => {
      if (!active) return;
      // Allocating the last receipt on a page steps back to one that still exists.
      if (data.data.length === 0 && page > 1) { setPage(Math.max(1, Math.min(page - 1, data.meta.last_page))); return; }
      setReceipts(data.data); setMeta(data.meta);
      setReceipt((current) => data.data.find((item) => item.id === current?.id) ?? current);
    }).catch((exception: unknown) => {
      if (active) setError((exception as { response?: { data?: { message?: string } } }).response?.data?.message || "Could not load eligible payment receipts.");
    }).finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, [page, pageSize, sort, search, reloadKey]);

  useEffect(() => {
    if (receiptId === null) { setInvoices([]); setAmounts({}); return; }
    let active = true;
    setError(""); setAmounts({}); setPreview(null);
    loadReceiptWork(receiptId).then((work) => {
      if (!active) return;
      setInvoices(work.invoices);
    }).catch((exception: unknown) => {
      if (active) setError((exception as { response?: { data?: { message?: string } } }).response?.data?.message || "Could not load invoices for this receipt.");
    });
    return () => { active = false; };
  }, [receiptId]);

  // The history is read page by page, so operations beyond the first page stay
  // reachable instead of being cut off at a fixed number of rows.
  useEffect(() => {
    if (receiptId === null) { setHistoryRows([]); setHistoryMeta(EMPTY_META); return; }
    let active = true;
    setHistoryLoading(true); setHistoryError("");
    api.get<ApiData<ReceiptBalance>>(`/admin/financials/payment-allocations/payments/${receiptId}`, {
      params: {
        page: historyPage,
        per_page: historyPageSize,
        ...(historySearch.trim() ? { search: historySearch.trim() } : {}),
        ...serverSortParams(historySort),
      },
    }).then(({ data }) => {
      if (!active) return;
      const rows = data.data.allocations || [];
      // Reversing the last operation on a page steps back to one that still exists.
      if (rows.length === 0 && historyPage > 1) {
        setHistoryPage(Math.max(1, Math.min(historyPage - 1, data.data.meta?.last_page ?? 1)));
        return;
      }
      setHistoryRows(rows);
      setHistoryMeta(data.data.meta ?? EMPTY_META);
    }).catch((exception: unknown) => {
      if (active) setHistoryError((exception as { response?: { data?: { message?: string } } }).response?.data?.message || "Could not load this receipt's allocation history.");
    }).finally(() => { if (active) setHistoryLoading(false); });
    return () => { active = false; };
  }, [receiptId, historyPage, historyPageSize, historySort, historySearch, historyReloadKey]);

  /**
   * The selected receipt may sit on another page of the list, so its balance is
   * re-read directly. A receipt with nothing left to allocate is deselected.
   */
  const applyReceiptBalance = useCallback((payment: ReceiptBalance) => {
    if (Number(payment.unallocated_amount) <= 0) { setReceipt((current) => (current?.id === payment.id ? null : current)); setPreview(null); return; }
    setReceipt((current) => (current?.id === payment.id
      ? { ...current, unallocated_amount: payment.unallocated_amount }
      : current));
  }, []);

  async function refreshReceipts() {
    reloadReceipts();
    if (receiptId === null) return;
    try {
      const response = await api.get<ApiData<ReceiptBalance>>(`/admin/financials/payment-allocations/payments/${receiptId}`);
      applyReceiptBalance(response.data.data);
    } catch (exception: unknown) {
      setError((exception as { response?: { data?: { message?: string } } }).response?.data?.message || "Could not refresh the selected receipt.");
    }
  }

  async function refreshAfterChange(id: number) {
    reloadReceipts();
    setHistoryPage(1);
    setHistoryReloadKey((key) => key + 1);
    try {
      const work = await loadReceiptWork(id);
      setInvoices(work.invoices);
      applyReceiptBalance(work.payment);
    } catch {
      // The change itself was saved; reporting it as failed would invite a repeat.
      setNotice("");
      setError("The change was recorded, but the balances shown could not be refreshed. Refresh before continuing.");
    }
  }

  async function prepareAllocation() {
    if (!receipt || !canPrepare) return;
    setBusy(true); setError(""); setNotice("");
    try {
      const response = await api.post<ApiData<AllocationPreview>>("/admin/financials/payment-allocations/preview", {
        payment_transaction_id: receipt.id,
        allocations: proposed.map(({ invoice, amount }) => ({ commercial_document_id: invoice.id, amount })),
      });
      setPreview(response.data.data);
    } catch (exception: unknown) {
      setPreview(null);
      setError((exception as { response?: { data?: { message?: string } } }).response?.data?.message || "Could not prepare an allocation preview.");
    } finally { setBusy(false); }
  }

  async function confirmAllocation() {
    if (!receipt || !preview || busy) return;
    setBusy(true); setError(""); setNotice("");
    try {
      await api.post("/admin/financials/payment-allocations", {
        payment_transaction_id: receipt.id,
        operation_reference: crypto.randomUUID(),
        reason: reason.trim() || undefined,
        allocations: preview.invoices.map(({ commercial_document_id, proposed_amount }) => ({ commercial_document_id, amount: proposed_amount })),
      });
      setNotice("Allocation recorded. Receipt and invoice balances have been refreshed.");
      setAmounts({}); setReason(""); setPreview(null);
      await refreshAfterChange(receipt.id);
    } catch (exception: unknown) {
      setError((exception as { response?: { data?: { message?: string } } }).response?.data?.message || "Allocation was not recorded.");
    } finally { setBusy(false); }
  }

  async function confirmReversal() {
    if (!reverseTarget || !reverseReason.trim() || busy) return;
    setBusy(true); setError(""); setNotice("");
    try {
      await api.post(`/admin/financials/payment-allocations/${reverseTarget.allocationId}/reverse`, {
        operation_reference: crypto.randomUUID(), reason: reverseReason.trim(),
      });
      setNotice(`Allocation ${reverseTarget.operationReference} reversed. Receipt and invoice balances have been refreshed.`);
      setReverseTarget(null); setReverseReason(""); setConfirmReverse(false);
      if (receipt) await refreshAfterChange(receipt.id);
    } catch (exception: unknown) {
      setError((exception as { response?: { data?: { message?: string } } }).response?.data?.message || "The allocation could not be reversed.");
    } finally { setBusy(false); }
  }

  // The API sorts and paginates; `sortValue` only marks the headers it accepts as sort keys.
  const receiptColumns: DataTableColumn<Receipt>[] = [
    {
      key: "receipt",
      label: "Receipt",
      cardTitle: true,
      sortValue: (item) => item.transaction_reference,
      render: (item) => <>
        <p className="break-all font-semibold">{item.transaction_reference}</p>
        <p className="text-xs text-[var(--color-text-secondary)]">{item.provider || item.payment_method}</p>
      </>,
    },
    {
      key: "payer",
      label: "Payer",
      render: (item) => <>
        {item.payer.name}
        <p className="text-xs capitalize text-[var(--color-text-secondary)]">{item.payer.type}</p>
      </>,
    },
    {
      key: "received",
      label: "Received",
      sortValue: (item) => item.received_at,
      render: (item) => new Date(item.received_at).toLocaleString(),
    },
    {
      key: "amount",
      label: "Amount",
      align: "right",
      sortValue: (item) => item.amount,
      render: (item) => money(item.currency, item.amount),
    },
    {
      key: "unallocated",
      label: "Unallocated",
      align: "right",
      render: (item) => <span className="font-bold">{money(item.currency, item.unallocated_amount)}</span>,
    },
    {
      key: "action",
      label: "Action",
      cardActions: true,
      render: (item) => <Tooltip label={receiptId === item.id ? "This receipt is selected for allocation" : "Allocate this receipt to invoices"}>
        <button type="button" onClick={() => { setReceipt(item); setPreview(null); }} className="min-h-9 rounded-lg border px-3 text-xs font-bold" style={{ borderColor: "var(--color-border)" }}>{receiptId === item.id ? "Selected" : "Allocate"}</button>
      </Tooltip>,
    },
  ];

  // The receipt's history is paged and sorted by the API, so the keys here are
  // the ones that endpoint accepts.
  const historyColumns: DataTableColumn<AllocationHistory>[] = [
    {
      key: "operation",
      label: "Operation",
      cardTitle: true,
      sortValue: (operation) => operation.operation_reference,
      sortType: "reference",
      render: (operation) => <span className="break-all font-semibold">{operation.operation_reference}</span>,
    },
    {
      key: "allocated",
      label: "Allocated",
      sortValue: (operation) => operation.allocated_at,
      sortType: "date",
      render: (operation) => new Date(operation.allocated_at).toLocaleString(),
    },
    {
      key: "actor",
      label: "By",
      hideBelow: "md",
      sortValue: (operation) => operation.allocated_by,
      sortType: "text",
      render: (operation) => operation.allocated_by || "Unknown / unavailable",
    },
    {
      key: "lines",
      label: "Allocations",
      render: (operation) => (
        <ul className="space-y-2 text-sm">
          {operation.allocations.map((line) => (
            <li key={line.id} className="flex flex-wrap items-center justify-between gap-2">
              <span>
                {line.document_number} · {money(line.currency, line.amount)} · {line.reversal ? "Reversed" : "Active"}
                {line.reversal && (
                  <span className="block text-xs text-[var(--color-text-secondary)]">
                    Reversed by {line.reversal.reversed_by || "Unknown / unavailable"} on {new Date(line.reversal.reversed_at).toLocaleString()}: {line.reversal.reason}
                  </span>
                )}
              </span>
              {!line.reversal && canReverse && (
                <Tooltip label="Reverse this allocation">
                  <button type="button" className="min-h-9 rounded-lg border px-3 text-xs font-bold" style={{ borderColor: "var(--color-border)" }} onClick={() => { setReverseTarget({ allocationId: line.id, documentNumber: line.document_number, amount: line.amount, operationReference: operation.operation_reference }); setReverseReason(""); setConfirmReverse(false); }}>Reverse allocation</button>
                </Tooltip>
              )}
            </li>
          ))}
        </ul>
      ),
    },
  ];

  return <div className="space-y-5 p-4 sm:p-6 lg:p-8">
    <header><p className="text-xs font-bold uppercase tracking-wider text-[var(--color-accent)]">Finance</p><h1 className="mt-1 flex items-center gap-2 text-2xl font-black text-[var(--color-text)]"><WalletCards size={25} /> Payment allocations</h1><p className="mt-1 max-w-3xl text-sm text-[var(--color-text-secondary)]">Assign verified invoice receipts to issued invoices. Order payments are excluded, and the server rechecks every balance before saving.</p></header>
    {error && <p role="alert" className="flex gap-2 rounded-xl bg-[var(--color-danger)]/10 p-3 text-sm text-[var(--color-danger)]"><AlertCircle size={18} className="shrink-0" />{error}</p>}
    {notice && <p role="status" className="flex gap-2 rounded-xl bg-[var(--color-accent)]/10 p-3 text-sm"><CheckCircle2 size={18} className="shrink-0 text-[var(--color-accent)]" />{notice}</p>}
    <section className={panel}>
      <DataTable
        columns={receiptColumns}
        rows={receipts}
        rowKey={(item) => item.id}
        caption="Eligible invoice receipts"
        loading={loading}
        server={{
          page,
          pageCount: meta.last_page,
          total: meta.total,
          pageSize,
          sort,
          onPage: setPage,
          onPageSizeChange: (size) => { setPageSize(size); setPage(1); },
          onSort: (next) => { setSort(next); setPage(1); },
          busy: loading,
        }}
        emptyLabel="No eligible invoice receipts are available."
        toolbar={<div className="flex w-full flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
          <label className="min-w-0 flex-1 text-sm font-semibold">Find receipt<input className={`${input} mt-1`} value={search} onChange={(event) => { setSearch(event.target.value); setPage(1); }} placeholder="Reference, payer or provider reference" /></label>
          <Tooltip label="Refresh eligible receipts"><button type="button" onClick={() => void refreshReceipts()} className="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border px-4 text-sm font-semibold" style={{ borderColor: "var(--color-border)" }}><RefreshCw size={16} />Refresh</button></Tooltip>
        </div>}
      />
    </section>
    {receipt && <section className={panel}>
      <div><h2 className="text-lg font-bold">Allocate {receipt.transaction_reference}</h2><p className="mt-1 text-sm text-[var(--color-text-secondary)]">{receipt.payer.name} · {money(receipt.currency, receipt.unallocated_amount)} available</p></div>
      {invoices.length === 0 ? <p className="mt-4 rounded-xl bg-[var(--color-background)] p-4 text-sm text-[var(--color-text-secondary)]">No issued invoices with an outstanding balance match this payer and currency.</p> : <div className="mt-4 space-y-3">{invoices.map((invoice) => <div key={invoice.id} className="grid gap-3 rounded-xl border p-3 sm:grid-cols-[1fr_1fr_auto] sm:items-center" style={{ borderColor: "var(--color-border)" }}><div><p className="font-bold">{invoice.document_number}</p><p className="text-xs text-[var(--color-text-secondary)]">Issued {invoice.issue_date || "—"}{invoice.organisation ? ` · ${invoice.organisation}` : ""}</p></div><div className="text-sm"><p>Total {money(invoice.currency, invoice.total)}</p><p className="font-semibold">Balance {money(invoice.currency, invoice.outstanding_balance)}</p></div>{canManage && <label className="text-xs font-semibold">Allocation amount<input inputMode="decimal" className={`${input} mt-1`} value={amounts[invoice.id] ?? ""} onChange={(event) => { setAmounts((current) => ({ ...current, [invoice.id]: event.target.value })); setPreview(null); }} placeholder="0.00" aria-label={`Allocation amount for ${invoice.document_number}`} /></label>}</div>)}</div>}
      {canManage && invoices.length > 0 && <div className="mt-4 grid gap-4 lg:grid-cols-[1fr_auto] lg:items-end"><label className="text-sm font-semibold">Reason / reference note <span className="font-normal text-[var(--color-text-secondary)]">(optional)</span><input className={`${input} mt-1`} value={reason} onChange={(event) => setReason(event.target.value)} maxLength={1000} /></label><div className="flex flex-col gap-2 rounded-xl bg-[var(--color-background)] p-3 text-sm"><p className="max-w-sm text-xs text-[var(--color-text-secondary)]">Prepare a current server-validated preview before confirming. No financial records are written until the second step.</p><button type="button" disabled={!canPrepare} onClick={() => void prepareAllocation()} className="mt-1 min-h-11 rounded-xl bg-[var(--color-accent)] px-4 font-bold text-white disabled:cursor-not-allowed disabled:opacity-50">{busy ? "Preparing…" : `Prepare ${proposed.length} allocation${proposed.length === 1 ? "" : "s"}`}</button></div></div>}
    </section>}
    {receipt && <section className={panel}>
      <div>
        <h2 className="text-lg font-bold">Allocation history</h2>
        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Every operation recorded against this receipt, newest first unless you choose another order.</p>
      </div>
      <div className="mt-3">
        <DataTable
          columns={historyColumns}
          rows={historyRows}
          rowKey={(operation) => operation.operation_reference}
          caption={`Allocation history for receipt ${receipt.transaction_reference}`}
          loading={historyLoading}
          error={historyError}
          emptyLabel={historySearch.trim() ? "No operation matches this search." : "No allocations have been recorded for this receipt."}
          toolbar={
            <label className="relative block">
              <span className="sr-only">Search allocation history</span>
              <Search size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]" />
              <input
                value={historySearch}
                onChange={(event) => { setHistorySearch(event.target.value); setHistoryPage(1); }}
                placeholder="Operation or staff member"
                className="min-h-[38px] w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-input-background)] py-1.5 pl-8 pr-3 text-xs font-semibold text-[var(--color-text)] sm:w-56"
              />
            </label>
          }
          server={{
            page: historyPage,
            pageCount: Math.max(1, historyMeta.last_page),
            total: historyMeta.total,
            pageSize: historyPageSize,
            sort: historySort,
            onPage: setHistoryPage,
            onPageSizeChange: (size) => { setHistoryPageSize(size); setHistoryPage(1); },
            onSort: (next) => { setHistorySort(next); setHistoryPage(1); },
            busy: historyLoading,
          }}
        />
      </div>
    </section>}
    {preview && receipt && <div className="fixed inset-0 z-50 flex items-end justify-center bg-black/60 p-0 sm:items-center sm:p-4" role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget && !busy) setPreview(null); }}><section role="dialog" aria-modal="true" aria-labelledby="allocation-preview-title" className="max-h-[92dvh] w-full overflow-y-auto rounded-t-2xl border bg-[var(--color-surface)] p-4 text-[var(--color-text)] shadow-2xl sm:max-w-3xl sm:rounded-2xl sm:p-6" style={{ borderColor: "var(--color-border)" }}><h2 id="allocation-preview-title" className="text-xl font-black">Review allocation</h2><p className="mt-1 text-sm text-[var(--color-text-secondary)]">Confirming creates financial allocation records and updates invoice payment balances.</p><div className="mt-4 grid gap-3 rounded-xl bg-[var(--color-background)] p-4 text-sm sm:grid-cols-2"><p>Receipt: <strong>{preview.payment.transaction_reference}</strong></p><p>Payer: <strong>{preview.payment.payer || "—"}</strong></p><p>Currency: <strong>{preview.payment.currency}</strong></p><p>Original amount: <strong>{money(preview.payment.currency, preview.payment.original_amount)}</strong></p><p>Previously allocated: <strong>{money(preview.payment.currency, preview.payment.allocated_amount)}</strong></p><p>Available before: <strong>{money(preview.payment.currency, preview.payment.available_amount)}</strong></p></div><div className="mt-4 space-y-3">{preview.invoices.map((item) => <article key={item.commercial_document_id} className="rounded-xl border p-3 text-sm" style={{ borderColor: "var(--color-border)" }}><div className="flex flex-wrap justify-between gap-2"><strong>{item.document_number}</strong><strong>{money(item.currency, item.proposed_amount)}</strong></div><p className="mt-1 text-[var(--color-text-secondary)]">Recipient: {item.organisation || item.customer || "—"} · Invoice total {money(item.currency, item.invoice_total)} · Previously allocated {money(item.currency, item.allocated_amount)}</p><p className="mt-1">Resulting balance <strong>{money(item.currency, item.resulting_balance)}</strong></p></article>)}</div><div className="mt-4 flex flex-wrap justify-between gap-3 rounded-xl bg-[var(--color-background)] p-4 text-sm"><p>Total to allocate: <strong>{money(preview.payment.currency, preview.proposed_total)}</strong></p><p>Receipt remaining: <strong>{money(preview.payment.currency, preview.remaining_unallocated)}</strong></p></div><div className="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"><button type="button" disabled={busy} onClick={() => setPreview(null)} className="min-h-11 rounded-xl border px-4 font-semibold" style={{ borderColor: "var(--color-border)" }}>Cancel</button><button type="button" disabled={busy} onClick={() => void confirmAllocation()} className="min-h-11 rounded-xl bg-[var(--color-accent)] px-4 font-bold text-white disabled:opacity-50">{busy ? "Recording…" : "Confirm Allocation"}</button></div></section></div>}
    {reverseTarget && <div className="fixed inset-0 z-50 flex items-end justify-center bg-black/60 p-0 sm:items-center sm:p-4"><section role="dialog" aria-modal="true" aria-labelledby="allocation-reversal-title" className="w-full rounded-t-2xl border bg-[var(--color-surface)] p-4 text-[var(--color-text)] shadow-2xl sm:max-w-xl sm:rounded-2xl sm:p-6" style={{ borderColor: "var(--color-border)" }}><h2 id="allocation-reversal-title" className="text-xl font-black">{confirmReverse ? "Confirm allocation reversal" : "Reverse allocation"}</h2>{!confirmReverse ? <><p className="mt-2 text-sm text-[var(--color-text-secondary)]">{reverseTarget.documentNumber} · {money(receipt?.currency || "", reverseTarget.amount)}</p><label className="mt-4 block text-sm font-semibold">Reason (required)<textarea className={`${input} mt-1 min-h-24 py-3`} value={reverseReason} onChange={(event) => setReverseReason(event.target.value)} maxLength={1000} required /></label><div className="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"><button type="button" onClick={() => setReverseTarget(null)} className="min-h-11 rounded-xl border px-4 font-semibold" style={{ borderColor: "var(--color-border)" }}>Cancel</button><button type="button" disabled={reverseReason.trim().length < 3} onClick={() => setConfirmReverse(true)} className="min-h-11 rounded-xl bg-[var(--color-accent)] px-4 font-bold text-white disabled:opacity-50">Review reversal</button></div></> : <><p className="mt-3 rounded-xl bg-[var(--color-background)] p-4 text-sm">This is a reversal, not a refund. It preserves the original allocation, increases the invoice outstanding balance, and restores the same amount to the receipt’s unallocated funds.</p><p className="mt-3 text-sm"><strong>Reason:</strong> {reverseReason}</p><div className="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"><button type="button" disabled={busy} onClick={() => setConfirmReverse(false)} className="min-h-11 rounded-xl border px-4 font-semibold" style={{ borderColor: "var(--color-border)" }}>Back</button><button type="button" disabled={busy} onClick={() => void confirmReversal()} className="min-h-11 rounded-xl bg-[var(--color-danger)] px-4 font-bold text-white disabled:opacity-50">{busy ? "Reversing…" : "Confirm Reversal"}</button></div></>}</section></div>}
  </div>;
}
