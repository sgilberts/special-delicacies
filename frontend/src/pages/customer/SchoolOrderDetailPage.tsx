import { useCallback, useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import customerApi from "@/lib/customerApi";
import { borderStyle, cardClass, primaryButtonClass, secondaryButtonClass, textareaClass } from "@/components/school/ui";
import OrderDietaryInstructions from "@/components/school/OrderDietaryInstructions";
import {
  actionLabel,
  formatDate,
  formatDateTime,
  formatMoney,
  fulfilmentStatusLabels,
  occurrenceStatusLabels,
  orderStatusLabels,
  paymentStatusLabels,
  quotationStatusLabels,
  type SchoolOrder,
} from "@/components/school/orderTypes";

const statusClass: Record<string, string> = {
  pending_approval: "bg-[var(--color-warning)]/10 text-[var(--color-warning)]",
  approved: "bg-[var(--color-success)]/10 text-[var(--color-success)]",
  rejected: "bg-[var(--color-danger)]/10 text-[var(--color-danger)]",
  cancelled: "bg-[var(--color-surface-muted,rgba(0,0,0,0.05))] text-[var(--color-text-secondary)]",
};

export default function SchoolOrderDetailPage() {
  const { organisationId, reference } = useParams();
  const [order, setOrder] = useState<SchoolOrder | null>(null);
  const [rejecting, setRejecting] = useState(false);
  const [revising, setRevising] = useState(false);
  const [reason, setReason] = useState("");
  const [revisionNote, setRevisionNote] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const load = useCallback(async () => {
    if (!organisationId || !reference) return;
    try {
      const response = await customerApi.get<{ data: SchoolOrder }>(
        `/customer/organisations/${organisationId}/school/orders/${reference}`,
      );
      setOrder(response.data.data);
    } catch {
      setError("We could not load this school meal order.");
    }
  }, [organisationId, reference]);

  useEffect(() => {
    void load();
  }, [load]);

  async function act(action: "approve" | "reject" | "cancel") {
    if (!organisationId || !order) return;
    setBusy(true);
    setError("");
    setNotice("");
    try {
      await customerApi.post(
        `/customer/organisations/${organisationId}/school/orders/${order.reference}/${action}`,
        action === "reject" ? { reason } : {},
      );
      setRejecting(false);
      setReason("");
      setNotice(action === "approve" ? "Order approved." : action === "reject" ? "Order rejected." : "Order cancelled.");
      await load();
    } catch (exception) {
      const message = (exception as { response?: { data?: { message?: string } } }).response?.data?.message;
      setError(message ?? "This action could not be completed.");
    } finally {
      setBusy(false);
    }
  }

  async function respondQuotation(action: "accept" | "decline") {
    if (!organisationId || !order) return;
    setError("");
    setNotice("");
    if (action === "decline" && revisionNote.trim().length < 3) {
      setError("Tell the restaurant what should be revised.");
      return;
    }
    setBusy(true);
    try {
      await customerApi.post(
        `/customer/organisations/${organisationId}/school/orders/${order.reference}/quotation/respond`,
        { action, ...(action === "decline" ? { reason: revisionNote.trim() } : {}) },
      );
      setRevising(false);
      setRevisionNote("");
      setNotice(action === "accept" ? "Quotation accepted." : "Revision requested.");
      await load();
    } catch (exception) {
      const message = (exception as { response?: { data?: { message?: string } } }).response?.data?.message;
      setError(message ?? "This quotation action could not be completed.");
    } finally {
      setBusy(false);
    }
  }

  if (error && !order) {
    return (
      <main className="mx-auto max-w-4xl px-4 py-8">
        <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>
        <Link to={`/account/schools/${organisationId}/orders`} className="mt-4 inline-block text-sm font-semibold text-[var(--color-accent)]">← Meal orders</Link>
      </main>
    );
  }
  if (!order) return <main className="px-4 py-10 text-center text-sm text-[var(--color-text-secondary)]">Loading order…</main>;

  const abilities = order.abilities;
  const summary = order.dietary_summary;

  return (
    <main className="mx-auto max-w-4xl space-y-5 px-4 py-8 sm:px-6">
      <div>
        <Link to={`/account/schools/${organisationId}/orders`} className="text-sm font-semibold text-[var(--color-accent)]">← Meal orders</Link>
        <div className="mt-2 flex flex-wrap items-start justify-between gap-2">
          <div>
            <h1 className="text-2xl font-bold text-[var(--color-text)]">{order.reference}</h1>
            <p className="text-sm text-[var(--color-text-secondary)]">
              {order.weekly_menu ? order.weekly_menu.title : "School meal order"}
              {" · "}submitted {formatDate(order.submitted_at ?? order.created_at)}
            </p>
          </div>
          <span className={`rounded-full px-3 py-1 text-xs font-bold ${statusClass[order.status] ?? ""}`}>
            {orderStatusLabels[order.status] ?? order.status}
          </span>
        </div>
      </div>

      {notice && <p className="rounded-xl bg-[var(--color-success)]/10 p-3 text-sm text-[var(--color-success)]">{notice}</p>}
      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}

      {order.rejection_reason && (
        <p className="rounded-xl border border-[var(--color-danger)]/40 bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">
          Rejected: {order.rejection_reason}
        </p>
      )}

      {(abilities?.approve || abilities?.cancel) && (
        <section className={`${cardClass} flex flex-wrap items-center gap-2`} style={borderStyle}>
          <h2 className="w-full text-sm font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Actions</h2>
          {abilities.approve && (
            <>
              <button type="button" disabled={busy} onClick={() => act("approve")} className={primaryButtonClass}>Approve order</button>
              <button type="button" disabled={busy} onClick={() => setRejecting((current) => !current)} className={secondaryButtonClass}>Reject…</button>
            </>
          )}
          {abilities.cancel && (
            <button type="button" disabled={busy} onClick={() => act("cancel")} className={secondaryButtonClass}>Cancel order</button>
          )}
          {rejecting && (
            <div className="w-full space-y-2">
              <label className="block text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]" htmlFor="rejection-reason">
                Reason for rejection
              </label>
              <textarea id="rejection-reason" rows={2} className={textareaClass} style={borderStyle} value={reason} onChange={(event) => setReason(event.target.value)} />
              <button type="button" disabled={busy || reason.trim().length < 3} onClick={() => act("reject")} className={secondaryButtonClass}>Confirm rejection</button>
            </div>
          )}
        </section>
      )}

      {summary.safety_critical_count + summary.advisory_count > 0 && (
        <section className={`${cardClass} ${summary.safety_critical_count > 0 ? "border-[var(--color-danger)]/40" : ""}`} style={summary.safety_critical_count > 0 ? undefined : borderStyle}>
          <h2 className="text-lg font-bold text-[var(--color-text)]">Dietary instructions</h2>
          <div className="flex flex-wrap gap-2 text-xs font-semibold">
            <span className="rounded-full bg-[var(--color-danger)]/10 px-3 py-1 text-[var(--color-danger)]">
              {summary.safety_critical_count} safety critical
            </span>
            <span className="rounded-full bg-[var(--color-surface-muted,rgba(0,0,0,0.05))] px-3 py-1 text-[var(--color-text-secondary)]">
              {summary.advisory_count} advisory
            </span>
          </div>
          {summary.allergens.length > 0 && (
            <p className="text-sm text-[var(--color-text-secondary)]">Allergens recorded: {summary.allergens.join(", ")}</p>
          )}
          <OrderDietaryInstructions instructions={[...summary.safety_critical, ...summary.advisory]} />
          <p className="text-xs text-[var(--color-text-secondary)]">{summary.notice}</p>
        </section>
      )}

      <section className={cardClass} style={borderStyle}>
        <h2 className="text-lg font-bold text-[var(--color-text)]">Order details</h2>
        <dl className="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
          <div className="flex justify-between gap-4"><dt className="text-[var(--color-text-secondary)]">Contact</dt><dd className="text-right font-semibold text-[var(--color-text)]">{order.contact_name}</dd></div>
          <div className="flex justify-between gap-4"><dt className="text-[var(--color-text-secondary)]">Phone</dt><dd className="text-right font-semibold text-[var(--color-text)]">{order.contact_phone}</dd></div>
          {order.contact_email && <div className="flex justify-between gap-4"><dt className="text-[var(--color-text-secondary)]">Email</dt><dd className="text-right font-semibold text-[var(--color-text)]">{order.contact_email}</dd></div>}
          <div className="flex justify-between gap-4"><dt className="text-[var(--color-text-secondary)]">Payment</dt><dd className="text-right font-semibold text-[var(--color-text)]">{paymentStatusLabels[order.payment_status] ?? order.payment_status}</dd></div>
          <div className="flex justify-between gap-4"><dt className="text-[var(--color-text-secondary)]">Fulfilment</dt><dd className="text-right font-semibold text-[var(--color-text)]">{fulfilmentStatusLabels[order.fulfilment_status] ?? order.fulfilment_status}</dd></div>
          {order.submitted_by && <div className="flex justify-between gap-4"><dt className="text-[var(--color-text-secondary)]">Submitted by</dt><dd className="text-right font-semibold text-[var(--color-text)]">{order.submitted_by}</dd></div>}
          {order.approved_by && <div className="flex justify-between gap-4"><dt className="text-[var(--color-text-secondary)]">Approved by</dt><dd className="text-right font-semibold text-[var(--color-text)]">{order.approved_by}</dd></div>}
        </dl>
        {order.notes && (
          <div>
            <h3 className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">Notes</h3>
            <p className="mt-1 text-sm text-[var(--color-text)]">{order.notes}</p>
          </div>
        )}
        <dl className="space-y-1 border-t pt-3 text-sm" style={borderStyle}>
          <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Meals subtotal</dt><dd className="font-semibold">{formatMoney(order.subtotal)}</dd></div>
          <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Delivery</dt><dd className="font-semibold">{formatMoney(order.delivery_fee)}</dd></div>
          <div className="flex justify-between"><dt className="font-bold text-[var(--color-text)]">Total</dt><dd className="text-base font-bold text-[var(--color-text)]">{formatMoney(order.total)}</dd></div>
        </dl>
        {order.delivery_breakdown.length > 0 && (
          <div>
            <h3 className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">Delivery charges</h3>
            <ul className="mt-1 space-y-1 text-sm text-[var(--color-text-secondary)]">
              {order.delivery_breakdown.map((row, index) => (
                <li key={index} className="flex flex-wrap justify-between gap-2">
                  <span>
                    {formatDate(row.service_date)}
                    {row.delivery_location ? ` · ${row.delivery_location}` : row.delivery_zone ? ` · ${row.delivery_zone}` : ""}
                  </span>
                  <span className="font-semibold">{formatMoney(row.delivery_fee)}</span>
                </li>
              ))}
            </ul>
          </div>
        )}
      </section>

      <section className="space-y-3">
        <h2 className="text-lg font-bold text-[var(--color-text)]">Service dates</h2>
        {order.days.map((day) => (
          <article key={day.id} className={cardClass} style={borderStyle}>
            <div className="flex flex-wrap items-start justify-between gap-2">
              <div>
                <h3 className="font-bold text-[var(--color-text)]">{formatDate(day.service_date)}</h3>
                <p className="text-xs text-[var(--color-text-secondary)]">
                  {day.fulfilment_method === "delivery"
                    ? `Delivery${day.delivery_location ? ` · ${day.delivery_location.label}` : ""}${day.delivery_zone ? ` · ${day.delivery_zone}` : ""}`
                    : "Collection"}
                  {day.delivery_fee !== "0.00" && day.fulfilment_method === "delivery" ? ` · ${formatMoney(day.delivery_fee)}` : ""}
                </p>
                {day.delivery_address && <p className="text-xs text-[var(--color-text-secondary)]">{day.delivery_address}</p>}
                {day.delivery_instructions && <p className="text-xs text-[var(--color-text-secondary)]">Instructions: {day.delivery_instructions}</p>}
              </div>
              <span className="rounded-full bg-[var(--color-surface-muted,rgba(0,0,0,0.05))] px-3 py-1 text-xs font-semibold text-[var(--color-text-secondary)]">
                {occurrenceStatusLabels[day.status] ?? day.status}
              </span>
            </div>
            <ul className="divide-y" style={borderStyle}>
              {day.items.map((item) => (
                <li key={item.id} className="space-y-1 py-3">
                  <div className="flex flex-wrap items-start justify-between gap-2">
                    <div>
                      <p className="font-semibold text-[var(--color-text)]">
                        {item.quantity} × {item.item_name}
                      </p>
                      <p className="text-xs text-[var(--color-text-secondary)]">
                        {[item.meal_group ? item.meal_group.label : null, item.student_label, item.meal_type]
                          .filter(Boolean)
                          .join(" · ") || "Whole school"}
                      </p>
                      {item.notes && <p className="text-xs text-[var(--color-text-secondary)]">{item.notes}</p>}
                    </div>
                    <span className="font-semibold text-[var(--color-text)]">{formatMoney(item.line_total)}</span>
                  </div>
                  <OrderDietaryInstructions instructions={item.dietary_instructions} />
                </li>
              ))}
            </ul>
          </article>
        ))}
      </section>

      {order.quotation && (
        <section className={`${cardClass} ${order.quotation.status === "issued" ? "border-[var(--color-accent)]/40" : ""}`} style={order.quotation.status === "issued" ? undefined : borderStyle}>
          <div className="flex flex-wrap items-start justify-between gap-2">
            <div>
              <h2 className="text-lg font-bold text-[var(--color-text)]">Quotation {order.quotation.document_number}</h2>
              <p className="text-sm text-[var(--color-text-secondary)]">
                {quotationStatusLabels[order.quotation.status] ?? order.quotation.status}
                {order.quotation.revision > 1 ? ` · revision ${order.quotation.revision}` : ""}
                {order.quotation.expiry_date ? ` · valid until ${formatDate(order.quotation.expiry_date)}` : ""}
              </p>
            </div>
            <span className="font-bold text-[var(--color-text)]">{formatMoney(order.quotation.total)}</span>
          </div>
          {order.quotation.lines.length > 0 && (
            <ul className="divide-y text-sm" style={borderStyle}>
              {order.quotation.lines.map((line, index) => (
                <li key={index} className="flex flex-wrap justify-between gap-2 py-2">
                  <span className="max-w-md">
                    <span className="font-semibold text-[var(--color-text)]">{line.description}</span>
                    {line.detail && <span className="block text-xs text-[var(--color-text-secondary)]">{line.detail}</span>}
                  </span>
                  <span className="font-semibold text-[var(--color-text)]">{line.quantity} × {formatMoney(line.unit_price)}</span>
                </li>
              ))}
            </ul>
          )}
          {order.quotation.terms && <p className="text-xs text-[var(--color-text-secondary)]">{order.quotation.terms}</p>}
          {abilities?.respond_quotation && (
            <div className="flex flex-wrap gap-2">
              <button type="button" disabled={busy} onClick={() => respondQuotation("accept")} className={primaryButtonClass}>Accept quotation</button>
              <button type="button" disabled={busy} onClick={() => setRevising((current) => !current)} className={secondaryButtonClass}>Request revision…</button>
            </div>
          )}
          {revising && (
            <div className="w-full space-y-2">
              <label className="block text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]" htmlFor="revision-note">
                What should be revised?
              </label>
              <textarea id="revision-note" rows={2} className={textareaClass} style={borderStyle} value={revisionNote} onChange={(event) => setRevisionNote(event.target.value)} />
              <button type="button" disabled={busy || revisionNote.trim().length < 3} onClick={() => respondQuotation("decline")} className={secondaryButtonClass}>Send revision request</button>
            </div>
          )}
        </section>
      )}

      <section className={cardClass} style={borderStyle}>
        <h2 className="text-lg font-bold text-[var(--color-text)]">Payment</h2>
        {order.invoice ? (
          <>
            <p className="text-sm text-[var(--color-text-secondary)]">
              Invoice {order.invoice.document_number} · {order.invoice.status} · {formatMoney(order.invoice.total)}
            </p>
            <dl className="space-y-1 text-sm">
              <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Invoice total</dt><dd className="font-semibold">{formatMoney(order.financials.invoice_total)}</dd></div>
              <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Verified payments</dt><dd className="font-semibold">{formatMoney(order.financials.allocated_amount)}</dd></div>
              <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Credit applied</dt><dd className="font-semibold">{formatMoney(order.financials.credit_applied_amount)}</dd></div>
              <div className="flex justify-between"><dt className="font-bold text-[var(--color-text)]">Outstanding</dt><dd className="font-bold text-[var(--color-text)]">{formatMoney(order.financials.outstanding_balance)}</dd></div>
            </dl>
          </>
        ) : (
          <p className="text-sm text-[var(--color-text-secondary)]">The restaurant has not issued an invoice for this order yet.</p>
        )}
      </section>

      {order.history.length > 0 && (
        <section className={cardClass} style={borderStyle}>
          <h2 className="text-lg font-bold text-[var(--color-text)]">History</h2>
          <ol className="space-y-2 text-sm">
            {order.history.map((event, index) => (
              <li key={index} className="flex flex-wrap items-start justify-between gap-2">
                <span className="text-[var(--color-text)]">{actionLabel(event.action)}</span>
                <span className="text-xs text-[var(--color-text-secondary)]">{formatDateTime(event.created_at)}</span>
              </li>
            ))}
          </ol>
        </section>
      )}
    </main>
  );
}
