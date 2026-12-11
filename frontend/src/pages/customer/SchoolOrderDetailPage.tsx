import { useCallback, useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { ArrowLeft, ShieldAlert } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import CopyButton from "@/components/ui/CopyButton";
import { MotionPage } from "@/components/ui/MotionPrimitives";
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
      <div className="sd-container py-8">
        <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error}</p>
        <Link to={`/account/schools/${organisationId}/orders`} className="sd-btn sd-btn--ghost sd-btn--sm mt-4">Meal orders</Link>
      </div>
    );
  }
  if (!order) return <div className="sd-container py-16 text-center text-sm text-[var(--color-text-secondary)]">Loading order…</div>;

  const abilities = order.abilities;
  const summary = order.dietary_summary;

  return (
    <div>
      <PageHeader
        eyebrow="School meal order"
        title={order.reference}
        subtitle={`${order.weekly_menu ? order.weekly_menu.title : "School meal order"} · submitted ${formatDate(order.submitted_at ?? order.created_at)}`}
        align="start"
        actions={
          <>
            <CopyButton value={order.reference} label="Copy" />
            <span className="sd-chip sd-chip--accent self-center px-3 py-1.5">{orderStatusLabels[order.status] ?? order.status}</span>
            <Link to={`/account/schools/${organisationId}/orders`} className="sd-btn sd-btn--ghost sd-btn--sm">
              <ArrowLeft size={15} aria-hidden="true" /> Meal orders
            </Link>
          </>
        }
      />

      <MotionPage className="sd-container grid max-w-4xl gap-5 py-8 sm:py-10">
        {notice && <p role="status" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-3 text-sm text-[var(--color-success)]">{notice}</p>}
        {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error}</p>}

        {order.rejection_reason && (
          <p className="rounded-[var(--radius-md)] border border-[color-mix(in_srgb,var(--color-danger)_40%,transparent)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">
            Rejected: {order.rejection_reason}
          </p>
        )}

        {(abilities?.approve || abilities?.cancel) && (
          <section className="sd-panel flex flex-wrap items-center gap-2">
            <h2 className="sd-eyebrow w-full">Actions</h2>
            {abilities.approve && (
              <>
                <button type="button" disabled={busy} onClick={() => act("approve")} className="sd-btn sd-btn--primary">Approve order</button>
                <button type="button" disabled={busy} onClick={() => setRejecting((current) => !current)} className="sd-btn sd-btn--secondary">Reject…</button>
              </>
            )}
            {abilities.cancel && (
              <button type="button" disabled={busy} onClick={() => act("cancel")} className="sd-btn sd-btn--secondary">Cancel order</button>
            )}
            {rejecting && (
              <div className="w-full space-y-2">
                <label className="sd-field">
                  <span className="sd-field-label">Reason for rejection</span>
                  <textarea rows={2} className="sd-textarea" value={reason} onChange={(event) => setReason(event.target.value)} />
                </label>
                <button type="button" disabled={busy || reason.trim().length < 3} onClick={() => act("reject")} className="sd-btn sd-btn--danger">Confirm rejection</button>
              </div>
            )}
          </section>
        )}

        {summary.safety_critical_count + summary.advisory_count > 0 && (
          <section className={`sd-panel ${summary.safety_critical_count > 0 ? "border-[color-mix(in_srgb,var(--color-danger)_40%,transparent)]" : ""}`}>
            <h2 className="sd-headline-md flex items-center gap-2">
              <ShieldAlert size={18} className="text-[var(--color-danger)]" aria-hidden="true" /> Dietary instructions
            </h2>
            <div className="mt-2 flex flex-wrap gap-2">
              <span className="sd-chip text-[var(--color-danger)]">{summary.safety_critical_count} safety critical</span>
              <span className="sd-chip">{summary.advisory_count} advisory</span>
            </div>
            {summary.allergens.length > 0 && (
              <p className="sd-body mt-2 text-[var(--color-text-secondary)]">Allergens recorded: {summary.allergens.join(", ")}</p>
            )}
            <div className="mt-3">
              <OrderDietaryInstructions instructions={[...summary.safety_critical, ...summary.advisory]} />
            </div>
            <p className="sd-hint mt-2">{summary.notice}</p>
          </section>
        )}

        <section className="sd-panel">
          <h2 className="sd-eyebrow">Order details</h2>
          <dl className="mt-3 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
            <div className="flex justify-between gap-4"><dt className="text-[var(--color-text-secondary)]">Contact</dt><dd className="text-right font-semibold text-[var(--color-text)]">{order.contact_name}</dd></div>
            <div className="flex justify-between gap-4"><dt className="text-[var(--color-text-secondary)]">Phone</dt><dd className="text-right font-semibold text-[var(--color-text)]">{order.contact_phone}</dd></div>
            {order.contact_email && <div className="flex justify-between gap-4"><dt className="text-[var(--color-text-secondary)]">Email</dt><dd className="text-right font-semibold text-[var(--color-text)]">{order.contact_email}</dd></div>}
            <div className="flex justify-between gap-4"><dt className="text-[var(--color-text-secondary)]">Payment</dt><dd className="text-right font-semibold text-[var(--color-text)]">{paymentStatusLabels[order.payment_status] ?? order.payment_status}</dd></div>
            <div className="flex justify-between gap-4"><dt className="text-[var(--color-text-secondary)]">Fulfilment</dt><dd className="text-right font-semibold text-[var(--color-text)]">{fulfilmentStatusLabels[order.fulfilment_status] ?? order.fulfilment_status}</dd></div>
            {order.submitted_by && <div className="flex justify-between gap-4"><dt className="text-[var(--color-text-secondary)]">Submitted by</dt><dd className="text-right font-semibold text-[var(--color-text)]">{order.submitted_by}</dd></div>}
            {order.approved_by && <div className="flex justify-between gap-4"><dt className="text-[var(--color-text-secondary)]">Approved by</dt><dd className="text-right font-semibold text-[var(--color-text)]">{order.approved_by}</dd></div>}
          </dl>
          {order.notes && (
            <div className="mt-3">
              <h3 className="sd-eyebrow">Notes</h3>
              <p className="sd-body mt-1 text-[var(--color-text)]">{order.notes}</p>
            </div>
          )}
          <dl className="mt-3 grid gap-1 border-t border-[var(--color-border)] pt-3 text-sm">
            <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Meals subtotal</dt><dd className="font-semibold">{formatMoney(order.subtotal)}</dd></div>
            <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Delivery</dt><dd className="font-semibold">{formatMoney(order.delivery_fee)}</dd></div>
            <div className="flex justify-between"><dt className="font-bold text-[var(--color-text)]">Total</dt><dd className="text-base font-bold text-[var(--color-text)]">{formatMoney(order.total)}</dd></div>
          </dl>
          {order.delivery_breakdown.length > 0 && (
            <div className="mt-3">
              <h3 className="sd-eyebrow">Delivery charges</h3>
              <ul className="mt-1 grid gap-1 text-sm text-[var(--color-text-secondary)]">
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

        <section>
          <h2 className="sd-eyebrow mb-3">Service dates</h2>
          <div className="grid gap-3">
            {order.days.map((day) => (
              <article key={day.id} className="sd-panel">
                <div className="flex flex-wrap items-start justify-between gap-2">
                  <div>
                    <h3 className="sd-headline-sm">{formatDate(day.service_date)}</h3>
                    <p className="text-xs text-[var(--color-text-secondary)]">
                      {day.fulfilment_method === "delivery"
                        ? `Delivery${day.delivery_location ? ` · ${day.delivery_location.label}` : ""}${day.delivery_zone ? ` · ${day.delivery_zone}` : ""}`
                        : "Collection"}
                      {day.delivery_fee !== "0.00" && day.fulfilment_method === "delivery" ? ` · ${formatMoney(day.delivery_fee)}` : ""}
                    </p>
                    {day.delivery_address && <p className="text-xs text-[var(--color-text-secondary)]">{day.delivery_address}</p>}
                    {day.delivery_instructions && <p className="text-xs text-[var(--color-text-secondary)]">Instructions: {day.delivery_instructions}</p>}
                  </div>
                  <span className="sd-chip">{occurrenceStatusLabels[day.status] ?? day.status}</span>
                </div>
                <ul className="mt-2 divide-y divide-[var(--color-border)]">
                  {day.items.map((item) => (
                    <li key={item.id} className="space-y-1 py-3">
                      <div className="flex flex-wrap items-start justify-between gap-2">
                        <div>
                          <p className="font-semibold text-[var(--color-text)]">{item.quantity} × {item.item_name}</p>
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
          </div>
        </section>

        {order.quotation && (
          <section className={`sd-panel ${order.quotation.status === "issued" ? "border-[color-mix(in_srgb,var(--color-accent)_40%,transparent)]" : ""}`}>
            <div className="flex flex-wrap items-start justify-between gap-2">
              <div>
                <h2 className="sd-headline-md">Quotation {order.quotation.document_number}</h2>
                <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
                  {quotationStatusLabels[order.quotation.status] ?? order.quotation.status}
                  {order.quotation.revision > 1 ? ` · revision ${order.quotation.revision}` : ""}
                  {order.quotation.expiry_date ? ` · valid until ${formatDate(order.quotation.expiry_date)}` : ""}
                </p>
              </div>
              <span className="font-bold text-[var(--color-text)]">{formatMoney(order.quotation.total)}</span>
            </div>
            {order.quotation.lines.length > 0 && (
              <ul className="mt-3 divide-y divide-[var(--color-border)] text-sm">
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
            {order.quotation.terms && <p className="sd-hint mt-2">{order.quotation.terms}</p>}
            {abilities?.respond_quotation && (
              <div className="mt-3 flex flex-wrap gap-2">
                <button type="button" disabled={busy} onClick={() => respondQuotation("accept")} className="sd-btn sd-btn--primary">Accept quotation</button>
                <button type="button" disabled={busy} onClick={() => setRevising((current) => !current)} className="sd-btn sd-btn--secondary">Request revision…</button>
              </div>
            )}
            {revising && (
              <div className="mt-3 w-full space-y-2">
                <label className="sd-field">
                  <span className="sd-field-label">What should be revised?</span>
                  <textarea rows={2} className="sd-textarea" value={revisionNote} onChange={(event) => setRevisionNote(event.target.value)} />
                </label>
                <button type="button" disabled={busy || revisionNote.trim().length < 3} onClick={() => respondQuotation("decline")} className="sd-btn sd-btn--danger">Send revision request</button>
              </div>
            )}
          </section>
        )}

        <section className="sd-panel">
          <h2 className="sd-eyebrow">Payment</h2>
          {order.invoice ? (
            <>
              <p className="sd-body mt-2 text-[var(--color-text-secondary)]">
                Invoice {order.invoice.document_number} · {order.invoice.status} · {formatMoney(order.invoice.total)}
              </p>
              <dl className="mt-2 grid gap-1 text-sm">
                <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Invoice total</dt><dd className="font-semibold">{formatMoney(order.financials.invoice_total)}</dd></div>
                <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Verified payments</dt><dd className="font-semibold">{formatMoney(order.financials.allocated_amount)}</dd></div>
                <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Credit applied</dt><dd className="font-semibold">{formatMoney(order.financials.credit_applied_amount)}</dd></div>
                <div className="flex justify-between"><dt className="font-bold text-[var(--color-text)]">Outstanding</dt><dd className="font-bold text-[var(--color-text)]">{formatMoney(order.financials.outstanding_balance)}</dd></div>
              </dl>
            </>
          ) : (
            <p className="sd-body mt-2 text-[var(--color-text-secondary)]">The restaurant has not issued an invoice for this order yet.</p>
          )}
        </section>

        {order.history.length > 0 && (
          <section className="sd-panel">
            <h2 className="sd-eyebrow">History</h2>
            <ol className="mt-2 grid gap-2 text-sm">
              {order.history.map((event, index) => (
                <li key={index} className="flex flex-wrap items-start justify-between gap-2">
                  <span className="text-[var(--color-text)]">{actionLabel(event.action)}</span>
                  <span className="text-xs text-[var(--color-text-secondary)]">{formatDateTime(event.created_at)}</span>
                </li>
              ))}
            </ol>
          </section>
        )}
      </MotionPage>
    </div>
  );
}
