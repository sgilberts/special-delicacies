import { useCallback, useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { ArrowLeft } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import CopyButton from "@/components/ui/CopyButton";
import { MotionPage } from "@/components/ui/MotionPrimitives";

type DayItem = { item_name: string; unit_price: string; quantity: number; line_total: string; recipient_name: string | null; notes: string | null };
type Day = { id: number; occurrence: string; service_date: string; fulfilment_method: string; delivery_zone: string | null; delivery_address: string | null; delivery_fee: string; items: DayItem[] };
type DeliveryRow = { service_date: string | null; delivery_zone: string | null; delivery_address: string | null; delivery_fee: string };
type Quotation = {
  id: number; document_number: string; status: string; revision: number; total: string;
  expiry_date: string | null; terms: string | null;
  lines: { description: string; detail: string | null; quantity: number; unit_price: string }[];
};
type Order = {
  reference: string;
  status: string;
  approval_required: boolean;
  organisation: { id: number; name: string } | null;
  weekly_menu: { title: string; week_start: string; week_end: string } | null;
  fulfilment_method: string;
  contact_name: string;
  contact_phone: string;
  contact_email: string | null;
  notes: string | null;
  subtotal: string;
  delivery_fee: string;
  delivery_breakdown: DeliveryRow[];
  total: string;
  currency: string;
  days: Day[];
  quotation: Quotation | null;
  order: { order_number: string; status: string; payment_status: string } | null;
  invoice: { document_number: string; status: string; total: string } | null;
  financials: { invoice_total: string; allocated_amount: string; credit_applied_amount: string; settled_amount: string; outstanding_balance: string; payment_state: string };
  history: { action: string; actor_type: string; created_at: string | null; metadata: Record<string, unknown> | null }[];
  submitted_by: string | null;
  approved_by: string | null;
  submitted_at: string | null;
  approved_at: string | null;
  rejection_reason: string | null;
  abilities?: { approve: boolean; reject: boolean; cancel: boolean; respond_quotation?: boolean };
};

const quotationLabels: Record<string, string> = {
  draft: "Being prepared", issued: "Awaiting your response", accepted: "Accepted", declined: "Revision requested",
  expired: "Expired", cancelled: "Cancelled",
};

const statusLabels: Record<string, string> = {
  pending_approval: "Awaiting approval", approved: "Approved", rejected: "Rejected", cancelled: "Cancelled",
};
const paymentLabels: Record<string, string> = { unpaid: "Unpaid", partially_paid: "Part paid", fully_paid: "Paid" };
const actionLabels: Record<string, string> = {
  submitted: "Submitted", auto_approved: "Auto-approved (no approval required)", approved: "Approved",
  rejected: "Rejected", cancelled: "Cancelled", order_created: "Order created", invoice_issued: "Invoice issued",
};

export default function CorporateOrderDetailPage() {
  const { organisationId, reference } = useParams();
  const [order, setOrder] = useState<Order | null>(null);
  const [rejecting, setRejecting] = useState(false);
  const [revising, setRevising] = useState(false);
  const [revisionNote, setRevisionNote] = useState("");
  const [reason, setReason] = useState("");
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const load = useCallback(async () => {
    if (!organisationId || !reference) return;
    try {
      const response = await customerApi.get<{ data: Order }>(`/customer/organisations/${organisationId}/corporate-orders/${reference}`);
      setOrder(response.data.data);
    } catch {
      setError("We could not load this corporate order.");
    }
  }, [organisationId, reference]);

  useEffect(() => { void load(); }, [load]);

  async function act(action: "approve" | "reject" | "cancel") {
    if (!organisationId || !order) return;
    setError(""); setNotice("");
    try {
      const body = action === "reject" ? { reason } : {};
      await customerApi.post(`/customer/organisations/${organisationId}/corporate-orders/${order.reference}/${action}`, body);
      setRejecting(false); setReason("");
      setNotice(action === "approve" ? "Order approved." : action === "reject" ? "Order rejected." : "Order cancelled.");
      await load();
    } catch (exception) {
      const message = (exception as { response?: { data?: { message?: string } } }).response?.data?.message;
      setError(message ?? "This action could not be completed.");
    }
  }

  async function respondQuotation(action: "accept" | "decline") {
    if (!organisationId || !order) return;
    setError(""); setNotice("");
    if (action === "decline" && revisionNote.trim().length < 3) {
      setError("Tell the restaurant what should be revised.");
      return;
    }
    try {
      await customerApi.post(`/customer/organisations/${organisationId}/corporate-orders/${order.reference}/quotation/respond`, {
        action,
        ...(action === "decline" ? { reason: revisionNote.trim() } : {}),
      });
      setRevising(false); setRevisionNote("");
      setNotice(action === "accept" ? "Quotation accepted." : "Revision requested.");
      await load();
    } catch (exception) {
      const message = (exception as { response?: { data?: { message?: string } } }).response?.data?.message;
      setError(message ?? "This quotation action could not be completed.");
    }
  }

  if (error && !order) {
    return (
      <div className="sd-container py-8">
        <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error}</p>
        <Link to={`/account/corporate/${organisationId}/orders`} className="sd-btn sd-btn--ghost sd-btn--sm mt-4">Back to orders</Link>
      </div>
    );
  }
  if (!order) return <div className="sd-container py-16 text-center text-sm text-[var(--color-text-secondary)]">Loading order…</div>;

  return (
    <div>
      <PageHeader
        eyebrow="Corporate order"
        title={`Order ${order.reference}`}
        subtitle={`${order.organisation?.name ?? ""}${order.weekly_menu ? ` · ${order.weekly_menu.title}` : ""}`}
        align="start"
        actions={
          <>
            <CopyButton value={order.reference} label="Copy" />
            <span className="sd-chip sd-chip--accent self-center px-3 py-1.5">{statusLabels[order.status] ?? order.status}</span>
            <Link to={`/account/corporate/${organisationId}/orders`} className="sd-btn sd-btn--ghost sd-btn--sm">
              <ArrowLeft size={15} aria-hidden="true" /> Corporate orders
            </Link>
          </>
        }
      />

      <MotionPage className="sd-container grid max-w-4xl gap-5 py-8 sm:py-10">
        {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error}</p>}
        {notice && <p role="status" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-4 text-sm text-[var(--color-success)]">{notice}</p>}
        {order.rejection_reason && <p className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">Rejected: {order.rejection_reason}</p>}

        {order.abilities && (order.abilities.approve || order.abilities.cancel) && (
          <section className="flex flex-wrap gap-2">
            {order.abilities.approve && <button type="button" onClick={() => void act("approve")} className="sd-btn sd-btn--primary">Approve order</button>}
            {order.abilities.reject && <button type="button" onClick={() => setRejecting((value) => !value)} className="sd-btn sd-btn--secondary">Reject</button>}
            {order.abilities.cancel && <button type="button" onClick={() => void act("cancel")} className="sd-btn sd-btn--secondary">Cancel order</button>}
          </section>
        )}
        {rejecting && (
          <div className="sd-panel space-y-2">
            <label className="sd-field">
              <span className="sd-field-label">Reason for rejection</span>
              <textarea value={reason} onChange={(event) => setReason(event.target.value)} rows={2} maxLength={500} className="sd-textarea" />
            </label>
            <button type="button" onClick={() => void act("reject")} className="sd-btn sd-btn--danger">Confirm rejection</button>
          </div>
        )}

        <section className="sd-panel">
          <h2 className="sd-eyebrow">Service dates</h2>
          <div className="mt-3 grid gap-2">
            {order.days.map((day) => {
              const sameDate = order.days.filter((row) => row.service_date === day.service_date);
              const positionOnDate = sameDate.findIndex((row) => row.id === day.id) + 1;
              return (
                <div key={day.id} className="sd-inset p-3">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <p className="font-semibold text-[var(--color-text)]">
                      {day.service_date}
                      {sameDate.length > 1 && day.fulfilment_method === "delivery" ? ` · delivery ${positionOnDate} of ${sameDate.length}` : ""}
                    </p>
                    <p className="text-xs text-[var(--color-text-secondary)]">{day.fulfilment_method === "delivery" ? `Delivery${day.delivery_zone ? ` · ${day.delivery_zone}` : ""} · GH₵ ${day.delivery_fee}` : "Collection"}</p>
                  </div>
                  {day.delivery_address && <p className="text-xs text-[var(--color-text-secondary)]">{day.delivery_address}</p>}
                  <ul className="mt-2 space-y-1 text-sm">
                    {day.items.map((item, index) => (
                      <li key={index} className="flex flex-wrap justify-between gap-2">
                        <span className="text-[var(--color-text)]">{item.quantity} × {item.item_name}{item.recipient_name ? <span className="text-[var(--color-text-secondary)]"> — {item.recipient_name}</span> : null}</span>
                        <span className="font-semibold text-[var(--color-text)]">GH₵ {item.line_total}</span>
                      </li>
                    ))}
                  </ul>
                </div>
              );
            })}
          </div>

          <dl className="mt-3 grid grid-cols-2 gap-1.5 border-t border-[var(--color-border)] pt-3 text-sm">
            <dt className="text-[var(--color-text-secondary)]">Meals subtotal</dt><dd className="text-right font-semibold">GH₵ {order.subtotal}</dd>
            <dt className="text-[var(--color-text-secondary)]">Delivery</dt><dd className="text-right font-semibold">GH₵ {order.delivery_fee}</dd>
            <dt className="font-bold text-[var(--color-text)]">Total</dt><dd className="text-right text-base font-bold text-[var(--color-text)]">GH₵ {order.total}</dd>
          </dl>

          {order.delivery_breakdown.length > 0 && (
            <div className="mt-3 border-t border-[var(--color-border)] pt-3">
              <p className="sd-label text-[var(--color-text)]">Delivery charges</p>
              <ul className="mt-1 space-y-1 text-xs text-[var(--color-text-secondary)]">
                {order.delivery_breakdown.map((row, index) => (
                  <li key={index} className="flex flex-wrap justify-between gap-2">
                    <span>{row.service_date} · {row.delivery_zone ?? "Delivery"}{row.delivery_address ? ` · ${row.delivery_address}` : ""}</span>
                    <span className="font-semibold text-[var(--color-text)]">GH₵ {row.delivery_fee}</span>
                  </li>
                ))}
              </ul>
            </div>
          )}
        </section>

        {order.quotation && (
          <section className="sd-panel">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h2 className="sd-headline-md">Quotation</h2>
              <span className="sd-chip sd-chip--accent">
                {quotationLabels[order.quotation.status] ?? order.quotation.status} · rev {order.quotation.revision}
              </span>
            </div>
            <p className="sd-body mt-2 text-[var(--color-text-secondary)]">
              {order.quotation.document_number} · GH₵ {order.quotation.total}
              {order.quotation.expiry_date ? ` · expires ${order.quotation.expiry_date}` : ""}
            </p>
            {order.quotation.terms && <p className="sd-hint mt-1">Terms: {order.quotation.terms}</p>}
            <ul className="mt-3 divide-y divide-[var(--color-border)] text-sm">
              {order.quotation.lines.map((line, index) => (
                <li key={index} className="flex flex-wrap justify-between gap-2 py-2">
                  <span className="text-[var(--color-text)]">{line.quantity} × {line.description}{line.detail ? <span className="text-[var(--color-text-secondary)]"> — {line.detail}</span> : null}</span>
                  <span className="font-semibold text-[var(--color-text)]">GH₵ {(Number(line.quantity) * Number(line.unit_price)).toFixed(2)}</span>
                </li>
              ))}
            </ul>

            {order.abilities?.respond_quotation && (
              <div className="mt-3 space-y-2">
                <div className="flex flex-wrap gap-2">
                  <button type="button" onClick={() => void respondQuotation("accept")} className="sd-btn sd-btn--primary">Accept quotation</button>
                  <button type="button" onClick={() => setRevising((value) => !value)} className="sd-btn sd-btn--secondary">Request revision</button>
                </div>
                {revising && (
                  <div className="space-y-2">
                    <label className="sd-field">
                      <span className="sd-field-label">What should be revised?</span>
                      <textarea value={revisionNote} onChange={(event) => setRevisionNote(event.target.value)} rows={2} maxLength={500} className="sd-textarea" />
                    </label>
                    <button type="button" onClick={() => void respondQuotation("decline")} className="sd-btn sd-btn--danger">Send revision request</button>
                  </div>
                )}
              </div>
            )}
          </section>
        )}

        <section className="sd-panel">
          <h2 className="sd-eyebrow">Payment</h2>
          <p className="sd-body mt-2 text-[var(--color-text-secondary)]">
            {paymentLabels[order.financials.payment_state] ?? order.financials.payment_state}{order.invoice ? ` · Invoice ${order.invoice.document_number}` : ""}
          </p>
          <dl className="mt-2 grid grid-cols-2 gap-1.5 text-sm">
            <dt className="text-[var(--color-text-secondary)]">Invoice total</dt><dd className="text-right font-semibold">GH₵ {order.financials.invoice_total}</dd>
            <dt className="text-[var(--color-text-secondary)]">Verified payments</dt><dd className="text-right font-semibold">GH₵ {order.financials.allocated_amount}</dd>
            <dt className="text-[var(--color-text-secondary)]">Credit applied</dt><dd className="text-right font-semibold">GH₵ {order.financials.credit_applied_amount}</dd>
            <dt className="font-bold text-[var(--color-text)]">Outstanding</dt><dd className="text-right font-bold text-[var(--color-text)]">GH₵ {order.financials.outstanding_balance}</dd>
          </dl>
          {order.order && <p className="sd-hint mt-2">Restaurant order {order.order.order_number} · {order.order.status} · payment {order.order.payment_status}</p>}
        </section>

        <section className="sd-panel">
          <h2 className="sd-eyebrow">History</h2>
          <ul className="mt-2 space-y-1 text-sm text-[var(--color-text-secondary)]">
            {order.history.map((event, index) => (
              <li key={index}>{actionLabels[event.action] ?? event.action}{event.metadata && typeof event.metadata.reason === "string" ? ` — ${event.metadata.reason}` : ""} · {event.created_at ? new Date(event.created_at).toLocaleString() : ""}</li>
            ))}
          </ul>
          <p className="sd-hint mt-2">Submitted by {order.submitted_by ?? "—"}{order.approved_by ? ` · approved by ${order.approved_by}` : ""}</p>
        </section>
      </MotionPage>
    </div>
  );
}
