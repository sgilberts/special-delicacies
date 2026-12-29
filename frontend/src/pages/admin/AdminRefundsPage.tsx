import { useCallback, useEffect, useState } from "react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { useConfirm, usePrompt } from "@/components/ui/ConfirmDialog";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { loadAllPages } from "@/lib/loadAllPages";
import { DEFAULT_PAGE_SIZE, serverSortParams, type PageSizeOption, type SortState } from "@/lib/tableModel";
import type { PaginationMeta } from "@/types/api";
import { useFocusHighlight } from "@/hooks/useFocusHighlight";

type Payer = { type: string; id: number; name: string };
type Refund = {
  id: number; refund_reference: string; status: string; amount: string; currency: string; reason: string;
  payer: Payer; payment: { transaction_reference: string; provider: string | null; payment_method: string | null } | null;
  provider: string | null; provider_refund_reference: string | null; verification_reference: string | null;
  requested_by: string | null; requested_at: string; approved_by: string | null; submitted_at: string | null;
  confirmed_at: string | null; failed_at: string | null; failure_reason: string | null; rejection_reason: string | null;
  provider_outcome: string | null; reconciliation_required: boolean;
};
type RefundDetail = Refund & { events: { action: string; actor: string | null; reason: string | null; created_at: string }[]; provider_supports_refunds: boolean; provider_submission_enabled: boolean };
type Payment = { id: number; transaction_reference: string; provider: string | null; payment_method: string | null; amount: string; currency: string; payer: Payer; refundable_amount: string; received_at: string };
type Page<T> = { data: T[]; meta: PaginationMeta };

const EMPTY_META: PaginationMeta = { current_page: 1, last_page: 1, per_page: DEFAULT_PAGE_SIZE, total: 0 };

const LOAD_ERROR = "Refund information could not be loaded.";
const ELIGIBLE_ERROR = "Eligible payments could not be loaded.";

const STATUS_TONE: Record<string, string> = {
  requested: "text-[var(--color-text-secondary)]", approved: "text-[var(--color-accent)]",
  submitting: "text-[var(--color-accent)]", submitted: "text-[var(--color-accent)]", confirmed: "text-[var(--color-success)]",
  rejected: "text-[var(--color-danger)]", failed: "text-[var(--color-danger)]",
};

export default function AdminRefundsPage() {
  const { user } = useAuth();
  const confirm = useConfirm();
  const prompt = usePrompt();
  const isSuperAdmin = user?.roles?.includes("super-admin") ?? false;
  const permissions = user?.permissions ?? [];
  const canView = isSuperAdmin || permissions.some(p => ["financials.refunds.view", "financials.refunds.initiate", "financials.refunds.approve"].includes(p));
  const canInitiate = isSuperAdmin || permissions.includes("financials.refunds.initiate");
  const canApprove = isSuperAdmin || permissions.includes("financials.refunds.approve");

  const [refunds, setRefunds] = useState<Refund[]>([]);
  const focusedRefundId = useFocusHighlight("refund");
  const [payments, setPayments] = useState<Payment[]>([]);
  const [detail, setDetail] = useState<RefundDetail | null>(null);
  const [paymentId, setPaymentId] = useState<number | null>(null);
  const [amount, setAmount] = useState("");
  const [reason, setReason] = useState("");
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const [meta, setMeta] = useState<PaginationMeta>(EMPTY_META);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState<PageSizeOption>(DEFAULT_PAGE_SIZE);
  const [sort, setSort] = useState<SortState>(null);
  const [loading, setLoading] = useState(true);
  const [reloadKey, setReloadKey] = useState(0);
  const [working, setBusy] = useState(false);
  // Row actions stay disabled until the list reflects the last change.
  const busy = working || loading;

  const refresh = useCallback(() => setReloadKey((key) => key + 1), []);

  useEffect(() => {
    if (!canView) return;
    let active = true;
    setLoading(true);
    api.get<Page<Refund>>("/admin/financials/refunds", { params: { page, per_page: pageSize, ...serverSortParams(sort) } })
      .then(({ data }) => {
        if (!active) return;
        // An action can empty the last page; step back to one that still exists.
        if (data.data.length === 0 && page > 1) { setPage(Math.max(1, Math.min(page - 1, data.meta.last_page))); return; }
        setRefunds(data.data);
        setMeta(data.meta);
        setError((current) => (current === LOAD_ERROR ? "" : current));
      })
      .catch(() => { if (active) setError(LOAD_ERROR); })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, [canView, page, pageSize, sort, reloadKey]);

  useEffect(() => {
    if (!canInitiate) return;
    let active = true;
    loadAllPages<Payment>("/admin/financials/refunds/eligible-payments")
      .then((rows) => {
        if (!active) return;
        setPayments(rows);
        setError((current) => (current === ELIGIBLE_ERROR ? "" : current));
      })
      .catch(() => { if (active) setError(ELIGIBLE_ERROR); });
    return () => { active = false; };
  }, [canInitiate, reloadKey]);

  // A notification's contextual action opens the exact refund record.
  useEffect(() => {
    if (!focusedRefundId || !canView) return;
    openDetail(focusedRefundId);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [focusedRefundId, canView]);

  async function run(action: () => Promise<void>, success: string) {
    setBusy(true); setError(""); setMessage("");
    try { await action(); setMessage(success); refresh(); }
    catch (cause) {
      const response = (cause as { response?: { data?: { message?: string } } }).response;
      setError(response?.data?.message ?? "The refund operation was rejected.");
    } finally { setBusy(false); }
  }

  const createRefund = async () => {
    if (!paymentId) { setError("Select an eligible payment first."); return; }
    const payment = payments.find(item => item.id === paymentId);
    const ok = await confirm({
      title: "Request a refund",
      message: `Request a refund of ${payment?.currency ?? ""} ${amount} for payment ${payment?.transaction_reference ?? ""}? No money moves until it is approved, submitted and confirmed.`,
      confirmLabel: "Request refund",
    });
    if (!ok) return;
    void run(async () => {
      await api.post("/admin/financials/refunds", {
        payment_transaction_id: paymentId, amount, reason,
        refund_reference: `refund-${crypto.randomUUID()}`,
      });
      setPaymentId(null); setAmount(""); setReason("");
    }, "Refund request recorded. It now needs a different approver.");
  };

  const openDetail = (id: number) => {
    void run(async () => { const response = await api.get<{ data: RefundDetail }>(`/admin/financials/refunds/${id}`); setDetail(response.data.data); }, "Refund detail loaded.");
  };

  const act = async (refund: Refund, action: "approve" | "reject" | "submit" | "confirm" | "fail") => {
    let payload: Record<string, string> = {};
    const label = `${refund.currency} ${refund.amount} · ${refund.refund_reference}`;
    if (action === "reject" || action === "fail") {
      const entered = await prompt({
        title: action === "reject" ? "Reject refund" : "Mark refund failed",
        message: `Record the reason for ${label}.`,
        label: "Reason",
        confirmLabel: action === "reject" ? "Reject refund" : "Mark failed",
        tone: "danger",
      });
      if (!entered) return;
      payload = { reason: entered };
    }
    if (action === "approve" && !(await confirm({
      title: "Approve refund",
      message: `Approve ${label}? A different staff member must have requested it.`,
      confirmLabel: "Approve",
    }))) return;
    if (action === "submit" && !(await confirm({
      title: "Submit refund",
      message: `Submit ${label}? A provider refund is sent to the payment provider; a manual payout needs independent confirmation with evidence.`,
      confirmLabel: "Submit",
    }))) return;
    if (action === "confirm") {
      const reference = await prompt({
        title: "Confirm refund",
        message: `Enter the payment reference for ${label}.`,
        label: "Payment reference",
        confirmLabel: "Continue",
      });
      if (!reference) return;
      const evidence = await prompt({
        title: "Confirm refund",
        message: `Describe the evidence for ${label}.`,
        label: "Evidence",
        placeholder: "e.g. signed receipt on file",
        confirmLabel: "Continue",
      });
      if (!evidence) return;
      if (!(await confirm({
        title: "Confirm refund",
        message: `Confirm that ${label} was returned to the payer, reference ${reference}? This closes the refund.`,
        confirmLabel: "Confirm refund",
      }))) return;
      payload = { provider_reference: reference, evidence };
    }
    void run(async () => { await api.post(`/admin/financials/refunds/${refund.id}/${action}`, payload); }, `Refund ${action} recorded.`);
  };

  const reconcile = async (refund: Refund) => {
    if (!(await confirm({
      title: "Reconcile refund",
      message: `Ask the provider whether refund ${refund.refund_reference} (${refund.currency} ${refund.amount}) was accepted? No new refund is issued.`,
      confirmLabel: "Check provider",
    }))) return;
    setBusy(true); setError(""); setMessage("");
    try {
      await api.post(`/admin/financials/refunds/${refund.id}/reconcile`);
      setMessage("Provider outcome recorded. The refund now needs independent confirmation.");
      refresh();
    } catch (cause) {
      const response = (cause as { response?: { data?: { message?: string } } }).response;
      const text = response?.data?.message ?? "The refund could not be reconciled.";
      setError(text);
      if (text.includes("confirm_absent")) {
        const confirmed = await confirm({
          title: "No provider refund found",
          message: `The provider has no refund for ${refund.refund_reference}. Confirm that and return the refund to approved?`,
          confirmLabel: "Return to approved",
          tone: "danger",
        });
        if (confirmed) {
          try {
            await api.post(`/admin/financials/refunds/${refund.id}/reconcile`, { confirm_absent: true });
            setError(""); setMessage("Refund returned to approved; it can be corrected and submitted again.");
            refresh();
          } catch (retryCause) {
            const retryResponse = (retryCause as { response?: { data?: { message?: string } } }).response;
            setError(retryResponse?.data?.message ?? "The refund could not be returned to approved.");
          }
        }
      }
    } finally { setBusy(false); }
  };

  const controlClass = "mt-1 min-h-11 w-full rounded-lg border bg-[var(--color-input-background)] px-3 text-sm";
  const selectedPayment = payments.find(p => p.id === paymentId);

  if (!canView) return <p className="p-6 text-sm text-[var(--color-text-secondary)]">You do not have permission to view refunds.</p>;

  // The API sorts and paginates; `sortValue` only marks the headers it accepts as sort keys.
  const columns: DataTableColumn<Refund>[] = [
    {
      key: "reference",
      label: "Reference",
      cardTitle: true,
      sortValue: (refund) => refund.refund_reference,
      render: (refund) => <>
        <span className="font-semibold">{refund.refund_reference}</span>
        <small className="block font-normal text-[var(--color-text-secondary)]">{refund.payment?.transaction_reference}</small>
      </>,
    },
    {
      key: "payer",
      label: "Payer",
      render: (refund) => <>
        {refund.payer.name}
        <small className="block text-[var(--color-text-secondary)]">{refund.reason}</small>
      </>,
    },
    {
      key: "amount",
      label: "Amount",
      align: "right",
      sortValue: (refund) => refund.amount,
      render: (refund) => <span className="font-semibold">{refund.currency} {refund.amount}</span>,
    },
    {
      key: "status",
      label: "Status",
      sortValue: (refund) => refund.status,
      render: (refund) => <span className={`font-semibold ${STATUS_TONE[refund.status] ?? ""}`}>
        {refund.status}
        {refund.status === "submitting" ? <small className="block font-normal text-[var(--color-text-secondary)]">provider outcome unconfirmed</small> : null}
        {refund.failure_reason ? <small className="block font-normal text-[var(--color-danger)]">{refund.failure_reason}</small> : null}
        {refund.rejection_reason ? <small className="block font-normal text-[var(--color-danger)]">{refund.rejection_reason}</small> : null}
      </span>,
    },
    {
      key: "requested",
      label: "Requested",
      sortValue: (refund) => refund.requested_at,
      render: (refund) => <>
        {refund.requested_by ?? "—"}
        <small className="block text-[var(--color-text-secondary)]">{new Date(refund.requested_at).toLocaleString()}</small>
      </>,
    },
    {
      key: "actions",
      label: "Actions",
      cardActions: true,
      render: (refund) => <div className="flex flex-wrap gap-1">
        <Tooltip label="View refund detail">
          <button type="button" onClick={() => openDetail(refund.id)} className="min-h-9 rounded-lg border px-2 font-semibold" style={{ borderColor: "var(--color-border)" }}>View</button>
        </Tooltip>
        {canApprove && refund.status === "requested" && <>
          <Tooltip label="Approve refund">
            <button type="button" disabled={busy} onClick={() => act(refund, "approve")} className="min-h-9 rounded-lg border px-2 font-semibold" style={{ borderColor: "var(--color-border)" }}>Approve</button>
          </Tooltip>
          <Tooltip label="Reject refund">
            <button type="button" disabled={busy} onClick={() => act(refund, "reject")} className="min-h-9 rounded-lg border px-2 font-semibold text-[var(--color-danger)]" style={{ borderColor: "var(--color-border)" }}>Reject</button>
          </Tooltip>
        </>}
        {canApprove && refund.status === "approved" && <>
          <Tooltip label="Submit refund to the payment provider">
            <button type="button" disabled={busy} onClick={() => act(refund, "submit")} className="min-h-9 rounded-lg border px-2 font-semibold" style={{ borderColor: "var(--color-border)" }}>Submit</button>
          </Tooltip>
          <Tooltip label="Reject refund">
            <button type="button" disabled={busy} onClick={() => act(refund, "reject")} className="min-h-9 rounded-lg border px-2 font-semibold text-[var(--color-danger)]" style={{ borderColor: "var(--color-border)" }}>Reject</button>
          </Tooltip>
        </>}
        {canApprove && refund.status === "submitting" && <Tooltip label="Reconcile refund with the provider">
          <button type="button" disabled={busy} onClick={() => void reconcile(refund)} className="min-h-9 rounded-lg border px-2 font-semibold" style={{ borderColor: "var(--color-border)" }}>Reconcile</button>
        </Tooltip>}
        {canApprove && refund.status === "submitted" && <>
          <Tooltip label="Confirm refund returned to the payer">
            <button type="button" disabled={busy} onClick={() => act(refund, "confirm")} className="min-h-9 rounded-lg border px-2 font-semibold" style={{ borderColor: "var(--color-border)" }}>Confirm</button>
          </Tooltip>
          <Tooltip label="Mark refund as failed">
            <button type="button" disabled={busy} onClick={() => act(refund, "fail")} className="min-h-9 rounded-lg border px-2 font-semibold text-[var(--color-danger)]" style={{ borderColor: "var(--color-border)" }}>Mark failed</button>
          </Tooltip>
        </>}
      </div>,
    },
  ];

  return <div className="mx-auto max-w-7xl space-y-6">
    <header>
      <h1 className="text-2xl font-black">Refunds</h1>
      <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Requested → approved → submitted → confirmed. A browser return never confirms a refund; only provider verification or independent evidence does.</p>
    </header>
    {message && <p role="status" className="rounded-xl bg-[var(--color-success)]/10 p-3 text-sm">{message}</p>}
    {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-3 text-sm text-[var(--color-danger)]">{error}</p>}

    {canInitiate && <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
      <h2 className="text-lg font-bold">Request a refund</h2>
      <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Only the receipt’s uncommitted funds are refundable. Allocated or credited funds must be released first.</p>
      <div className="mt-3 grid gap-3 md:grid-cols-3">
        <label className="text-sm">Eligible payment
          <select className={controlClass} value={paymentId ?? ""} onChange={event => { const id = Number(event.target.value) || null; setPaymentId(id); const payment = payments.find(p => p.id === id); setAmount(payment?.refundable_amount ?? ""); }}>
            <option value="">Select a payment…</option>
            {payments.map(payment => <option key={payment.id} value={payment.id}>{payment.transaction_reference} · {payment.payer.name} · {payment.currency} {payment.refundable_amount}</option>)}
          </select>
        </label>
        <label className="text-sm">Amount {selectedPayment ? <span className="text-[var(--color-text-secondary)]">(max {selectedPayment.currency} {selectedPayment.refundable_amount})</span> : null}
          <input className={controlClass} inputMode="decimal" value={amount} onChange={event => setAmount(event.target.value)} />
        </label>
        <label className="text-sm">Reason
          <input className={controlClass} value={reason} onChange={event => setReason(event.target.value)} placeholder="Why is this refund due?" />
        </label>
      </div>
      <button type="button" disabled={busy} onClick={createRefund} className="mt-3 min-h-11 rounded-lg bg-[var(--color-accent)] px-4 font-semibold text-white disabled:opacity-50">Submit refund request</button>
    </section>}

    <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
      <h2 className="text-lg font-bold">Refund requests</h2>
      <div className="mt-3">
        <DataTable
          columns={columns}
          rows={refunds}
          rowKey={(refund) => refund.id}
          caption="Refund requests"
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
          emptyLabel="No refunds recorded."
        />
      </div>
    </section>

    {detail && <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
      <div className="flex items-start justify-between gap-3"><div><h2 className="text-lg font-bold">Refund {detail.refund_reference}</h2><p className="text-sm text-[var(--color-text-secondary)]">{detail.currency} {detail.amount} · {detail.status}</p></div><Tooltip label="Close refund detail"><button type="button" onClick={() => setDetail(null)} className="min-h-9 rounded-lg border px-3 font-semibold" style={{ borderColor: "var(--color-border)" }}>Close</button></Tooltip></div>
      <dl className="mt-3 grid gap-2 text-sm md:grid-cols-2">
        <div><dt className="text-[var(--color-text-secondary)]">Payment</dt><dd>{detail.payment?.transaction_reference ?? "—"} ({detail.payment?.provider ?? "manual"})</dd></div>
        <div><dt className="text-[var(--color-text-secondary)]">Provider reference</dt><dd>{detail.provider_refund_reference ?? detail.verification_reference ?? "—"}</dd></div>
        <div><dt className="text-[var(--color-text-secondary)]">Provider refund API</dt><dd>{detail.provider_submission_enabled ? (detail.provider_supports_refunds ? "Enabled" : "Not supported by provider") : "Manual payout only (owner approval pending)"}</dd></div>
        <div><dt className="text-[var(--color-text-secondary)]">Provider outcome</dt><dd>{detail.provider_outcome ?? "—"}{detail.reconciliation_required ? " · reconcile required" : ""}</dd></div>
      </dl>
      <h3 className="mt-4 font-semibold">Audit history</h3>
      <ul className="mt-2 space-y-1 text-sm">{detail.events.map((event, index) => <li key={`${event.action}-${index}`} className="border-t py-2" style={{ borderColor: "var(--color-border)" }}><span className="font-semibold">{event.action}</span> · {event.actor ?? "System"} · {new Date(event.created_at).toLocaleString()}{event.reason ? <span className="block text-[var(--color-text-secondary)]">{event.reason}</span> : null}</li>)}</ul>
    </section>}
  </div>;
}
