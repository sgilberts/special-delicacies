import { useState } from "react";
import api from "@/lib/api";

export type QuotationLine = { description: string; detail: string | null; quantity: number; unit_price: string };
type DayItem = { item_name: string; unit_price: string; quantity: number; recipient_name: string | null };
type Day = { service_date: string; items: DayItem[] };
type DeliveryRow = { service_date: string | null; delivery_zone: string | null; delivery_address: string | null; delivery_fee: string };
type Quotation = {
  id: number; document_number: string; status: string; revision: number; total: string;
  expiry_date: string | null; terms: string | null; lines: QuotationLine[];
};
export type QuotationOrder = {
  id: number; status: string; days: Day[]; delivery_breakdown: DeliveryRow[];
  quotation: Quotation | null; invoice: { id: number } | null;
};

const statusLabels: Record<string, string> = {
  draft: "Draft", issued: "Awaiting response", accepted: "Accepted", declined: "Declined",
  expired: "Expired", cancelled: "Cancelled",
};

/** Optional bespoke quotation on the existing commercial-document architecture. */
export default function CorporateQuotationPanel({ order, onUpdated }: { order: QuotationOrder; onUpdated: (order: QuotationOrder) => void }) {
  const [editing, setEditing] = useState(false);
  const [lines, setLines] = useState<QuotationLine[]>([]);
  const [expiryDate, setExpiryDate] = useState("");
  const [terms, setTerms] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const quotation = order.quotation;

  function defaultLines(): QuotationLine[] {
    const mealLines = order.days.flatMap((day) => day.items.map((item) => ({
      description: item.item_name,
      detail: `${day.service_date}${item.recipient_name ? ` · ${item.recipient_name}` : ""}`,
      quantity: item.quantity,
      unit_price: item.unit_price,
    })));
    const deliveryLines = order.delivery_breakdown
      .filter((row) => Number(row.delivery_fee) > 0)
      .map((row) => ({
        description: `Delivery — ${row.service_date ?? ""}${row.delivery_zone ? ` — ${row.delivery_zone}` : ""}`,
        detail: row.delivery_address,
        quantity: 1,
        unit_price: row.delivery_fee,
      }));

    return [...mealLines, ...deliveryLines];
  }

  function openEditor() {
    setError(""); setNotice("");
    setLines(quotation && quotation.status === "draft" ? quotation.lines : defaultLines());
    setExpiryDate(quotation?.expiry_date ?? "");
    setTerms(quotation?.terms ?? "");
    setEditing(true);
  }

  async function send(action: "prepare" | "issue" | "promote") {
    setBusy(true); setError(""); setNotice("");
    try {
      const body = action === "prepare"
        ? {
            expiry_date: expiryDate || null,
            terms: terms.trim() || null,
            lines: lines
              .filter((line) => line.description.trim() && Number(line.quantity) > 0)
              .map((line) => ({
                description: line.description.trim(),
                detail: line.detail?.trim() || null,
                quantity: Number(line.quantity),
                unit_price: String(line.unit_price),
              })),
          }
        : {};
      const response = await api.post<{ data: QuotationOrder; message: string }>(`/admin/corporate-orders/${order.id}/quotation${action === "prepare" ? "" : `/${action}`}`, body);
      onUpdated(response.data.data);
      setEditing(false);
      setNotice(response.data.message);
    } catch (exception) {
      const message = (exception as { response?: { data?: { message?: string } } }).response?.data?.message;
      setError(message ?? "The quotation action could not be completed.");
    } finally {
      setBusy(false);
    }
  }

  const canPrepare = order.status === "approved" && !order.invoice;
  const canIssue = quotation?.status === "draft";
  const canPromote = quotation?.status === "accepted" && !order.invoice;

  return (
    <section className="space-y-3 rounded-xl border p-3" style={{ borderColor: "var(--color-border)" }}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-sm font-bold text-[var(--color-text)]">Quotation</p>
        {quotation && (
          <span className="rounded-full bg-[var(--color-accent)]/10 px-2 py-0.5 text-xs font-bold text-[var(--color-accent)]">
            {statusLabels[quotation.status] ?? quotation.status} · rev {quotation.revision} · GH₵ {quotation.total}
          </span>
        )}
      </div>

      {error && <p role="alert" className="rounded-lg bg-[var(--color-danger)]/10 p-2 text-xs text-[var(--color-danger)]">{error}</p>}
      {notice && <p role="status" className="rounded-lg bg-[var(--color-success)]/10 p-2 text-xs text-[var(--color-success)]">{notice}</p>}

      {!quotation && !editing && (
        <p className="text-xs text-[var(--color-text-secondary)]">
          Standard weekly orders are invoiced directly. Prepare a quotation when menu items, quantities or pricing were negotiated.
        </p>
      )}

      {quotation && !editing && (
        <div className="space-y-2 text-xs text-[var(--color-text-secondary)]">
          <p>{quotation.document_number}{quotation.expiry_date ? ` · expires ${quotation.expiry_date}` : ""}</p>
          {quotation.terms && <p>Terms: {quotation.terms}</p>}
          <ul className="space-y-1">
            {quotation.lines.map((line, index) => (
              <li key={index} className="flex flex-wrap justify-between gap-2 text-[var(--color-text)]">
                <span>{line.quantity} × {line.description}{line.detail ? <span className="text-[var(--color-text-secondary)]"> — {line.detail}</span> : null}</span>
                <span className="font-semibold">GH₵ {(Number(line.quantity) * Number(line.unit_price)).toFixed(2)}</span>
              </li>
            ))}
          </ul>
        </div>
      )}

      {editing && (
        <div className="space-y-2">
          {lines.map((line, index) => (
            <div key={index} className="grid gap-1 sm:grid-cols-[1fr_4.5rem_5.5rem_2.5rem]">
              <input value={line.description} maxLength={200} aria-label={`Line ${index + 1} description`}
                onChange={(event) => setLines((current) => current.map((row, i) => (i === index ? { ...row, description: event.target.value } : row)))}
                className="min-h-9 rounded-lg border bg-[var(--color-input-background)] px-2 text-sm" style={{ borderColor: "var(--color-border)" }} />
              <input type="number" min={1} value={line.quantity} aria-label={`Line ${index + 1} quantity`}
                onChange={(event) => setLines((current) => current.map((row, i) => (i === index ? { ...row, quantity: Number(event.target.value) } : row)))}
                className="min-h-9 rounded-lg border bg-[var(--color-input-background)] px-2 text-sm" style={{ borderColor: "var(--color-border)" }} />
              <input inputMode="decimal" value={line.unit_price} aria-label={`Line ${index + 1} unit price`}
                onChange={(event) => setLines((current) => current.map((row, i) => (i === index ? { ...row, unit_price: event.target.value } : row)))}
                className="min-h-9 rounded-lg border bg-[var(--color-input-background)] px-2 text-sm" style={{ borderColor: "var(--color-border)" }} />
              <button type="button" onClick={() => setLines((current) => current.filter((_, i) => i !== index))}
                className="min-h-9 rounded-lg border text-xs font-semibold" style={{ borderColor: "var(--color-border)" }}>✕</button>
            </div>
          ))}
          <div className="grid gap-2 sm:grid-cols-2">
            <label className="text-xs font-semibold text-[var(--color-text-secondary)]">Expiry date
              <input type="date" value={expiryDate} onChange={(event) => setExpiryDate(event.target.value)}
                className="mt-1 min-h-9 w-full rounded-lg border bg-[var(--color-input-background)] px-2 text-sm" style={{ borderColor: "var(--color-border)" }} />
            </label>
            <label className="text-xs font-semibold text-[var(--color-text-secondary)]">Commercial terms
              <input value={terms} maxLength={2000} onChange={(event) => setTerms(event.target.value)} placeholder="Deposit, payment terms…"
                className="mt-1 min-h-9 w-full rounded-lg border bg-[var(--color-input-background)] px-2 text-sm" style={{ borderColor: "var(--color-border)" }} />
            </label>
          </div>
          <div className="flex flex-wrap gap-2">
            <button type="button" disabled={busy} onClick={() => void send("prepare")}
              className="min-h-10 rounded-xl bg-[var(--color-accent)] px-3 text-sm font-bold text-white disabled:opacity-50">Save quotation draft</button>
            <button type="button" disabled={busy} onClick={() => { setEditing(false); setLines([]); }}
              className="min-h-10 rounded-xl border px-3 text-sm font-semibold disabled:opacity-50" style={{ borderColor: "var(--color-border)" }}>Cancel</button>
          </div>
        </div>
      )}

      <div className="flex flex-wrap gap-2">
        {!editing && canPrepare && (
          <button type="button" onClick={openEditor} className="min-h-10 rounded-xl border px-3 text-sm font-semibold" style={{ borderColor: "var(--color-border)" }}>
            {quotation ? "Prepare revision" : "Prepare quotation"}
          </button>
        )}
        {!editing && canIssue && (
          <button type="button" disabled={busy} onClick={() => void send("issue")} className="min-h-10 rounded-xl bg-[var(--color-accent)] px-3 text-sm font-bold text-white disabled:opacity-50">Issue quotation</button>
        )}
        {!editing && canPromote && (
          <button type="button" disabled={busy} onClick={() => void send("promote")} className="min-h-10 rounded-xl bg-[var(--color-accent)] px-3 text-sm font-bold text-white disabled:opacity-50">Promote to invoice</button>
        )}
        {quotation?.status === "issued" && <p className="self-center text-xs text-[var(--color-text-secondary)]">Waiting for the representative to accept or request a revision.</p>}
        {order.invoice && <p className="self-center text-xs text-[var(--color-text-secondary)]">Invoice issued from this order.</p>}
      </div>
    </section>
  );
}
