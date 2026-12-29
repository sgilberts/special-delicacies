import { useCallback, useEffect, useState } from "react";
import api from "@/lib/api";
import echo from "@/lib/echo";
import { useAuth } from "@/app/providers/useAuth";
import StaffDepositPanel from "@/components/admin/StaffDepositPanel";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { globalLoadErrorVisible, httpStatusOf, sectionFailureState, showsEmptyState, type SectionLoadState } from "@/lib/sectionLoad";

type Receipt = { id: number; reference: string; payer: { type: string; id: number; name: string }; amount: string; currency: string; intent: "deposit" | "advance" | null; reason: string | null; unallocated_amount: string; verified_at: string; received_at: string };
type Invoice = { id: number; document_number: string; payer: { type: string; id: number; name: string }; currency: string; total: string; payment_summary: { outstanding_balance: string; credit_applied_amount: string } };
type Balance = { payer: { type: string; id: number; name: string }; currency: string; available_balance: string };
type LedgerEntry = { id: number; type: string; amount: string; currency: string; reference: string; reason: string; source_reference: string | null; invoice_number: string | null; actor: string; created_at: string; credit_balance_after: string };
type Response<T> = { data: T[] };

type SectionKey = "receipts" | "invoices" | "balances" | "ledger";
const INITIAL_SECTION_STATES: Record<SectionKey, SectionLoadState> = { receipts: "loading", invoices: "loading", balances: "loading", ledger: "loading" };

const newReference = (prefix: string) => `${prefix}-${crypto.randomUUID()}`;

const ledgerOperationLabel = (type: string): string => {
  if (type === "designation") return "Credit designated";
  if (type === "credit_note_credit") return "Credit note applied";
  if (type === "reversal") return "Credit reversed";
  return "Credit applied";
};

/** Per-section notice: access denied, load failure or empty state, never a silent blank. */
function SectionNotice({ state, empty, onRetry }: { state: SectionLoadState; empty: string; onRetry: () => void }) {
  if (showsEmptyState(state)) return <p className="text-sm text-[var(--color-text-secondary)]">{empty}</p>;
  if (state === "forbidden") return <p role="alert" className="text-sm text-[var(--color-danger)]">You do not have permission to view this section.</p>;
  if (state === "error") return <p role="alert" className="text-sm text-[var(--color-danger)]">This section could not be loaded. <button type="button" onClick={onRetry} className="ml-1 underline">Retry</button></p>;
  return <p role="status" className="text-sm text-[var(--color-text-secondary)]">Loading…</p>;
}

export default function AdminCustomerCreditPage() {
  const { user } = useAuth();
  const isSuperAdmin = user?.roles?.includes("super-admin") ?? false;
  const permissions = user?.permissions ?? [];
  const canViewDeposits = isSuperAdmin || permissions.includes("financials.deposits.view") || permissions.includes("financials.deposits.manage");
  const canManageDeposits = isSuperAdmin || permissions.includes("financials.deposits.manage");
  const canViewCredit = isSuperAdmin || permissions.includes("financials.customer_credit.view") || permissions.includes("financials.customer_credit.manage");
  const canManageCredit = isSuperAdmin || permissions.includes("financials.customer_credit.manage");
  const [receipts, setReceipts] = useState<Receipt[]>([]);
  const [invoices, setInvoices] = useState<Invoice[]>([]);
  const [balances, setBalances] = useState<Balance[]>([]);
  const [ledger, setLedger] = useState<LedgerEntry[]>([]);
  const [sectionStates, setSectionStates] = useState<Record<SectionKey, SectionLoadState>>(INITIAL_SECTION_STATES);
  const [selectedReceipt, setSelectedReceipt] = useState<number | null>(null);
  const [intent, setIntent] = useState<"deposit" | "advance">("advance");
  const [receiptReason, setReceiptReason] = useState("");
  const [designationAmount, setDesignationAmount] = useState("");
  const [designationReason, setDesignationReason] = useState("");
  const [selectedInvoice, setSelectedInvoice] = useState<number | null>(null);
  const [applicationAmount, setApplicationAmount] = useState("");
  const [applicationReason, setApplicationReason] = useState("");
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  const refresh = useCallback(async () => {
    setError("");
    // Each section loads independently: one denied or failing request must never
    // hide the sections that did load, nor present them as empty.
    const jobs: Array<{ key: SectionKey; request: Promise<{ data: Response<unknown> }> | null }> = [
      { key: "receipts", request: canViewDeposits ? api.get<Response<Receipt>>("/admin/customer-credit/receipts") : null },
      { key: "invoices", request: canViewCredit ? api.get<Response<Invoice>>("/admin/customer-credit/invoices") : null },
      { key: "balances", request: canViewCredit ? api.get<Response<Balance>>("/admin/customer-credit/balances") : null },
      { key: "ledger", request: canViewCredit ? api.get<Response<LedgerEntry>>("/admin/customer-credit/ledger", { params: { per_page: 50 } }) : null },
    ];
    const results = await Promise.allSettled(jobs.map((job) => job.request ?? Promise.resolve(null)));
    const next: Record<SectionKey, SectionLoadState> = { ...INITIAL_SECTION_STATES };
    const apply: Record<SectionKey, (data: unknown[]) => void> = {
      receipts: (data) => setReceipts(data as Receipt[]),
      invoices: (data) => setInvoices(data as Invoice[]),
      balances: (data) => setBalances(data as Balance[]),
      ledger: (data) => setLedger(data as LedgerEntry[]),
    };
    const outcomes: Array<{ requested: boolean; state: SectionLoadState }> = [];
    results.forEach((result, index) => {
      const { key, request } = jobs[index];
      if (!request) { next[key] = "ready"; outcomes.push({ requested: false, state: next[key] }); return; }
      if (result.status === "fulfilled") {
        apply[key]((result.value as { data?: { data?: unknown[] } } | null)?.data?.data ?? []);
        next[key] = "ready";
        outcomes.push({ requested: true, state: next[key] });
        return;
      }
      next[key] = sectionFailureState(result.reason);
      outcomes.push({ requested: true, state: next[key] });
      // Diagnostics only: the section and HTTP status, never financial payloads.
      console.error(`[customer-credit] ${key} could not be loaded`, { state: next[key], status: httpStatusOf(result.reason) ?? "network" });
    });
    setSectionStates(next);
    if (globalLoadErrorVisible(outcomes)) setError("Credit and deposit information could not be loaded.");
  }, [canViewCredit, canViewDeposits]);

  useEffect(() => { void refresh(); }, [refresh]);

  // Re-read only the two collections a committed payment actually changes. The
  // invoice register is patched from the event itself, so the page, its search
  // state and the selected record all survive an update from another session.
  const refreshCreditCollections = useCallback(async () => {
    if (!canViewCredit) return;
    const [balancesResponse, ledgerResponse] = await Promise.all([
      api.get<Response<Balance>>("/admin/customer-credit/balances").catch(() => null),
      api.get<Response<LedgerEntry>>("/admin/customer-credit/ledger", { params: { per_page: 50 } }).catch(() => null),
    ]);
    if (balancesResponse) setBalances(balancesResponse.data.data);
    if (ledgerResponse) setLedger(ledgerResponse.data.data);
  }, [canViewCredit]);

  useEffect(() => {
    const channel = echo.private("financials");
    const onDocument = (payload: { document?: { id: number; payment_state: string; settled_amount: string; outstanding_balance: string } }) => {
      const incoming = payload.document;
      if (!incoming) return;
      setInvoices((current) => current.map((item) => (item.id === incoming.id
        ? { ...item, payment_summary: { ...item.payment_summary, outstanding_balance: incoming.outstanding_balance } }
        : item)));
      void refreshCreditCollections();
    };
    channel.listen(".document.updated", onDocument);
    return () => { channel.stopListening(".document.updated", onDocument); echo.leave("financials"); };
  }, [refreshCreditCollections]);

  async function mutate(path: string, payload: Record<string, unknown>, confirmation: string) {
    if (!window.confirm(confirmation)) return;
    setBusy(true); setError(""); setMessage("");
    try {
      const response = await api.post<{ data?: { entry_type?: string; amount?: string; currency?: string; payer?: { name: string }; payment_unallocated_before?: string; payment_unallocated_after?: string; credit_balance_before?: string; credit_balance_after?: string; invoice_outstanding_before?: string; invoice_outstanding_after?: string } }>(path, payload);
      const result = response.data.data;
      if (result?.entry_type === "designation") setMessage(`Credit recorded for ${result.payer?.name ?? "payer"}: ${result.currency} ${result.amount}. Receipt available balance ${result.payment_unallocated_before} → ${result.payment_unallocated_after}; credit balance ${result.credit_balance_before} → ${result.credit_balance_after}.`);
      else if (result?.entry_type === "application") setMessage(`Credit applied for ${result.payer?.name ?? "payer"}: ${result.currency} ${result.amount}. Available credit ${result.credit_balance_before} → ${result.credit_balance_after}; invoice outstanding ${result.invoice_outstanding_before} → ${result.invoice_outstanding_after}.`);
      else setMessage("Financial operation recorded.");
      await refresh();
    }
    catch (cause) {
      const response = (cause as { response?: { data?: { message?: string } } }).response;
      setError(response?.data?.message ?? "The operation was rejected. Review the current balances and try again.");
    } finally { setBusy(false); }
  }

  const retry = () => void refresh();
  const receipt = receipts.find(item => item.id === selectedReceipt);
  const invoice = invoices.find(item => item.id === selectedInvoice);
  const controlClass = "mt-1 min-h-11 w-full rounded-lg border bg-[var(--color-input-background)] px-3 text-sm";

  // Each section loads its whole collection in one request, so both shared
  // tables sort and page the loaded rows in the browser; the API calls, their
  // per_page values and the per-section access states are unchanged.
  const receiptsError = sectionStates.receipts === "forbidden"
    ? "You do not have permission to view this section."
    : sectionStates.receipts === "error" ? "This section could not be loaded." : "";
  const ledgerError = sectionStates.ledger === "forbidden"
    ? "You do not have permission to view this section."
    : sectionStates.ledger === "error" ? "This section could not be loaded." : "";

  const receiptColumns: DataTableColumn<Receipt>[] = [
    {
      key: "receipt",
      label: "Receipt",
      cardTitle: true,
      sortValue: (item) => item.reference,
      sortType: "reference",
      render: (item) => <>
        <span className="font-semibold">{item.reference}</span>
        <small className="block font-normal text-[var(--color-text-secondary)]">{item.currency} {item.amount}</small>
      </>,
    },
    {
      key: "payer",
      label: "Payer",
      sortValue: (item) => item.payer.name,
      sortType: "text",
      render: (item) => <>
        {item.payer.name}
        <small className="block text-[var(--color-text-secondary)]">{item.payer.type}</small>
      </>,
    },
    {
      key: "intent",
      label: "Intent",
      sortValue: (item) => (item.intent ? `${item.intent}: ${item.reason}` : "Not classified"),
      sortType: "text",
      render: (item) => (item.intent ? `${item.intent}: ${item.reason}` : "Not classified"),
    },
    {
      key: "available",
      label: "Available",
      align: "right",
      sortValue: (item) => item.unallocated_amount,
      sortType: "currency",
      render: (item) => <span className="font-semibold">{item.currency} {item.unallocated_amount}</span>,
    },
    {
      key: "verified",
      label: "Verified",
      sortValue: (item) => item.verified_at,
      sortType: "date",
      render: (item) => new Date(item.verified_at).toLocaleString(),
    },
    {
      key: "actions",
      label: "Actions",
      cardActions: true,
      render: (item) => (canManageDeposits ? <Tooltip label="Select this receipt to classify or designate credit">
        <button type="button" onClick={() => { setSelectedReceipt(item.id); setDesignationAmount(item.unallocated_amount); }} className="min-h-9 rounded-lg border px-3 font-semibold" style={{ borderColor: "var(--color-border)" }}>Select</button>
      </Tooltip> : null),
    },
  ];

  const ledgerColumns: DataTableColumn<LedgerEntry>[] = [
    {
      key: "date",
      label: "Date",
      sortValue: (entry) => entry.created_at,
      sortType: "date",
      render: (entry) => new Date(entry.created_at).toLocaleString(),
    },
    {
      key: "operation",
      label: "Operation",
      sortValue: (entry) => ledgerOperationLabel(entry.type),
      sortType: "text",
      render: (entry) => `${ledgerOperationLabel(entry.type)} · ${entry.currency} ${entry.amount}`,
    },
    {
      key: "reference",
      label: "Reference",
      sortValue: (entry) => entry.source_reference ?? entry.invoice_number ?? entry.reference,
      sortType: "reference",
      render: (entry) => entry.source_reference ?? entry.invoice_number ?? entry.reference,
    },
    {
      key: "reason",
      label: "Reason",
      sortValue: (entry) => entry.reason,
      sortType: "text",
      render: (entry) => entry.reason,
    },
    {
      key: "actor",
      label: "Actor",
      sortValue: (entry) => entry.actor,
      sortType: "text",
      render: (entry) => entry.actor,
    },
    {
      key: "balance",
      label: "Balance after",
      align: "right",
      sortValue: (entry) => entry.credit_balance_after,
      sortType: "currency",
      render: (entry) => <span className="font-semibold">{entry.currency} {entry.credit_balance_after}</span>,
    },
  ];

  return <div className="mx-auto max-w-7xl space-y-6">
    <header><p className="text-xs font-bold uppercase tracking-[.18em] text-[var(--color-accent)]">Stage 4B · Finance</p><h1 className="mt-1 text-2xl font-black">Deposits and customer credit</h1><p className="mt-1 text-sm text-[var(--color-text-secondary)]">Only verified, unallocated invoice receipts are eligible. Every designation and application is recorded in the credit ledger.</p></header>
    {message && <p role="status" className="rounded-xl bg-[var(--color-success)]/10 p-3 text-sm">{message}</p>}
    {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-3 text-sm text-[var(--color-danger)]">{error} <button type="button" onClick={retry} className="ml-1 underline">Retry</button></p>}

    {canViewDeposits && <StaffDepositPanel canManage={canManageDeposits} />}

    {canViewDeposits && <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
      <h2 className="text-lg font-bold">Eligible unallocated receipts</h2>
      <div className="mt-3">
        <DataTable
          columns={receiptColumns}
          rows={receipts}
          rowKey={(item) => item.id}
          caption="Eligible unallocated receipts"
          loading={sectionStates.receipts === "loading"}
          error={receiptsError}
          emptyLabel="No eligible unallocated receipts."
          footer={sectionStates.receipts === "error" ? <p className="text-sm text-[var(--color-text-secondary)]">
            <Tooltip label="Retry loading eligible receipts"><button type="button" onClick={retry} className="underline">Retry</button></Tooltip>
          </p> : undefined}
        />
      </div>
    </section>}

    {receipt && canManageDeposits && <section className="grid gap-5 rounded-2xl border bg-[var(--color-surface)] p-5 lg:grid-cols-2" style={{ borderColor: "var(--color-border)" }}>
      <div><h2 className="text-lg font-bold">Classify receipt intent</h2><p className="mt-1 text-sm text-[var(--color-text-secondary)]">{receipt.reference} · {receipt.payer.name} · {receipt.currency} {receipt.unallocated_amount} available</p>
        {!receipt.intent ? <div className="mt-3 space-y-3"><label className="block text-sm font-semibold">Receipt intent<select value={intent} onChange={e => setIntent(e.target.value as "deposit" | "advance")} className={controlClass}><option value="advance">Advance payment</option><option value="deposit">Deposit</option></select></label><label className="block text-sm font-semibold">Reason or business reference<input value={receiptReason} onChange={e => setReceiptReason(e.target.value)} className={controlClass} maxLength={1000} /></label><button type="button" disabled={busy || receiptReason.trim().length < 3} onClick={() => void mutate(`/admin/customer-credit/receipts/${receipt.id}/intent`, { intent, operation_reference: newReference("receipt-intent"), reason: receiptReason }, `Classify ${receipt.reference} as ${intent} for ${receipt.payer.name}?`)} className="min-h-10 rounded-lg bg-[var(--color-accent)] px-4 font-semibold text-white disabled:opacity-50">Confirm intent</button></div> : <p className="mt-3 text-sm">Already classified as <strong>{receipt.intent}</strong>. This classification is retained in the audit history.</p>}
      </div>
      {canManageCredit && <div><h2 className="text-lg font-bold">Designate credit</h2>{receipt.intent ? <div className="mt-3 space-y-3"><label className="block text-sm font-semibold">Amount ({receipt.currency})<input type="number" inputMode="decimal" min="0.01" max={receipt.unallocated_amount} step="0.01" value={designationAmount} onChange={e => setDesignationAmount(e.target.value)} className={controlClass} /></label><label className="block text-sm font-semibold">Reason<input value={designationReason} onChange={e => setDesignationReason(e.target.value)} className={controlClass} maxLength={1000} /></label><button type="button" disabled={busy || Number(designationAmount) <= 0 || designationReason.trim().length < 3} onClick={() => void mutate("/admin/customer-credit/designations", { payment_transaction_id: receipt.id, amount: designationAmount, operation_reference: newReference("credit-designation"), reason: designationReason }, `Designate ${receipt.currency} ${designationAmount} from ${receipt.reference} as credit owned by ${receipt.payer.name}?`)} className="min-h-10 rounded-lg bg-[var(--color-accent)] px-4 font-semibold text-white disabled:opacity-50">Confirm credit designation</button></div> : <p className="mt-3 text-sm text-[var(--color-text-secondary)]">Classify the receipt first. Credit belongs to the receipt payer.</p>}</div>}
    </section>}

    {canViewCredit && <section className="grid gap-6 lg:grid-cols-2">
      <div className="rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}><h2 className="text-lg font-bold">Available balances</h2><div className="mt-3 space-y-2">{balances.map((item) => <div key={`${item.payer.type}-${item.payer.id}-${item.currency}`} className="flex justify-between gap-3 rounded-lg border p-3 text-sm" style={{ borderColor: "var(--color-border)" }}><span>{item.payer.name}<small className="block text-[var(--color-text-secondary)]">{item.payer.type}</small></span><strong>{item.currency} {item.available_balance}</strong></div>)}{(sectionStates.balances !== "ready" || balances.length === 0) && <SectionNotice state={sectionStates.balances} empty="No customer credit balances." onRetry={retry} />}</div></div>
      {canManageCredit && <div className="rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}><h2 className="text-lg font-bold">Apply credit to an issued invoice</h2><div className="mt-3 space-y-3">{sectionStates.invoices !== "ready" && <SectionNotice state={sectionStates.invoices} empty="No issued invoices with an outstanding balance." onRetry={retry} />}<label className="block text-sm font-semibold">Invoice<select value={selectedInvoice ?? ""} onChange={e => setSelectedInvoice(Number(e.target.value) || null)} className={controlClass}><option value="">Choose invoice</option>{invoices.map(item => <option key={item.id} value={item.id}>{item.document_number} · {item.payer.name} · {item.currency} {item.payment_summary.outstanding_balance} outstanding</option>)}</select></label><label className="block text-sm font-semibold">Amount ({invoice?.currency ?? "currency"})<input type="number" inputMode="decimal" min="0.01" max={invoice?.payment_summary.outstanding_balance} step="0.01" value={applicationAmount} onChange={e => setApplicationAmount(e.target.value)} className={controlClass} /></label><label className="block text-sm font-semibold">Reason<input value={applicationReason} onChange={e => setApplicationReason(e.target.value)} className={controlClass} maxLength={1000} /></label><button type="button" disabled={busy || !invoice || Number(applicationAmount) <= 0 || applicationReason.trim().length < 3} onClick={() => invoice && void mutate("/admin/customer-credit/applications", { commercial_document_id: invoice.id, amount: applicationAmount, operation_reference: newReference("credit-application"), reason: applicationReason }, `Apply ${invoice.currency} ${applicationAmount} from ${invoice.payer.name}'s credit to invoice ${invoice.document_number}?`)} className="min-h-10 rounded-lg bg-[var(--color-accent)] px-4 font-semibold text-white disabled:opacity-50">Confirm application</button></div></div>}
    </section>}

    {canViewCredit && <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}><h2 className="text-lg font-bold">Credit ledger history</h2><div className="mt-3"><DataTable
        columns={ledgerColumns}
        rows={ledger}
        rowKey={(entry) => entry.id}
        caption="Credit ledger history"
        loading={sectionStates.ledger === "loading"}
        error={ledgerError}
        emptyLabel="No ledger entries."
        footer={sectionStates.ledger === "error" ? <p className="text-sm text-[var(--color-text-secondary)]">
          <Tooltip label="Retry loading the credit ledger"><button type="button" onClick={retry} className="underline">Retry</button></Tooltip>
        </p> : undefined}
      /></div></section>}
  </div>;
}
