import { useCallback, useEffect, useState } from "react";
import ServiceFinancialCard from "@/components/services/ServiceFinancialCard";
import { financialsFromBalance } from "@/lib/serviceFinancials";
import api from "@/lib/api";
import CorporateQuotationPanel, { type QuotationOrder } from "@/components/admin/CorporateQuotationPanel";
import OrganisationApprovalPolicyPanel from "@/components/admin/OrganisationApprovalPolicyPanel";
import { useFocusHighlight } from "@/hooks/useFocusHighlight";

type DayItem = { item_name: string; unit_price: string; quantity: number; line_total: string; recipient_name: string | null; recipient_phone: string | null; notes: string | null };
type Day = { id: number; occurrence: string; service_date: string; fulfilment_method: string; delivery_zone: string | null; delivery_address: string | null; delivery_fee: string; items: DayItem[] };
type DeliveryRow = { service_date: string | null; delivery_zone: string | null; delivery_address: string | null; delivery_fee: string };
type Order = {
  id: number; reference: string; status: string; approval_required: boolean;
  organisation: { id: number; name: string; reference: string } | null;
  organisation_status?: string | null;
  weekly_menu: { title: string; week_start: string; week_end: string } | null;
  contact_name: string; contact_phone: string; contact_email: string | null;
  notes: string | null; internal_notes: string | null;
  subtotal: string; delivery_fee: string; delivery_breakdown: DeliveryRow[]; total: string; currency: string;
  days: Day[];
  order: { order_number: string; status: string; payment_status: string } | null;
  invoice: { id: number; document_number: string; status: string; total: string } | null;
  quotation: QuotationOrder["quotation"];
  financials: { invoice_total: string; allocated_amount: string; credit_applied_amount: string; settled_amount: string; outstanding_balance: string; payment_state: string };
  history: { action: string; actor_type: string; from_status: string | null; to_status: string | null; created_at: string | null; metadata: Record<string, unknown> | null }[];
  submitted_by: string | null; approved_by: string | null;
  assigned_staff: { id: number; name: string } | null;
  submitted_at: string | null; approved_at: string | null; rejection_reason: string | null; created_at: string | null;
};
type Staff = { id: number; name: string; email: string };

const statusLabels: Record<string, string> = { pending_approval: "Awaiting approval", approved: "Approved", rejected: "Rejected", cancelled: "Cancelled" };
const paymentLabels: Record<string, string> = { unpaid: "Unpaid", partially_paid: "Part paid", fully_paid: "Paid" };

export default function AdminCorporateOrdersPage() {
  const [orders, setOrders] = useState<Order[]>([]);
  const [staff, setStaff] = useState<Staff[]>([]);
  const [selected, setSelected] = useState<Order | null>(null);
  const [status, setStatus] = useState("");
  const [search, setSearch] = useState("");
  const [serviceFrom, setServiceFrom] = useState("");
  const [serviceTo, setServiceTo] = useState("");
  const [internalNotes, setInternalNotes] = useState("");
  const focusedOrderId = useFocusHighlight("order");
  const [assignedStaffId, setAssignedStaffId] = useState("");
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const response = await api.get<{ data: Order[] }>("/admin/corporate-orders", {
        params: {
          per_page: 50,
          ...(status ? { status } : {}),
          ...(search.trim() ? { search: search.trim() } : {}),
          ...(serviceFrom ? { service_from: serviceFrom } : {}),
          ...(serviceTo ? { service_to: serviceTo } : {}),
        },
      });
      setOrders(response.data.data);
    } catch {
      setError("Corporate orders could not be loaded. Check your permissions.");
    } finally {
      setLoading(false);
    }
  }, [status, search, serviceFrom, serviceTo]);

  useEffect(() => { void load(); }, [load]);
  useEffect(() => {
    api.get<{ data: Staff[] }>("/admin/corporate-orders/staff").then((response) => setStaff(response.data.data)).catch(() => setStaff([]));
  }, []);

  // A notification's contextual action opens the exact corporate order.
  useEffect(() => {
    if (focusedOrderId) void open({ id: focusedOrderId });
  }, [focusedOrderId]);

  async function open(order: Pick<Order, "id">) {
    setError(""); setNotice("");
    try {
      const response = await api.get<{ data: Order }>(`/admin/corporate-orders/${order.id}`);
      setSelected(response.data.data);
      setInternalNotes(response.data.data.internal_notes ?? "");
      setAssignedStaffId(response.data.data.assigned_staff ? String(response.data.data.assigned_staff.id) : "");
    } catch {
      setError("The corporate order detail could not be loaded.");
    }
  }

  async function saveInternal() {
    if (!selected) return;
    setBusy(true); setError(""); setNotice("");
    try {
      const response = await api.patch<{ data: Order }>(`/admin/corporate-orders/${selected.id}/internal`, {
        internal_notes: internalNotes.trim() || null,
        assigned_staff_id: assignedStaffId ? Number(assignedStaffId) : null,
      });
      setSelected(response.data.data);
      setNotice("Internal planning saved.");
      await load();
    } catch (exception) {
      const message = (exception as { response?: { data?: { message?: string } } }).response?.data?.message;
      setError(message ?? "Internal planning could not be saved.");
    } finally {
      setBusy(false);
    }
  }

  async function issueInvoice() {
    if (!selected) return;
    setBusy(true); setError(""); setNotice("");
    try {
      const response = await api.post<{ data: Order; invoice: { document_number: string } }>(`/admin/corporate-orders/${selected.id}/invoice`);
      setSelected(response.data.data);
      setNotice(`Invoice ${response.data.invoice.document_number} issued.`);
      await load();
    } catch (exception) {
      const message = (exception as { response?: { data?: { message?: string } } }).response?.data?.message;
      setError(message ?? "The invoice could not be issued.");
    } finally {
      setBusy(false);
    }
  }

  async function syncPayment() {
    if (!selected) return;
    setBusy(true); setError(""); setNotice("");
    try {
      const response = await api.post<{ data: Order }>(`/admin/corporate-orders/${selected.id}/sync-payment`);
      setSelected(response.data.data);
      setNotice("Payment status refreshed from verified allocations.");
      await load();
    } catch {
      setError("The payment status could not be refreshed.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="mx-auto max-w-6xl space-y-5 px-4 py-6">
      <div>
        <h1 className="text-2xl font-bold text-[var(--color-text)]">Corporate meal orders</h1>
        <p className="text-sm text-[var(--color-text-secondary)]">Review weekly orders, recipients, approvals, invoices and verified balances.</p>
      </div>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}
      {notice && <p role="status" className="rounded-xl bg-[var(--color-success)]/10 p-4 text-sm text-[var(--color-success)]">{notice}</p>}

      <OrganisationApprovalPolicyPanel />

      <section className="grid gap-2 rounded-2xl border bg-[var(--color-surface)] p-4 sm:grid-cols-4" style={{ borderColor: "var(--color-border)" }}>
        <label className="text-xs font-semibold text-[var(--color-text-secondary)]">Status
          <select value={status} onChange={(event) => setStatus(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border bg-[var(--color-input-background)] px-2 text-sm" style={{ borderColor: "var(--color-border)" }}>
            <option value="">All</option>
            {Object.entries(statusLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
          </select>
        </label>
        <label className="text-xs font-semibold text-[var(--color-text-secondary)]">Service from
          <input type="date" value={serviceFrom} onChange={(event) => setServiceFrom(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border bg-[var(--color-input-background)] px-2 text-sm" style={{ borderColor: "var(--color-border)" }} />
        </label>
        <label className="text-xs font-semibold text-[var(--color-text-secondary)]">Service to
          <input type="date" value={serviceTo} onChange={(event) => setServiceTo(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border bg-[var(--color-input-background)] px-2 text-sm" style={{ borderColor: "var(--color-border)" }} />
        </label>
        <label className="text-xs font-semibold text-[var(--color-text-secondary)]">Search
          <input value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Reference, organisation, contact" className="mt-1 min-h-10 w-full rounded-lg border bg-[var(--color-input-background)] px-2 text-sm" style={{ borderColor: "var(--color-border)" }} />
        </label>
      </section>

      <div className="grid gap-4 lg:grid-cols-[1fr_1.2fr]">
        <div className="space-y-2">
          {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading corporate orders…</p>}
          {!loading && orders.length === 0 && <p className="rounded-xl border bg-[var(--color-surface)] p-4 text-sm text-[var(--color-text-secondary)]" style={{ borderColor: "var(--color-border)" }}>No corporate orders match these filters.</p>}
          {orders.map((order) => (
            <button key={order.id} type="button" onClick={() => void open(order)}
              className={`w-full rounded-xl border bg-[var(--color-surface)] p-3 text-left ${selected?.id === order.id ? "border-[var(--color-accent)]" : ""}`}
              style={{ borderColor: selected?.id === order.id ? undefined : "var(--color-border)" }}>
              <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="font-mono text-xs text-[var(--color-text-secondary)]">{order.reference}</span>
                <span className="rounded-full bg-[var(--color-accent)]/10 px-2 py-0.5 text-xs font-bold text-[var(--color-accent)]">{statusLabels[order.status] ?? order.status}</span>
              </div>
              <p className="font-semibold text-[var(--color-text)]">{order.organisation?.name}</p>
              <p className="text-xs text-[var(--color-text-secondary)]">{order.days.length} date(s) · GH₵ {order.total} · {paymentLabels[order.financials.payment_state] ?? order.financials.payment_state}</p>
            </button>
          ))}
        </div>

        <div className="space-y-3">
          {!selected && <p className="rounded-xl border bg-[var(--color-surface)] p-4 text-sm text-[var(--color-text-secondary)]" style={{ borderColor: "var(--color-border)" }}>Select an order to review it.</p>}
          {selected && (
            <section className="space-y-4 rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                  <h2 className="text-lg font-bold text-[var(--color-text)]">{selected.reference}</h2>
                  <p className="text-sm text-[var(--color-text-secondary)]">{selected.organisation?.name} · {selected.weekly_menu?.title}</p>
                  <p className="text-xs text-[var(--color-text-secondary)]">Submitted by {selected.submitted_by ?? "—"}{selected.approved_by ? ` · approved by ${selected.approved_by}` : ""}</p>
                </div>
                <span className="rounded-full bg-[var(--color-accent)]/10 px-3 py-1 text-xs font-bold text-[var(--color-accent)]">{statusLabels[selected.status] ?? selected.status}</span>
              </div>

              {selected.invoice && (
                <ServiceFinancialCard
                  serviceStatus={(selected.order?.status ?? selected.status).replace(/_/g, " ")}
                  financials={financialsFromBalance(selected.financials, true, selected.order?.status === "completed")}
                />
              )}

              <div className="text-sm text-[var(--color-text)]">
                <p>{selected.contact_name} · {selected.contact_phone}{selected.contact_email ? ` · ${selected.contact_email}` : ""}</p>
                {selected.notes && <p className="text-[var(--color-text-secondary)]">Customer notes: {selected.notes}</p>}
                {selected.rejection_reason && <p className="text-[var(--color-danger)]">Rejection: {selected.rejection_reason}</p>}
              </div>

              <div className="space-y-2">
                {selected.days.map((day) => (
                  <div key={day.id} className="rounded-xl border p-3" style={{ borderColor: "var(--color-border)" }}>
                    <div className="flex flex-wrap justify-between gap-2 text-sm">
                      <span className="font-semibold text-[var(--color-text)]">
                        {day.service_date}
                        {selected.days.filter((row) => row.service_date === day.service_date).length > 1 && day.fulfilment_method === "delivery"
                          ? ` · delivery ${selected.days.filter((row) => row.service_date === day.service_date).findIndex((row) => row.id === day.id) + 1}`
                          : ""}
                      </span>
                      <span className="text-xs text-[var(--color-text-secondary)]">{day.fulfilment_method === "delivery" ? `Delivery${day.delivery_zone ? ` · ${day.delivery_zone}` : ""} · GH₵ ${day.delivery_fee}` : "Collection"}</span>
                    </div>
                    {day.delivery_address && <p className="text-xs text-[var(--color-text-secondary)]">{day.delivery_address}</p>}
                    <ul className="mt-1 space-y-1 text-sm">
                      {day.items.map((item, index) => (
                        <li key={index} className="flex flex-wrap justify-between gap-2">
                          <span>{item.quantity} × {item.item_name}{item.recipient_name ? ` — ${item.recipient_name}${item.recipient_phone ? ` (${item.recipient_phone})` : ""}` : ""}</span>
                          <span className="font-semibold">GH₵ {item.line_total}</span>
                        </li>
                      ))}
                    </ul>
                  </div>
                ))}
              </div>

              <dl className="grid grid-cols-2 gap-1 border-t pt-2 text-sm" style={{ borderColor: "var(--color-border)" }}>
                <dt className="text-[var(--color-text-secondary)]">Meals subtotal</dt><dd className="text-right font-semibold">GH₵ {selected.subtotal}</dd>
                <dt className="text-[var(--color-text-secondary)]">Delivery</dt><dd className="text-right font-semibold">GH₵ {selected.delivery_fee}</dd>
                <dt className="font-bold">Total</dt><dd className="text-right font-bold">GH₵ {selected.total}</dd>
                <dt className="text-[var(--color-text-secondary)]">Invoice</dt><dd className="text-right font-semibold">{selected.invoice ? `${selected.invoice.document_number} (${selected.invoice.status})` : "Not issued"}</dd>
                <dt className="text-[var(--color-text-secondary)]">Verified payments</dt><dd className="text-right font-semibold">GH₵ {selected.financials.allocated_amount}</dd>
                <dt className="text-[var(--color-text-secondary)]">Credit applied</dt><dd className="text-right font-semibold">GH₵ {selected.financials.credit_applied_amount}</dd>
                <dt className="font-bold">Outstanding</dt><dd className="text-right font-bold">GH₵ {selected.financials.outstanding_balance}</dd>
              </dl>

              {selected.delivery_breakdown.length > 0 && (
                <div className="rounded-xl border p-3" style={{ borderColor: "var(--color-border)" }}>
                  <p className="text-sm font-bold text-[var(--color-text)]">Delivery charges</p>
                  <ul className="mt-1 space-y-1 text-xs text-[var(--color-text-secondary)]">
                    {selected.delivery_breakdown.map((row, index) => (
                      <li key={index} className="flex flex-wrap justify-between gap-2">
                        <span>{row.service_date} · {row.delivery_zone ?? "Delivery zone"}{row.delivery_address ? ` · ${row.delivery_address}` : ""}</span>
                        <span className="font-semibold text-[var(--color-text)]">GH₵ {row.delivery_fee}</span>
                      </li>
                    ))}
                  </ul>
                </div>
              )}

              <CorporateQuotationPanel
                order={selected}
                onUpdated={(next) => { setSelected(next as unknown as Order); void load(); }}
              />

              <div className="flex flex-wrap gap-2">
                <button type="button" disabled={busy || !!selected.invoice || !!selected.quotation || !selected.order} onClick={() => void issueInvoice()} className="min-h-10 rounded-xl bg-[var(--color-accent)] px-3 text-sm font-bold text-white disabled:opacity-50">Issue invoice</button>
                <button type="button" disabled={busy || !selected.invoice} onClick={() => void syncPayment()} className="min-h-10 rounded-xl border px-3 text-sm font-semibold disabled:opacity-50" style={{ borderColor: "var(--color-border)" }}>Refresh payment</button>
                {selected.order && <span className="self-center text-xs text-[var(--color-text-secondary)]">Order {selected.order.order_number} · {selected.order.status} · payment {selected.order.payment_status}</span>}
              </div>

              <div className="space-y-2 rounded-xl border p-3" style={{ borderColor: "var(--color-border)" }}>
                <p className="text-sm font-bold text-[var(--color-text)]">Internal planning</p>
                <textarea value={internalNotes} onChange={(event) => setInternalNotes(event.target.value)} rows={3} maxLength={3000} placeholder="Internal notes are never shown to the customer."
                  className="w-full rounded-lg border bg-[var(--color-input-background)] px-3 py-2 text-sm" style={{ borderColor: "var(--color-border)" }} />
                <label className="block text-xs font-semibold text-[var(--color-text-secondary)]">Assigned staff
                  <select value={assignedStaffId} onChange={(event) => setAssignedStaffId(event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border bg-[var(--color-input-background)] px-2 text-sm" style={{ borderColor: "var(--color-border)" }}>
                    <option value="">Unassigned</option>
                    {staff.map((member) => <option key={member.id} value={member.id}>{member.name}</option>)}
                  </select>
                </label>
                <button type="button" disabled={busy} onClick={() => void saveInternal()} className="min-h-10 rounded-xl border px-3 text-sm font-semibold disabled:opacity-50" style={{ borderColor: "var(--color-border)" }}>Save planning</button>
              </div>

              <div>
                <p className="text-sm font-bold text-[var(--color-text)]">Approval &amp; change history</p>
                <ul className="mt-1 space-y-1 text-xs text-[var(--color-text-secondary)]">
                  {selected.history.map((event, index) => (
                    <li key={index}>{event.action} · {event.actor_type}{event.to_status ? ` → ${event.to_status}` : ""} · {event.created_at ? new Date(event.created_at).toLocaleString() : ""}</li>
                  ))}
                </ul>
              </div>
            </section>
          )}
        </div>
      </div>
    </div>
  );
}
