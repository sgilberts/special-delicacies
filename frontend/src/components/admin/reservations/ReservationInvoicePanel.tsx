import { useCallback, useEffect, useMemo, useState } from "react";
import { FileText, LoaderCircle, Plus, RefreshCw, Send, Trash2 } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { formatTimestamp } from "@/lib/reservationDetail";
import { buttonSecondary, ErrorBanner, StatusPill } from "@/components/inventory/InventoryUi";
import type { ReservationInvoice, ReservationRecord } from "@/types/reservations";

interface FinancialHistoryEntry {
  event: string;
  actor: { type: string; name: string | null; id?: number | null };
  timestamp: string | null;
  reference: string | null;
  amount: string | null;
  status: string | null;
  notes: string | null;
}

interface InvoiceResponse {
  invoice: ReservationInvoice | null;
  history: FinancialHistoryEntry[];
}

interface LineDraft {
  description: string;
  quantity: string;
  unit_price: string;
  detail: string;
}

function emptyLine(): LineDraft {
  return { description: "", quantity: "1", unit_price: "", detail: "" };
}

function historyLabel(event: string): string {
  const labels: Record<string, string> = {
    created: "Invoice created",
    updated: "Draft revised",
    reservation_invoice_prepared: "Invoice prepared",
    issued: "Invoice sent",
    accepted: "Customer accepted",
    voided: "Invoice voided",
    cancelled: "Invoice cancelled",
    payment_initiated: "Payment initiated",
    payment_verified: "Payment verified",
    payment_allocated: "Payment applied",
    payment_failed: "Payment failed",
    payment_cancelled: "Payment cancelled",
    invoice_sent: "Invoice sent",
    invoice_accepted: "Invoice accepted",
    invoice_payment_received: "Payment received",
    invoice_paid: "Invoice paid in full",
    confirmed: "Reservation confirmed",
    completed: "Reservation completed",
    deposit_verified: "Deposit verified",
  };
  return labels[event] ?? event.replace(/[._]/g, " ").replace(/\b\w/g, (letter) => letter.toUpperCase());
}

function paymentTone(state: string) {
  if (state === "fully_paid") return "success" as const;
  if (state === "partially_paid") return "warning" as const;
  return "neutral" as const;
}

/**
 * Reservation invoice preparation, delivery and financial history inside the
 * existing staff reservation detail modal. Amounts are calculated by the API;
 * this form only submits line items, the minimum percentage and the notice.
 */
export default function ReservationInvoicePanel({
  reservation,
  onChanged,
}: {
  reservation: ReservationRecord;
  onChanged?: () => void;
}) {
  const { user } = useAuth();
  const has = (permission: string) => user?.roles?.includes("super-admin") || user?.permissions?.includes(permission);
  const canManage = has("commercial_documents.manage");
  const canSend = has("commercial_documents.issue");
  const canVoid = has("commercial_documents.void");

  const [data, setData] = useState<InvoiceResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [editing, setEditing] = useState(false);
  const [lines, setLines] = useState<LineDraft[]>([emptyLine()]);
  const [minimum, setMinimum] = useState("50.00");
  const [discount, setDiscount] = useState("0.00");
  const [noticeText, setNoticeText] = useState("");
  const [terms, setTerms] = useState("");
  const [notes, setNotes] = useState("");
  const [voidReason, setVoidReason] = useState("");
  const [showVoid, setShowVoid] = useState(false);

  const invoice = data?.invoice ?? null;
  const currency = invoice?.currency ?? reservation.financials?.currency ?? "GHS";

  const hydrateDraft = useCallback((next: ReservationInvoice | null) => {
    if (next) {
      setLines(
        next.lines.length
          ? next.lines.map((line) => ({
              description: line.description,
              quantity: line.quantity,
              unit_price: line.unit_price,
              detail: line.detail ?? "",
            }))
          : [emptyLine()],
      );
      setMinimum(next.minimum_payment_percentage ?? "50.00");
      setNoticeText(next.non_refundable_notice ?? "");
      setTerms(next.terms ?? "");
      setNotes(next.notes ?? "");
      return;
    }
    setLines([
      {
        description: `${reservation.category.name ?? "Reservation"} — ${reservation.party_size} guest${reservation.party_size === 1 ? "" : "s"}`,
        quantity: "1",
        unit_price: reservation.financials?.price_total ?? "",
        detail: "",
      },
    ]);
    setMinimum("50.00");
    setNoticeText("");
    setTerms("");
    setNotes("");
  }, [reservation]);

  const load = useCallback(async (quiet = false) => {
    if (!quiet) setLoading(true);
    setError("");
    try {
      const response = await api.get<{ data: InvoiceResponse }>(`/admin/reservations/${reservation.id}/invoice`);
      const nextInvoice = response.data.data.invoice;
      setData(response.data.data);
      if (!nextInvoice || nextInvoice.status === "draft") {
        hydrateDraft(nextInvoice);
      }
    } catch (cause) {
      const status = (cause as { response?: { status?: number } })?.response?.status;
      setError(status === 403 ? "You do not have permission to view reservation invoices." : "The invoice could not be loaded.");
    } finally {
      setLoading(false);
    }
  }, [reservation.id, hydrateDraft]);

  useEffect(() => {
    void load();
    // The first load only; subsequent refreshes are explicit.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [reservation.id]);

  const totalPreview = useMemo(
    () =>
      lines.reduce((sum, line) => {
        const quantity = Number(line.quantity);
        const price = Number(line.unit_price);
        return sum + (Number.isFinite(quantity) && Number.isFinite(price) ? quantity * price : 0);
      }, 0),
    [lines],
  );

  const updateLine = (index: number, patch: Partial<LineDraft>) => {
    setLines((current) => current.map((line, position) => (position === index ? { ...line, ...patch } : line)));
  };

  const save = async (send: boolean) => {
    setBusy(true);
    setError("");
    setNotice("");
    try {
      await api.post(`/admin/reservations/${reservation.id}/invoice`, {
        minimum_payment_percentage: minimum,
        non_refundable_notice: noticeText.trim() || null,
        terms: terms.trim() || null,
        notes: notes.trim() || null,
        discount_amount: discount || "0.00",
        lines: lines
          .filter((line) => line.description.trim() && Number(line.quantity) > 0)
          .map((line) => ({
            description: line.description.trim(),
            detail: line.detail.trim() || null,
            quantity: line.quantity,
            unit_price: line.unit_price || "0.00",
            unit_of_measure: "item",
          })),
      });
      if (send) {
        await api.post(`/admin/reservations/${reservation.id}/invoice/send`);
        setNotice("Invoice saved and sent to the customer.");
      } else {
        setNotice("Draft invoice saved.");
      }
      setEditing(false);
      await load(true);
      onChanged?.();
    } catch (cause) {
      const payload = (cause as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response?.data;
      const firstError = payload?.errors ? Object.values(payload.errors)[0]?.[0] : null;
      setError(firstError || payload?.message || "The invoice could not be saved.");
    } finally {
      setBusy(false);
    }
  };

  const voidInvoice = async () => {
    setBusy(true);
    setError("");
    setNotice("");
    try {
      await api.post(`/admin/reservations/${reservation.id}/invoice/void`, { reason: voidReason });
      setShowVoid(false);
      setVoidReason("");
      setNotice("Invoice voided.");
      await load(true);
      onChanged?.();
    } catch (cause) {
      const message = (cause as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(message || "The invoice could not be voided.");
    } finally {
      setBusy(false);
    }
  };

  if (loading) {
    return (
      <div className="flex items-center gap-2 rounded-xl border border-[var(--color-border)] p-3 text-sm text-[var(--color-text-secondary)]">
        <LoaderCircle className="h-4 w-4 animate-spin" /> Loading reservation invoice…
      </div>
    );
  }

  const showForm = !invoice || invoice.status === "draft" || editing;

  return (
    <section className="space-y-3" aria-labelledby="reservation-invoice-heading">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h3 id="reservation-invoice-heading" className="flex items-center gap-1.5 text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
          <FileText className="h-3.5 w-3.5" /> Invoice and payments
        </h3>
        <div className="flex flex-wrap gap-2">
          <button type="button" className={buttonSecondary} onClick={() => void load(true)} disabled={busy}>
            <RefreshCw className="h-4 w-4" /> Refresh
          </button>
          {invoice?.status === "draft" && canManage && !editing && (
            <button type="button" className={buttonSecondary} onClick={() => setEditing(true)}>
              Edit draft
            </button>
          )}
        </div>
      </div>

      {error && <ErrorBanner message={error} />}
      {notice && (
        <p role="status" className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm font-medium text-emerald-700 dark:text-emerald-300">
          {notice}
        </p>
      )}

      {!invoice && !canManage && (
        <p className="rounded-xl border border-dashed border-[var(--color-border)] p-3 text-sm text-[var(--color-text-secondary)]">
          No invoice has been prepared for this reservation.
        </p>
      )}

      {showForm && canManage && (
        <div className="space-y-3 rounded-xl border border-[var(--color-border)] p-3">
          <p className="text-sm font-bold text-[var(--color-text)]">
            {invoice ? "Draft invoice" : "Prepare invoice"}
          </p>
          <div className="space-y-2">
            {lines.map((line, index) => (
              <div key={index} className="grid gap-2 sm:grid-cols-[minmax(0,1fr)_90px_120px_auto]">
                <input
                  aria-label={`Line ${index + 1} description`}
                  value={line.description}
                  onChange={(event) => updateLine(index, { description: event.target.value })}
                  placeholder="Description"
                  className="min-h-10 rounded-lg border bg-[var(--color-input-background)] px-3 text-sm"
                  style={{ borderColor: "var(--color-border)" }}
                />
                <input
                  aria-label={`Line ${index + 1} quantity`}
                  type="number"
                  min="0.001"
                  step="0.001"
                  value={line.quantity}
                  onChange={(event) => updateLine(index, { quantity: event.target.value })}
                  className="min-h-10 rounded-lg border bg-[var(--color-input-background)] px-3 text-sm"
                  style={{ borderColor: "var(--color-border)" }}
                />
                <input
                  aria-label={`Line ${index + 1} unit price`}
                  type="number"
                  min="0"
                  step="0.01"
                  value={line.unit_price}
                  onChange={(event) => updateLine(index, { unit_price: event.target.value })}
                  placeholder="Unit price"
                  className="min-h-10 rounded-lg border bg-[var(--color-input-background)] px-3 text-sm"
                  style={{ borderColor: "var(--color-border)" }}
                />
                <button
                  type="button"
                  aria-label={`Remove line ${index + 1}`}
                  onClick={() => setLines((current) => (current.length > 1 ? current.filter((_, position) => position !== index) : current))}
                  className={buttonSecondary}
                >
                  <Trash2 className="h-4 w-4" />
                </button>
              </div>
            ))}
            <button type="button" className={buttonSecondary} onClick={() => setLines((current) => [...current, emptyLine()])}>
              <Plus className="h-4 w-4" /> Add line
            </button>
          </div>

          <div className="grid gap-2 sm:grid-cols-2">
            <label className="text-xs font-bold text-[var(--color-text-secondary)]">
              Minimum confirmation payment (%)
              <input
                type="number"
                min="0.01"
                max="100"
                step="0.01"
                value={minimum}
                onChange={(event) => setMinimum(event.target.value)}
                className="mt-1 min-h-10 w-full rounded-lg border bg-[var(--color-input-background)] px-3 text-sm text-[var(--color-text)]"
                style={{ borderColor: "var(--color-border)" }}
              />
            </label>
            <label className="text-xs font-bold text-[var(--color-text-secondary)]">
              Document discount ({currency})
              <input
                type="number"
                min="0"
                step="0.01"
                value={discount}
                onChange={(event) => setDiscount(event.target.value)}
                className="mt-1 min-h-10 w-full rounded-lg border bg-[var(--color-input-background)] px-3 text-sm text-[var(--color-text)]"
                style={{ borderColor: "var(--color-border)" }}
              />
            </label>
          </div>

          <label className="block text-xs font-bold text-[var(--color-text-secondary)]">
            Non-refundable confirmation-payment notice (owner-approved wording)
            <textarea
              rows={2}
              value={noticeText}
              onChange={(event) => setNoticeText(event.target.value)}
              placeholder="Leave blank when no approved wording exists."
              className="mt-1 w-full rounded-lg border bg-[var(--color-input-background)] p-3 text-sm font-normal text-[var(--color-text)]"
              style={{ borderColor: "var(--color-border)" }}
            />
          </label>
          <div className="grid gap-2 sm:grid-cols-2">
            <label className="text-xs font-bold text-[var(--color-text-secondary)]">
              Terms
              <textarea
                rows={2}
                value={terms}
                onChange={(event) => setTerms(event.target.value)}
                className="mt-1 w-full rounded-lg border bg-[var(--color-input-background)] p-3 text-sm font-normal text-[var(--color-text)]"
                style={{ borderColor: "var(--color-border)" }}
              />
            </label>
            <label className="text-xs font-bold text-[var(--color-text-secondary)]">
              Notes
              <textarea
                rows={2}
                value={notes}
                onChange={(event) => setNotes(event.target.value)}
                className="mt-1 w-full rounded-lg border bg-[var(--color-input-background)] p-3 text-sm font-normal text-[var(--color-text)]"
                style={{ borderColor: "var(--color-border)" }}
              />
            </label>
          </div>

          <p className="text-xs text-[var(--color-text-secondary)]">
            Lines total {currency} {totalPreview.toFixed(2)} before discount. The server recalculates and freezes the final total.
          </p>

          <div className="flex flex-wrap gap-2">
            <button type="button" disabled={busy} onClick={() => void save(false)} className={buttonSecondary}>
              {busy ? <LoaderCircle className="h-4 w-4 animate-spin" /> : null} Save draft
            </button>
            {canSend && (
              <button
                type="button"
                disabled={busy}
                onClick={() => void save(true)}
                className="inline-flex min-h-10 items-center gap-2 rounded-xl bg-[var(--color-accent)] px-4 text-sm font-bold text-white disabled:opacity-50"
              >
                <Send className="h-4 w-4" /> Save and send
              </button>
            )}
          </div>
        </div>
      )}

      {invoice && invoice.status !== "draft" && (
        <div className="space-y-3 rounded-xl border border-[var(--color-border)] p-3">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <div>
              <p className="font-mono text-sm font-bold text-[var(--color-text)]">{invoice.document_number}</p>
              <p className="text-[11px] text-[var(--color-text-secondary)]">
                Issued {invoice.issue_date ? new Date(invoice.issue_date).toLocaleDateString() : "—"}
                {invoice.accepted_at ? ` · Accepted ${formatTimestamp(invoice.accepted_at)}` : " · Not accepted"}
              </p>
            </div>
            <StatusPill label={invoice.payment_state.replace(/_/g, " ")} tone={paymentTone(invoice.payment_state)} />
          </div>

          <dl className="grid grid-cols-2 gap-2 text-sm">
            <div className="rounded-lg border border-[var(--color-border)] p-2">
              <dt className="text-[10px] uppercase text-[var(--color-text-secondary)]">Total</dt>
              <dd className="font-bold tabular-nums text-[var(--color-text)]">{currency} {invoice.total}</dd>
            </div>
            <div className="rounded-lg border border-[var(--color-border)] p-2">
              <dt className="text-[10px] uppercase text-[var(--color-text-secondary)]">Minimum</dt>
              <dd className="font-bold tabular-nums text-[var(--color-text)]">{currency} {invoice.minimum_payment_amount}</dd>
            </div>
            <div className="rounded-lg border border-[var(--color-border)] p-2">
              <dt className="text-[10px] uppercase text-[var(--color-text-secondary)]">Paid</dt>
              <dd className="font-bold tabular-nums text-[var(--color-text)]">{currency} {invoice.paid_amount}</dd>
            </div>
            <div className="rounded-lg border border-[var(--color-border)] p-2">
              <dt className="text-[10px] uppercase text-[var(--color-text-secondary)]">Outstanding</dt>
              <dd className="font-bold tabular-nums text-[var(--color-text)]">{currency} {invoice.outstanding_amount}</dd>
            </div>
          </dl>

          <ul className="space-y-1 text-sm">
            {invoice.lines.map((line) => (
              <li key={line.id} className="flex justify-between gap-2">
                <span className="text-[var(--color-text)]">{line.description} × {line.quantity}</span>
                <span className="tabular-nums font-semibold text-[var(--color-text)]">{currency} {line.line_total}</span>
              </li>
            ))}
          </ul>

          <div className="flex flex-wrap gap-2">
            {invoice.status === "issued" && canVoid && !showVoid && (
              <button type="button" className={buttonSecondary} onClick={() => setShowVoid(true)}>
                Void invoice
              </button>
            )}
            {showVoid && (
              <div className="flex w-full flex-wrap items-end gap-2">
                <label className="min-w-[200px] flex-1 text-xs font-bold text-[var(--color-text-secondary)]">
                  Void reason
                  <input
                    value={voidReason}
                    onChange={(event) => setVoidReason(event.target.value)}
                    className="mt-1 min-h-10 w-full rounded-lg border bg-[var(--color-input-background)] px-3 text-sm text-[var(--color-text)]"
                    style={{ borderColor: "var(--color-border)" }}
                  />
                </label>
                <button type="button" disabled={busy || voidReason.trim().length < 3} onClick={() => void voidInvoice()} className={buttonSecondary}>
                  Confirm void
                </button>
              </div>
            )}
          </div>
        </div>
      )}

      {(data?.history.length ?? 0) > 0 && (
        <div className="space-y-2">
          <h4 className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Financial history</h4>
          <ol className="space-y-2">
            {data?.history.map((entry, index) => (
              <li key={`${entry.event}-${entry.timestamp ?? "unknown"}-${index}`} className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3">
                <div className="flex flex-wrap items-center justify-between gap-1.5">
                  <p className="text-sm font-bold text-[var(--color-text)]">{historyLabel(entry.event)}</p>
                  <span className="text-[11px] text-[var(--color-text-secondary)]">{formatTimestamp(entry.timestamp)}</span>
                </div>
                <p className="text-[11px] font-semibold text-[var(--color-text-secondary)]">
                  {entry.actor.type === "staff" ? entry.actor.name || "Staff" : entry.actor.type === "customer" ? entry.actor.name || "Customer" : "System"}
                  {entry.reference ? ` · ${entry.reference}` : ""}
                </p>
                {entry.amount && <p className="mt-0.5 text-xs font-semibold tabular-nums text-[var(--color-text)]">{currency} {entry.amount}</p>}
                {entry.notes && <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{entry.notes}</p>}
              </li>
            ))}
          </ol>
        </div>
      )}
    </section>
  );
}
