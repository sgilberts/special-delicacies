import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ChefHat } from "lucide-react";
import ServiceFinancialCard from "@/components/services/ServiceFinancialCard";
import { financialsFromBalance } from "@/lib/serviceFinancials";
import api from "@/lib/api";
import { useFocusHighlight } from "@/hooks/useFocusHighlight";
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

type Staff = { id: number; name: string; email: string };
type School = { id: number; name: string; reference: string };

const border = { borderColor: "var(--color-border)" } as const;
const field = "min-h-10 w-full rounded-xl border bg-[var(--color-surface)] px-3 text-sm text-[var(--color-text)] outline-none focus:border-[var(--color-accent)]";
const card = "space-y-4 rounded-2xl border bg-[var(--color-surface)] p-5";
const secondary = "inline-flex min-h-9 items-center rounded-lg border px-3 text-xs font-semibold text-[var(--color-text-secondary)]";
const primary = "inline-flex min-h-10 items-center rounded-xl bg-[var(--color-accent)] px-4 text-sm font-semibold text-white";

const statusClass: Record<string, string> = {
  pending_approval: "bg-[var(--color-warning)]/10 text-[var(--color-warning)]",
  approved: "bg-[var(--color-success)]/10 text-[var(--color-success)]",
  rejected: "bg-[var(--color-danger)]/10 text-[var(--color-danger)]",
  cancelled: "bg-[var(--color-surface-muted,rgba(0,0,0,0.05))] text-[var(--color-text-secondary)]",
};

export default function AdminSchoolOrdersPage() {
  const [orders, setOrders] = useState<SchoolOrder[]>([]);
  const [schools, setSchools] = useState<School[]>([]);
  const [staff, setStaff] = useState<Staff[]>([]);
  const [selected, setSelected] = useState<SchoolOrder | null>(null);
  const [status, setStatus] = useState("");
  const [organisationId, setOrganisationId] = useState("");
  const [serviceDate, setServiceDate] = useState("");
  const [internalNotes, setInternalNotes] = useState("");
  const [assignedStaffId, setAssignedStaffId] = useState("");
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get<{ data: SchoolOrder[] }>("/admin/school-orders", {
        params: {
          per_page: 50,
          ...(status ? { status } : {}),
          ...(organisationId ? { organisation_id: Number(organisationId) } : {}),
          ...(serviceDate ? { service_date: serviceDate } : {}),
        },
      });
      setOrders(response.data.data);
    } catch {
      setError("School orders could not be loaded. Check your permissions.");
    } finally {
      setLoading(false);
    }
  }, [status, organisationId, serviceDate]);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    api.get<{ data: School[] }>("/admin/schools", { params: { per_page: 100 } })
      .then((response) => setSchools(response.data.data))
      .catch(() => setSchools([]));
    api.get<{ data: Staff[] }>("/admin/school-orders/staff")
      .then((response) => setStaff(response.data.data))
      .catch(() => setStaff([]));
  }, []);

  // Notification and dashboard links open the exact school order.
  const focusedOrderId = useFocusHighlight("order");
  useEffect(() => {
    if (focusedOrderId) void open({ id: focusedOrderId });
  }, [focusedOrderId]);

  async function open(order: Pick<SchoolOrder, "id">) {
    setError("");
    setNotice("");
    try {
      const response = await api.get<{ data: SchoolOrder }>(`/admin/school-orders/${order.id}`);
      setSelected(response.data.data);
      setInternalNotes(response.data.data.internal_notes ?? "");
      setAssignedStaffId(response.data.data.assigned_staff ? String(response.data.data.assigned_staff.id) : "");
    } catch {
      setError("The school order detail could not be loaded.");
    }
  }

  async function run(action: () => Promise<{ message?: string; data?: SchoolOrder } | void>, fallbackMessage: string) {
    setBusy(true);
    setError("");
    setNotice("");
    try {
      const result = await action();
      if (result && result.data) {
        setSelected(result.data);
        setInternalNotes(result.data.internal_notes ?? "");
        setAssignedStaffId(result.data.assigned_staff ? String(result.data.assigned_staff.id) : "");
      }
      setNotice((result && result.message) || fallbackMessage);
      await load();
    } catch (exception) {
      const message = (exception as { response?: { data?: { message?: string } } }).response?.data?.message;
      setError(message ?? "That action could not be completed.");
    } finally {
      setBusy(false);
    }
  }

  function saveInternal() {
    if (!selected) return;
    void run(
      () =>
        api.patch<{ message: string; data: SchoolOrder }>(`/admin/school-orders/${selected.id}/internal`, {
          internal_notes: internalNotes.trim() || null,
          assigned_staff_id: assignedStaffId ? Number(assignedStaffId) : null,
        }).then((response) => response.data),
      "Internal planning saved.",
    );
  }

  function issueInvoice() {
    if (!selected) return;
    void run(
      () => api.post<{ message: string; data: SchoolOrder }>(`/admin/school-orders/${selected.id}/invoice`).then((response) => response.data),
      "Invoice issued.",
    );
  }

  function syncPayment() {
    if (!selected) return;
    void run(
      () => api.post<{ message: string; data: SchoolOrder }>(`/admin/school-orders/${selected.id}/sync-payment`).then((response) => response.data),
      "Payment status refreshed.",
    );
  }

  function quotationStep(step: "prepare" | "issue" | "promote") {
    if (!selected) return;
    const paths = {
      prepare: `/admin/school-orders/${selected.id}/quotation`,
      issue: `/admin/school-orders/${selected.id}/quotation/issue`,
      promote: `/admin/school-orders/${selected.id}/quotation/promote`,
    };
    void run(
      () => api.post<{ message: string; data: SchoolOrder }>(paths[step]).then((response) => response.data),
      step === "prepare" ? "Quotation prepared." : step === "issue" ? "Quotation issued." : "Quotation promoted to an invoice.",
    );
  }

  function setOccurrenceStatus(dayId: number, next: string) {
    if (!selected) return;
    void run(
      () =>
        api.patch<{ message: string; data: SchoolOrder }>(`/admin/school-orders/${selected.id}/occurrences/${dayId}`, {
          status: next,
        }).then((response) => response.data),
      "Delivery occurrence updated.",
    );
  }

  return (
    <main className="mx-auto max-w-6xl space-y-5 px-4 py-6 sm:px-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-[var(--color-text)]">School meal orders</h1>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
            Approve school orders, plan delivery occurrences and raise quotations or invoices.
          </p>
        </div>
        <Link to="/admin/school-orders/production" className={`${primary} gap-2 no-underline`}>
          <ChefHat className="h-4 w-4" /> Kitchen production
        </Link>
      </div>

      <section className={`${card} grid gap-3 sm:grid-cols-3`} style={border}>
        <label className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
          Status
          <select className={`${field} mt-1`} style={border} value={status} onChange={(event) => setStatus(event.target.value)}>
            <option value="">All statuses</option>
            {Object.entries(orderStatusLabels).map(([value, label]) => (
              <option key={value} value={value}>{label}</option>
            ))}
          </select>
        </label>
        <label className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
          School
          <select className={`${field} mt-1`} style={border} value={organisationId} onChange={(event) => setOrganisationId(event.target.value)}>
            <option value="">All schools</option>
            {schools.map((school) => (
              <option key={school.id} value={school.id}>{school.name}</option>
            ))}
          </select>
        </label>
        <label className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
          Service date
          <input type="date" className={`${field} mt-1`} style={border} value={serviceDate} onChange={(event) => setServiceDate(event.target.value)} />
        </label>
      </section>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-3 text-sm text-[var(--color-danger)]">{error}</p>}
      {notice && <p className="rounded-xl bg-[var(--color-success)]/10 p-3 text-sm text-[var(--color-success)]">{notice}</p>}

      <div className="grid gap-5 lg:grid-cols-[1fr_1.2fr]">
        <section className="space-y-3">
          {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading school orders…</p>}
          {!loading && orders.length === 0 && (
            <p className="rounded-xl border bg-[var(--color-surface)] p-5 text-sm text-[var(--color-text-secondary)]" style={border}>
              No school orders match these filters.
            </p>
          )}
          {orders.map((order) => (
            <button
              key={order.id}
              type="button"
              onClick={() => open(order)}
              className={`${card} w-full text-left ${selected?.id === order.id ? "border-[var(--color-accent)]" : ""}`}
              style={selected?.id === order.id ? undefined : border}
            >
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                  <p className="font-bold text-[var(--color-text)]">{order.organisation?.name ?? "School"}</p>
                  <p className="text-xs text-[var(--color-text-secondary)]">
                    {order.reference} · {order.weekly_menu?.title ?? "Weekly order"} · {order.service_date_count} service date{order.service_date_count === 1 ? "" : "s"}
                  </p>
                </div>
                <span className={`rounded-full px-3 py-1 text-xs font-bold ${statusClass[order.status] ?? ""}`}>
                  {orderStatusLabels[order.status] ?? order.status}
                </span>
              </div>
              <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-[var(--color-text-secondary)]">
                <span>Submitted {formatDate(order.submitted_at ?? order.created_at)}</span>
                <span className="font-bold text-[var(--color-text)]">{formatMoney(order.total)}</span>
              </div>
              <div className="flex flex-wrap gap-1 text-[11px] font-semibold">
                <span className="rounded-full bg-[var(--color-surface-muted,rgba(0,0,0,0.05))] px-2 py-0.5 text-[var(--color-text-secondary)]">
                  {paymentStatusLabels[order.payment_status] ?? order.payment_status}
                </span>
                <span className="rounded-full bg-[var(--color-surface-muted,rgba(0,0,0,0.05))] px-2 py-0.5 text-[var(--color-text-secondary)]">
                  {fulfilmentStatusLabels[order.fulfilment_status] ?? order.fulfilment_status}
                </span>
                {order.dietary_summary.safety_critical_count > 0 && (
                  <span className="rounded-full bg-[var(--color-danger)]/10 px-2 py-0.5 text-[var(--color-danger)]">
                    {order.dietary_summary.safety_critical_count} safety critical
                  </span>
                )}
              </div>
            </button>
          ))}
        </section>

        <section className="space-y-4">
          {!selected && (
            <p className="rounded-xl border bg-[var(--color-surface)] p-5 text-sm text-[var(--color-text-secondary)]" style={border}>
              Select an order to see its detail, dietary instructions and planning controls.
            </p>
          )}

          {selected && (
            <>
              <section className={card} style={border}>
                <div className="flex flex-wrap items-start justify-between gap-2">
                  <div>
                    <h2 className="text-lg font-bold text-[var(--color-text)]">{selected.reference}</h2>
                    <p className="text-xs text-[var(--color-text-secondary)]">
                      {selected.organisation?.name} · {selected.weekly_menu?.title ?? "Weekly order"}
                    </p>
                  </div>
                  <span className={`rounded-full px-3 py-1 text-xs font-bold ${statusClass[selected.status] ?? ""}`}>
                    {orderStatusLabels[selected.status] ?? selected.status}
                  </span>
                </div>
                <dl className="grid gap-x-4 gap-y-1 text-sm sm:grid-cols-2">
                  <div className="flex justify-between gap-2"><dt className="text-[var(--color-text-secondary)]">Contact</dt><dd className="text-right font-semibold">{selected.contact_name}</dd></div>
                  <div className="flex justify-between gap-2"><dt className="text-[var(--color-text-secondary)]">Phone</dt><dd className="text-right font-semibold">{selected.contact_phone}</dd></div>
                  <div className="flex justify-between gap-2"><dt className="text-[var(--color-text-secondary)]">Payment</dt><dd className="text-right font-semibold">{paymentStatusLabels[selected.payment_status] ?? selected.payment_status}</dd></div>
                  <div className="flex justify-between gap-2"><dt className="text-[var(--color-text-secondary)]">Total</dt><dd className="text-right font-semibold">{formatMoney(selected.total)}</dd></div>
                  <div className="flex justify-between gap-2"><dt className="text-[var(--color-text-secondary)]">Submitted by</dt><dd className="text-right font-semibold">{selected.submitted_by ?? "—"}</dd></div>
                  <div className="flex justify-between gap-2"><dt className="text-[var(--color-text-secondary)]">Approved by</dt><dd className="text-right font-semibold">{selected.approved_by ?? "—"}</dd></div>
                </dl>
                {selected.invoice && (
                  <ServiceFinancialCard
                    serviceStatus={fulfilmentStatusLabels[selected.fulfilment_status] ?? selected.fulfilment_status}
                    financials={financialsFromBalance(selected.financials, true, selected.fulfilment_status === "completed" || selected.order?.status === "completed")}
                  />
                )}
                {selected.notes && <p className="text-sm text-[var(--color-text-secondary)]">School notes: {selected.notes}</p>}
                {selected.rejection_reason && <p className="text-sm text-[var(--color-danger)]">Rejected: {selected.rejection_reason}</p>}
              </section>

              {selected.dietary_summary.safety_critical_count + selected.dietary_summary.advisory_count > 0 && (
                <section className={`${card} ${selected.dietary_summary.safety_critical_count > 0 ? "border-[var(--color-danger)]/40" : ""}`} style={selected.dietary_summary.safety_critical_count > 0 ? undefined : border}>
                  <h3 className="text-sm font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Dietary instructions</h3>
                  <OrderDietaryInstructions instructions={[...selected.dietary_summary.safety_critical, ...selected.dietary_summary.advisory]} />
                  <p className="text-xs text-[var(--color-text-secondary)]">{selected.dietary_summary.notice}</p>
                </section>
              )}

              <section className={card} style={border}>
                <h3 className="text-sm font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Service dates</h3>
                {selected.days.map((day) => (
                  <div key={day.id} className="space-y-2 border-t pt-3 first:border-t-0 first:pt-0" style={border}>
                    <div className="flex flex-wrap items-start justify-between gap-2">
                      <div>
                        <p className="font-semibold text-[var(--color-text)]">{formatDate(day.service_date)}</p>
                        <p className="text-xs text-[var(--color-text-secondary)]">
                          {day.fulfilment_method === "delivery"
                            ? `Delivery${day.delivery_location ? ` · ${day.delivery_location.label}` : ""}${day.delivery_zone ? ` · ${day.delivery_zone}` : ""}`
                            : "Collection"}
                        </p>
                      </div>
                      <select
                        className="min-h-9 rounded-lg border bg-[var(--color-surface)] px-2 text-xs font-semibold text-[var(--color-text)]"
                        style={border}
                        value={day.status}
                        disabled={busy}
                        onChange={(event) => setOccurrenceStatus(day.id, event.target.value)}
                      >
                        {Object.entries(occurrenceStatusLabels).map(([value, label]) => (
                          <option key={value} value={value}>{label}</option>
                        ))}
                      </select>
                    </div>
                    <ul className="space-y-1 text-sm">
                      {day.items.map((item) => (
                        <li key={item.id} className="flex flex-wrap justify-between gap-2">
                          <span>
                            {item.quantity} × {item.item_name}
                            <span className="text-xs text-[var(--color-text-secondary)]">
                              {" "}
                              · {[item.meal_group?.label, item.student_label].filter(Boolean).join(" · ") || "Whole school"}
                            </span>
                          </span>
                          <span className="font-semibold">{formatMoney(item.line_total)}</span>
                        </li>
                      ))}
                    </ul>
                  </div>
                ))}
              </section>

              <section className={card} style={border}>
                <h3 className="text-sm font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Internal planning</h3>
                <label className="block text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
                  Assigned staff
                  <select className={`${field} mt-1`} style={border} value={assignedStaffId} onChange={(event) => setAssignedStaffId(event.target.value)}>
                    <option value="">Unassigned</option>
                    {staff.map((member) => (
                      <option key={member.id} value={member.id}>{member.name}</option>
                    ))}
                  </select>
                </label>
                <label className="block text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
                  Internal notes
                  <textarea rows={3} className="mt-1 w-full rounded-xl border bg-[var(--color-surface)] p-3 text-sm text-[var(--color-text)]" style={border} value={internalNotes} onChange={(event) => setInternalNotes(event.target.value)} />
                </label>
                <button type="button" className={primary} disabled={busy} onClick={saveInternal}>Save planning</button>
              </section>

              <section className={card} style={border}>
                <h3 className="text-sm font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Documents</h3>
                <div className="space-y-1 text-sm">
                  <p className="text-[var(--color-text-secondary)]">
                    Invoice:{" "}
                    {selected.invoice
                      ? `${selected.invoice.document_number} · ${selected.invoice.status} · ${formatMoney(selected.invoice.total)}`
                      : "Not issued"}
                  </p>
                  <p className="text-[var(--color-text-secondary)]">
                    Quotation:{" "}
                    {selected.quotation
                      ? `${selected.quotation.document_number} · ${quotationStatusLabels[selected.quotation.status] ?? selected.quotation.status}${selected.quotation.revision > 1 ? ` · revision ${selected.quotation.revision}` : ""} · ${formatMoney(selected.quotation.total)}`
                      : "None"}
                  </p>
                  <p className="text-[var(--color-text-secondary)]">
                    Outstanding: <span className="font-semibold text-[var(--color-text)]">{formatMoney(selected.financials.outstanding_balance)}</span>
                  </p>
                </div>
                <div className="flex flex-wrap gap-2">
                  {!selected.invoice && (
                    <button type="button" className={secondary} disabled={busy || selected.status !== "approved"} onClick={issueInvoice}>Issue invoice</button>
                  )}
                  {!selected.invoice && (
                    <button type="button" className={secondary} disabled={busy || selected.status !== "approved"} onClick={() => quotationStep("prepare")}>Prepare quotation</button>
                  )}
                  {selected.quotation?.status === "draft" && (
                    <button type="button" className={secondary} disabled={busy} onClick={() => quotationStep("issue")}>Issue quotation</button>
                  )}
                  {selected.quotation?.status === "accepted" && (
                    <button type="button" className={secondary} disabled={busy} onClick={() => quotationStep("promote")}>Promote to invoice</button>
                  )}
                  {selected.invoice && (
                    <button type="button" className={secondary} disabled={busy} onClick={syncPayment}>Refresh payment</button>
                  )}
                </div>
              </section>

              {selected.history.length > 0 && (
                <section className={card} style={border}>
                  <h3 className="text-sm font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">History</h3>
                  <ol className="space-y-1 text-sm">
                    {selected.history.map((event, index) => (
                      <li key={index} className="flex flex-wrap items-start justify-between gap-2">
                        <span>{actionLabel(event.action)}</span>
                        <span className="text-xs text-[var(--color-text-secondary)]">{formatDateTime(event.created_at)}</span>
                      </li>
                    ))}
                  </ol>
                </section>
              )}
            </>
          )}
        </section>
      </div>
    </main>
  );
}
