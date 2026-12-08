import { useCallback, useEffect, useRef, useState, type FormEvent } from "react";
import api from "@/lib/api";
import echo from "@/lib/echo";
import { useAuth } from "@/app/providers/useAuth";
import { useFocusHighlight } from "@/hooks/useFocusHighlight";
import { useFinancialsRealTime } from "@/hooks/useFinancialsRealTime";
import InvoicePaymentPanel, { type AdminInvoicePayment } from "@/components/admin/finance/InvoicePaymentPanel";

type LineInput = { description: string; detail: string; unit_of_measure: string; quantity: string; unit_price: string; discount_amount: string };
type CommercialDocument = { id: number; document_number: string; document_type: "quotation" | "invoice"; status: string; related_document_id: number | null; issue_date: string | null; expiry_date: string | null; customer: { id: number; name: string; email: string | null; phone: string } | null; organisation: { id: number; name: string } | null; currency: string; subtotal: string; discount_amount: string; discount_description: string | null; tax_amount: string; total: string; notes: string | null; terms: string | null; void_reason: string | null; lines: { id: number; description: string; detail: string | null; quantity: string; unit_of_measure: string; unit_price: string; discount_amount: string; line_total: string }[]; payment_summary?: { invoice_total: string; allocated_amount: string; outstanding_balance: string; payment_state: string }; invoice_payment?: AdminInvoicePayment };
type CashQueueRow = { id: number; transaction_reference: string; amount: string; currency: string; status: string; requested_at: string | null; document_number: string | null; invoice_total: string; invoice_status: string | null; payer: string | null };
type ScheduleRow = { id: number; kind: string; due_date: string | null; percentage: string | null; amount: string; paid_amount: string; outstanding_amount: string; status: string };
type Schedule = { currency: string; total: string; scheduled_total: string; settled_amount: string; outstanding_balance: string; schedules: ScheduleRow[] };
type ScheduleDraftRow = { kind: string; due_date: string; value: string };
const emptyLine = (): LineInput => ({ description: "", detail: "", unit_of_measure: "item", quantity: "1", unit_price: "", discount_amount: "0.00" });

export default function AdminCommercialDocumentsPage() {
  const { user } = useAuth();
  const [documents, setDocuments] = useState<CommercialDocument[]>([]);
  const focusedDocumentId = useFocusHighlight("document");
  const [selected, setSelected] = useState<CommercialDocument | null>(null);
  const [documentType, setDocumentType] = useState<"quotation" | "invoice">("quotation");
  const [customerId, setCustomerId] = useState("");
  const [organisationId, setOrganisationId] = useState("");
  const [expiryDate, setExpiryDate] = useState("");
  const [discount, setDiscount] = useState("0.00");
  const [discountDescription, setDiscountDescription] = useState("");
  const [editingId, setEditingId] = useState<number | null>(null);
  const [notes, setNotes] = useState("");
  const [terms, setTerms] = useState("");
  const [lines, setLines] = useState<LineInput[]>([emptyLine()]);
  const [statusFilter, setStatusFilter] = useState("");
  const [typeFilter, setTypeFilter] = useState("");
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [busy, setBusy] = useState(false);
  const [schedule, setSchedule] = useState<Schedule | null>(null);
  const [scheduleRows, setScheduleRows] = useState<ScheduleDraftRow[]>([{ kind: "deposit", due_date: "", value: "" }]);
  const [invoicePayment, setInvoicePayment] = useState<AdminInvoicePayment | null>(null);
  const [cashQueue, setCashQueue] = useState<CashQueueRow[]>([]);
  const [paymentBusy, setPaymentBusy] = useState(false);

  const has = (permission: string) => user?.roles?.includes("super-admin") || user?.permissions?.includes(permission);
  const canConfirmCash = Boolean(has("financials.payments.confirm_cash"));
  const canManageCredit = Boolean(has("financials.customer_credit.manage"));
  const load = useCallback(async () => {
    try {
      const params = new URLSearchParams();
      if (typeFilter) params.set("document_type", typeFilter);
      if (statusFilter) params.set("status", statusFilter);
      const response = await api.get<{ data: CommercialDocument[] }>(`/admin/commercial-documents?${params}`);
      setDocuments(response.data.data);
    } catch { setError("Could not load commercial documents."); }
  }, [statusFilter, typeFilter]);
  useEffect(() => { void load(); }, [load]);
  useEffect(() => { if (canConfirmCash) void loadCashQueue(); }, [canConfirmCash]);

  // A verified gateway or cash receipt refreshes the register, the open invoice
  // detail and the cash queue without a page reload.
  useFinancialsRealTime(() => {
    void load();
    if (selected?.document_type === "invoice") void loadInvoicePayment(selected.id);
    if (canConfirmCash) void loadCashQueue();
  });

  // A notification's contextual action opens the exact invoice or quotation.
  useEffect(() => {
    if (!focusedDocumentId) return;
    const match = documents.find((document) => document.id === focusedDocumentId);
    if (match) void selectDocument(match);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [focusedDocumentId, documents.length]);

  // A payment committed in another staff session patches the affected register
  // row and the open preview in place. The register is never re-fetched, so the
  // filters, the scroll position and the selected document are preserved.
  const selectedRef = useRef<CommercialDocument | null>(null);
  useEffect(() => { selectedRef.current = selected; }, [selected]);
  useEffect(() => {
    const channel = echo.private("financials");
    const onDocument = (payload: { document?: { id: number; status: string } }) => {
      const incoming = payload.document;
      if (!incoming) return;
      setDocuments(current => current.map(item => (item.id === incoming.id ? { ...item, status: incoming.status } : item)));
      setSelected(current => (current && current.id === incoming.id ? { ...current, status: incoming.status } : current));
      if (selectedRef.current?.id === incoming.id && selectedRef.current.document_type === "invoice") {
        api.get<{ data: Schedule }>(`/admin/commercial-documents/${incoming.id}/payment-schedule`)
          .then(response => setSchedule(response.data.data))
          .catch(() => undefined);
      }
    };
    channel.listen(".document.updated", onDocument);
    return () => { channel.stopListening(".document.updated", onDocument); echo.leave("financials"); };
  }, []);

  function editDraft(document: CommercialDocument) {
    setEditingId(document.id); setSelected(document); setDocumentType(document.document_type); setCustomerId(String(document.customer?.id ?? "")); setOrganisationId(String(document.organisation?.id ?? "")); setExpiryDate(document.expiry_date ?? ""); setDiscount(document.discount_amount); setDiscountDescription(document.discount_description ?? ""); setNotes(document.notes ?? ""); setTerms(document.terms ?? "");
    setLines(document.lines.map(line => ({ description: line.description, detail: line.detail ?? "", unit_of_measure: line.unit_of_measure, quantity: line.quantity, unit_price: line.unit_price, discount_amount: line.discount_amount })));
    window.scrollTo({ top: 0, behavior: "smooth" });
  }

  async function create(event: FormEvent) {
    event.preventDefault(); setBusy(true); setError(""); setNotice("");
    try {
      const payload = { document_type: documentType, customer_id: Number(customerId), organisation_id: organisationId ? Number(organisationId) : null,
        expiry_date: documentType === "quotation" && expiryDate ? expiryDate : null,
        discount_amount: discount, discount_description: discountDescription || null, notes: notes || null, terms: terms || null,
        lines: lines.map(line => ({ ...line, quantity: line.quantity, unit_price: line.unit_price, discount_amount: line.discount_amount || "0.00" })),
      };
      const response = editingId
        ? await api.patch<{ data: CommercialDocument }>(`/admin/commercial-documents/${editingId}`, payload)
        : await api.post<{ data: CommercialDocument }>("/admin/commercial-documents", payload);
      setSelected(response.data.data); setNotice(editingId ? `Draft ${response.data.data.document_number} updated.` : `Draft ${response.data.data.document_number} created.`); setEditingId(null); setCustomerId(""); setOrganisationId(""); setExpiryDate(""); setDiscount("0.00"); setDiscountDescription(""); setNotes(""); setTerms(""); setLines([emptyLine()]); await load();
    } catch (exception: unknown) { const message = (exception as { response?: { data?: { message?: string } } }).response?.data?.message; setError(message || "Could not create the draft. Check the customer, organisation and line items."); }
    finally { setBusy(false); }
  }

  async function action(document: CommercialDocument, verb: "issue" | "cancel" | "void") {
    let reason: string | undefined;
    if (verb === "void") { reason = window.prompt("Reason for voiding this invoice?")?.trim(); if (!reason) return; }
    setBusy(true); setError(""); setNotice("");
    try {
      const response = await api.post<{ data: CommercialDocument }>(`/admin/commercial-documents/${document.id}/${verb}`, verb === "void" ? { reason } : {});
      setSelected(response.data.data); setNotice(`${document.document_number} ${verb === "issue" ? "issued" : verb === "void" ? "voided" : "cancelled"}.`); await load();
      if (response.data.data.document_type === "invoice") await loadSchedule(response.data.data);
    } catch (exception: unknown) { const message = (exception as { response?: { data?: { message?: string } } }).response?.data?.message; setError(message || `Could not ${verb} this document.`); }
    finally { setBusy(false); }
  }

  async function selectDocument(document: CommercialDocument) {
    setSelected(document);
    setSchedule(null);
    setInvoicePayment(null);
    setScheduleRows([{ kind: "deposit", due_date: "", value: "" }]);
    if (document.document_type === "invoice") {
      await loadSchedule(document);
      await loadInvoicePayment(document.id);
    }
  }

  async function loadSchedule(document: CommercialDocument) {
    try {
      const response = await api.get<{ data: Schedule }>(`/admin/commercial-documents/${document.id}/payment-schedule`);
      setSchedule(response.data.data);
      setScheduleRows(response.data.data.schedules.length
        ? response.data.data.schedules.map(row => ({ kind: row.kind, due_date: row.due_date ?? "", value: row.percentage ? `${Number(row.percentage)}%` : row.amount }))
        : [{ kind: "deposit", due_date: "", value: "" }]);
    } catch { setSchedule(null); }
  }

  // Canonical payment state for the open invoice, read from the allocation
  // ledger by the backend. Never recomputed from the table row.
  async function loadInvoicePayment(documentId: number) {
    try {
      const response = await api.get<{ data: CommercialDocument }>(`/admin/commercial-documents/${documentId}`);
      setSelected(response.data.data);
      setInvoicePayment(response.data.data.invoice_payment ?? null);
    } catch { setInvoicePayment(null); }
  }

  async function loadCashQueue() {
    try {
      const response = await api.get<{ data: CashQueueRow[] }>("/admin/invoice-payments/pending-cash");
      setCashQueue(response.data.data);
    } catch { setCashQueue([]); }
  }

  async function confirmCash(paymentId: number) {
    setPaymentBusy(true); setError(""); setNotice("");
    try {
      const response = await api.post<{ data: { invoice_payment: AdminInvoicePayment } }>(`/admin/invoice-payments/${paymentId}/confirm-cash`);
      setInvoicePayment(response.data.data.invoice_payment);
      setNotice("Cash payment confirmed received.");
      await Promise.all([load(), loadCashQueue()]);
    } catch (exception: unknown) { const message = (exception as { response?: { data?: { message?: string } } }).response?.data?.message; setError(message || "Could not confirm the cash payment."); }
    finally { setPaymentBusy(false); }
  }

  async function recordCash(amount: string) {
    if (!selected) return;
    setPaymentBusy(true); setError(""); setNotice("");
    try {
      const response = await api.post<{ data: { invoice_payment: AdminInvoicePayment } }>(`/admin/invoice-payments/invoices/${selected.id}/cash-payment`, { amount });
      setInvoicePayment(response.data.data.invoice_payment);
      setNotice("Cash recorded as received and applied to the invoice.");
      await Promise.all([load(), loadCashQueue()]);
    } catch (exception: unknown) { const message = (exception as { response?: { data?: { message?: string } } }).response?.data?.message; setError(message || "Could not record the cash payment."); }
    finally { setPaymentBusy(false); }
  }

  async function applyCredit(amount: string) {
    if (!selected) return;
    setPaymentBusy(true); setError(""); setNotice("");
    try {
      const response = await api.post<{ data: { invoice_payment: AdminInvoicePayment } }>(`/admin/invoice-payments/invoices/${selected.id}/credit-payment`, { amount });
      setInvoicePayment(response.data.data.invoice_payment);
      setNotice("Credit applied to the invoice.");
      await load();
    } catch (exception: unknown) { const message = (exception as { response?: { data?: { message?: string } } }).response?.data?.message; setError(message || "Could not apply credit to this invoice."); }
    finally { setPaymentBusy(false); }
  }

  async function promote(document: CommercialDocument) {
    setBusy(true); setError(""); setNotice("");
    try {
      const response = await api.post<{ data: CommercialDocument }>(`/admin/commercial-documents/${document.id}/promote`);
      setSelected(response.data.data); setNotice(`${document.document_number} promoted to invoice ${response.data.data.document_number}.`); await load(); await loadSchedule(response.data.data);
    } catch (exception: unknown) { const message = (exception as { response?: { data?: { message?: string } } }).response?.data?.message; setError(message || "Could not promote this quotation."); }
    finally { setBusy(false); }
  }

  async function saveSchedule(event: FormEvent) {
    event.preventDefault();
    if (!selected) return;
    // Changing terms on a document that already carries a schedule is an
    // amendment: the backend preserves the previous milestones and the reason
    // in the append-only document history.
    const isAmendment = (schedule?.schedules.length ?? 0) > 0 && selected.status !== "draft";
    let reason: string | null = null;
    if (isAmendment) {
      const input = window.prompt("Reason for amending the agreed payment schedule?");
      if (input === null) return;
      reason = input.trim() || null;
    }
    setBusy(true); setError(""); setNotice("");
    try {
      const schedules = scheduleRows.map(row => {
        const value = row.value.trim();
        return {
          kind: row.kind,
          due_date: row.due_date || null,
          ...(value.endsWith("%") ? { percentage: value.slice(0, -1).trim() } : { amount: value || "0.00" }),
        };
      });
      const response = await api.put<{ data: Schedule }>(`/admin/commercial-documents/${selected.id}/payment-schedule`, { schedules, reason });
      setSchedule(response.data.data); setNotice(`Payment schedule ${isAmendment ? "amended" : "saved"} for ${selected.document_number}.`);
    } catch (exception: unknown) { const message = (exception as { response?: { data?: { message?: string } } }).response?.data?.message; setError(message || "Could not save the payment schedule. Scheduled amounts must add up to the document total."); }
    finally { setBusy(false); }
  }

  function schedulePanel() {
    if (!selected || selected.document_type !== "invoice") return null;
    const canEdit = has("commercial_documents.manage") && !["cancelled", "voided"].includes(selected.status);
    return <div className="mt-5 border-t pt-4" style={{ borderColor: "var(--color-border)" }}>
      <div className="flex flex-wrap items-center justify-between gap-2"><h3 className="font-bold">Payment schedule</h3>{schedule && <span className="text-xs text-[var(--color-text-secondary)]">{schedule.currency} {schedule.settled_amount} settled · {schedule.currency} {schedule.outstanding_balance} outstanding</span>}</div>
      {schedule && schedule.schedules.length > 0 ? <div className="mt-3 space-y-2">{schedule.schedules.map(row => <div key={row.id} className="flex flex-wrap items-center justify-between gap-2 rounded-lg border p-2 text-sm" style={{ borderColor: "var(--color-border)" }}><span className="capitalize">{row.kind}{row.percentage ? ` · ${Number(row.percentage)}%` : ""}{row.due_date ? ` · due ${row.due_date}` : ""}</span><span className="font-semibold">{selected.currency} {row.amount} <span className="text-xs capitalize text-[var(--color-text-secondary)]">· {row.status.replaceAll("_", " ")}</span></span></div>)}</div> : <p className="mt-2 text-sm text-[var(--color-text-secondary)]">No payment schedule has been configured.</p>}
      {canEdit && <form onSubmit={saveSchedule} className="mt-3 space-y-2">
        {scheduleRows.map((row, index) => <div key={index} className="grid gap-2 sm:grid-cols-[7rem_9rem_1fr_auto]">
          <select aria-label="Schedule row type" value={row.kind} onChange={event => setScheduleRows(rows => rows.map((item, position) => position === index ? { ...item, kind: event.target.value } : item))} className="min-h-10 rounded-lg border bg-[var(--color-input-background)] px-2 text-sm" style={{ borderColor: "var(--color-border)" }}><option value="deposit">Deposit</option><option value="instalment">Instalment</option><option value="balance">Balance</option></select>
          <input aria-label="Due date" type="date" value={row.due_date} onChange={event => setScheduleRows(rows => rows.map((item, position) => position === index ? { ...item, due_date: event.target.value } : item))} className="min-h-10 rounded-lg border bg-[var(--color-input-background)] px-2 text-sm" style={{ borderColor: "var(--color-border)" }} />
          <input aria-label="Amount or percentage" placeholder="e.g. 300.00 or 30%" value={row.value} onChange={event => setScheduleRows(rows => rows.map((item, position) => position === index ? { ...item, value: event.target.value } : item))} className="min-h-10 rounded-lg border bg-[var(--color-input-background)] px-2 text-sm" style={{ borderColor: "var(--color-border)" }} />
          <button type="button" onClick={() => setScheduleRows(rows => rows.length > 1 ? rows.filter((_, position) => position !== index) : rows)} className="min-h-10 rounded-lg border px-3 text-sm" style={{ borderColor: "var(--color-border)" }}>Remove</button>
        </div>)}
        <div className="flex flex-wrap gap-2"><button type="button" onClick={() => setScheduleRows(rows => [...rows, { kind: "instalment", due_date: "", value: "" }])} className="min-h-10 rounded-lg border px-3 text-sm font-semibold" style={{ borderColor: "var(--color-border)" }}>Add row</button><button disabled={busy} className="min-h-10 rounded-lg bg-[var(--color-accent)] px-4 text-sm font-bold text-white disabled:opacity-50">{(schedule?.schedules.length ?? 0) > 0 && selected.status !== "draft" ? "Amend schedule" : "Save schedule"}</button></div>
        <p className="text-xs text-[var(--color-text-secondary)]">Enter a fixed amount (300.00) or a percentage of the total (30%). Scheduled amounts must add up to {selected.currency} {selected.total}; the last percentage milestone absorbs any rounding remainder. Paid amounts always come from verified payments, never from this plan.</p>
      </form>}
    </div>;
  }

  return <main className="mx-auto max-w-7xl space-y-6 px-4 py-6 sm:px-6">
    <header><p className="text-xs font-bold uppercase tracking-wider text-[var(--color-accent)]">Commercial documents</p><h1 className="mt-1 text-2xl font-black text-[var(--color-text)]">Quotations and invoices</h1><p className="mt-1 text-sm text-[var(--color-text-secondary)]">Create drafts, review snapshots, and issue or close documents through their permitted lifecycle.</p></header>
    {notice && <p role="status" className="rounded-xl bg-[var(--color-success)]/10 p-3 text-sm">{notice}</p>}{error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-3 text-sm text-[var(--color-danger)]">{error}</p>}
    {has("commercial_documents.manage") && <section className="rounded-2xl border bg-[var(--color-surface)] p-5 text-[var(--color-text)]" style={{ borderColor: "var(--color-border)" }}><h2 className="text-lg font-bold">{editingId ? `Edit draft ${selected?.document_number}` : "Create a draft"}</h2><form onSubmit={create} className="mt-4 space-y-5">
      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4"><label className="text-sm font-semibold">Document type<select disabled={!!editingId} value={documentType} onChange={event => setDocumentType(event.target.value as "quotation" | "invoice")} className="mt-1 min-h-11 w-full rounded-lg border bg-[var(--color-input-background)] px-3 disabled:opacity-60" style={{ borderColor: "var(--color-border)" }}><option value="quotation">Quotation</option><option value="invoice">Invoice</option></select></label><label className="text-sm font-semibold">Customer ID<input required type="number" min="1" value={customerId} onChange={event => setCustomerId(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border bg-[var(--color-input-background)] px-3" style={{ borderColor: "var(--color-border)" }} /></label><label className="text-sm font-semibold">Organisation ID (optional)<input type="number" min="1" value={organisationId} onChange={event => setOrganisationId(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border bg-[var(--color-input-background)] px-3" style={{ borderColor: "var(--color-border)" }} /></label><label className="text-sm font-semibold">Quotation expiry date<input type="date" disabled={documentType !== "quotation"} value={expiryDate} onChange={event => setExpiryDate(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border bg-[var(--color-input-background)] px-3 disabled:opacity-50" style={{ borderColor: "var(--color-border)" }} /></label></div>
      <div className="space-y-3"><div className="flex items-center justify-between"><h3 className="font-bold">Line items</h3><button type="button" onClick={() => setLines(current => [...current, emptyLine()])} className="min-h-10 rounded-lg border px-3 text-sm font-semibold" style={{ borderColor: "var(--color-border)" }}>Add item</button></div>{lines.map((line, index) => <fieldset key={index} className="grid gap-3 rounded-xl border p-3 sm:grid-cols-2 lg:grid-cols-6" style={{ borderColor: "var(--color-border)" }}><legend className="px-1 text-xs font-bold text-[var(--color-text-secondary)]">Item {index + 1}</legend><label className="text-xs font-semibold lg:col-span-2">Description<input required value={line.description} onChange={event => setLines(current => current.map((value, i) => i === index ? { ...value, description: event.target.value } : value))} className="mt-1 min-h-10 w-full rounded-lg border bg-[var(--color-input-background)] px-3 text-sm" style={{ borderColor: "var(--color-border)" }} /></label><label className="text-xs font-semibold">Qty<input required type="number" min="0.001" step="0.001" value={line.quantity} onChange={event => setLines(current => current.map((value, i) => i === index ? { ...value, quantity: event.target.value } : value))} className="mt-1 min-h-10 w-full rounded-lg border bg-[var(--color-input-background)] px-3 text-sm" style={{ borderColor: "var(--color-border)" }} /></label><label className="text-xs font-semibold">Unit<input value={line.unit_of_measure} onChange={event => setLines(current => current.map((value, i) => i === index ? { ...value, unit_of_measure: event.target.value } : value))} className="mt-1 min-h-10 w-full rounded-lg border bg-[var(--color-input-background)] px-3 text-sm" style={{ borderColor: "var(--color-border)" }} /></label><label className="text-xs font-semibold">Unit price (GHS)<input required type="number" min="0" step="0.01" value={line.unit_price} onChange={event => setLines(current => current.map((value, i) => i === index ? { ...value, unit_price: event.target.value } : value))} className="mt-1 min-h-10 w-full rounded-lg border bg-[var(--color-input-background)] px-3 text-sm" style={{ borderColor: "var(--color-border)" }} /></label><label className="text-xs font-semibold">Line discount<input type="number" min="0" step="0.01" value={line.discount_amount} onChange={event => setLines(current => current.map((value, i) => i === index ? { ...value, discount_amount: event.target.value } : value))} className="mt-1 min-h-10 w-full rounded-lg border bg-[var(--color-input-background)] px-3 text-sm" style={{ borderColor: "var(--color-border)" }} /></label><label className="text-xs font-semibold sm:col-span-2 lg:col-span-5">Details<input value={line.detail} onChange={event => setLines(current => current.map((value, i) => i === index ? { ...value, detail: event.target.value } : value))} className="mt-1 min-h-10 w-full rounded-lg border bg-[var(--color-input-background)] px-3 text-sm" style={{ borderColor: "var(--color-border)" }} /></label>{lines.length > 1 && <button type="button" onClick={() => setLines(current => current.filter((_, i) => i !== index))} className="min-h-10 rounded-lg border px-3 text-sm font-semibold text-[var(--color-danger)]" style={{ borderColor: "var(--color-border)" }}>Remove</button>}</fieldset>)}</div>
      <div className="grid gap-4 sm:grid-cols-2"><label className="text-sm font-semibold">Document discount (GHS)<input type="number" min="0" step="0.01" value={discount} onChange={event => setDiscount(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border bg-[var(--color-input-background)] px-3" style={{ borderColor: "var(--color-border)" }} /></label><label className="text-sm font-semibold">Discount note (optional)<input value={discountDescription} onChange={event => setDiscountDescription(event.target.value)} className="mt-1 min-h-11 w-full rounded-lg border bg-[var(--color-input-background)] px-3" style={{ borderColor: "var(--color-border)" }} /><span className="mt-1 block text-xs font-normal text-[var(--color-text-secondary)]">Discounts are fixed amounts. Tax is not applied until a verified policy is configured.</span></label><label className="text-sm font-semibold sm:col-span-2">Notes<textarea rows={2} value={notes} onChange={event => setNotes(event.target.value)} className="mt-1 w-full rounded-lg border bg-[var(--color-input-background)] p-3 font-normal" style={{ borderColor: "var(--color-border)" }} /></label><label className="text-sm font-semibold sm:col-span-2">Terms<textarea rows={2} value={terms} onChange={event => setTerms(event.target.value)} className="mt-1 w-full rounded-lg border bg-[var(--color-input-background)] p-3 font-normal" style={{ borderColor: "var(--color-border)" }} /></label></div>
      <div className="flex flex-wrap gap-2"><button disabled={busy} className="min-h-11 rounded-xl bg-[var(--color-accent)] px-5 font-bold text-white disabled:opacity-50">{busy ? "Saving…" : editingId ? "Save draft" : "Create draft"}</button>{editingId && <button type="button" onClick={() => { setEditingId(null); setSelected(null); setLines([emptyLine()]); }} className="min-h-11 rounded-xl border px-4 font-semibold" style={{ borderColor: "var(--color-border)" }}>Stop editing</button>}</div>
    </form></section>}
    {canConfirmCash && cashQueue.length > 0 && <section className="rounded-2xl border bg-[var(--color-surface)] p-4 text-[var(--color-text)] sm:p-5" style={{ borderColor: "var(--color-border)" }}>
      <div className="flex flex-wrap items-center justify-between gap-2"><h2 className="font-bold">Cash payments awaiting receipt</h2><span className="rounded-full bg-[var(--color-accent)]/10 px-3 py-1 text-xs font-bold">{cashQueue.length} pending</span></div>
      <p className="mt-1 text-sm text-[var(--color-text-secondary)]">A cash request is not received until you confirm the cash was actually collected. Confirming writes the canonical receipt and updates the invoice.</p>
      <div className="mt-3 divide-y" style={{ borderColor: "var(--color-border)" }}>{cashQueue.map(row => <div key={row.id} className="flex flex-wrap items-center justify-between gap-2 py-3 text-sm"><span><span className="block font-semibold">{row.document_number} · {row.payer || "Customer"}</span><span className="text-xs text-[var(--color-text-secondary)]">Requested {row.requested_at ? new Date(row.requested_at).toLocaleString() : "recently"} · Cash</span></span><span className="flex items-center gap-3"><span className="font-bold">{row.currency} {row.amount}</span><button type="button" disabled={paymentBusy} onClick={() => void confirmCash(row.id)} className="min-h-9 rounded-lg bg-[var(--color-accent)] px-3 text-sm font-bold text-white disabled:opacity-50">Confirm Cash Received</button></span></div>)}</div>
    </section>}
    <section className="grid gap-5 xl:grid-cols-[minmax(0,1fr)_minmax(320px,0.8fr)]"><div className="min-w-0 rounded-2xl border bg-[var(--color-surface)] p-4 text-[var(--color-text)] sm:p-5" style={{ borderColor: "var(--color-border)" }}><div className="mb-4 flex flex-wrap items-center justify-between gap-2"><h2 className="font-bold">Document register</h2><div className="flex gap-2"><select aria-label="Filter document type" value={typeFilter} onChange={event => setTypeFilter(event.target.value)} className="min-h-10 rounded-lg border bg-[var(--color-input-background)] px-2 text-sm" style={{ borderColor: "var(--color-border)" }}><option value="">All types</option><option value="quotation">Quotations</option><option value="invoice">Invoices</option></select><select aria-label="Filter status" value={statusFilter} onChange={event => setStatusFilter(event.target.value)} className="min-h-10 rounded-lg border bg-[var(--color-input-background)] px-2 text-sm" style={{ borderColor: "var(--color-border)" }}><option value="">All statuses</option>{["draft", "issued", "accepted", "declined", "expired", "cancelled", "voided"].map(status => <option key={status} value={status}>{status}</option>)}</select></div></div><div className="space-y-2">{documents.map(document => <button key={document.id} onClick={() => void selectDocument(document)} className={`grid w-full grid-cols-[1fr_auto] gap-2 rounded-xl border p-3 text-left ${selected?.id === document.id ? "border-[var(--color-accent)]" : ""}`} style={{ borderColor: selected?.id === document.id ? "var(--color-accent)" : "var(--color-border)" }}><span><span className="block font-bold">{document.document_number}</span><span className="text-xs text-[var(--color-text-secondary)]">{document.customer?.name} {document.organisation?.name ? `· ${document.organisation.name}` : ""}</span></span><span className="text-right"><span className="block text-sm font-semibold">{document.currency} {document.total}</span><span className="text-xs capitalize text-[var(--color-text-secondary)]">{document.status} · {document.document_type}{document.document_type === "invoice" && document.payment_summary ? ` · ${document.currency} ${document.payment_summary.outstanding_balance} due` : ""}</span></span></button>)}{!documents.length && <p className="py-6 text-sm text-[var(--color-text-secondary)]">No documents match these filters.</p>}</div></div>
      <div className="rounded-2xl border bg-[var(--color-surface)] p-4 text-[var(--color-text)] sm:p-5" style={{ borderColor: "var(--color-border)" }}><h2 className="font-bold">Document preview</h2>{selected ? <><div className="mt-4 flex flex-wrap items-start justify-between gap-2"><div><p className="text-xs font-bold uppercase text-[var(--color-accent)]">{selected.document_type}</p><h3 className="text-lg font-black">{selected.document_number}</h3><p className="text-sm text-[var(--color-text-secondary)]">{selected.customer?.name}{selected.organisation ? ` · ${selected.organisation.name}` : ""}</p></div><span className="rounded-full bg-[var(--color-accent)]/10 px-3 py-1 text-xs font-bold capitalize">{selected.status}</span></div><div className="mt-4 divide-y" style={{ borderColor: "var(--color-border)" }}>{selected.lines.map(line => <div key={line.id} className="flex justify-between gap-3 py-3 text-sm"><span>{line.description}<span className="block text-xs text-[var(--color-text-secondary)]">{line.quantity} {line.unit_of_measure} × {selected.currency} {line.unit_price}</span></span><span className="font-semibold">{selected.currency} {line.line_total}</span></div>)}</div><div className="mt-3 flex justify-between border-t pt-3 font-bold" style={{ borderColor: "var(--color-border)" }}><span>Total</span><span>{selected.currency} {selected.total}</span></div><div className="mt-4 flex flex-wrap gap-2">{selected.status === "draft" && has("commercial_documents.manage") && <button onClick={() => editDraft(selected)} className="min-h-10 rounded-lg border px-4 text-sm font-semibold" style={{ borderColor: "var(--color-border)" }}>Edit draft</button>}{selected.status === "draft" && has("commercial_documents.issue") && <button disabled={busy} onClick={() => void action(selected, "issue")} className="min-h-10 rounded-lg bg-[var(--color-accent)] px-4 text-sm font-bold text-white">Issue</button>}{selected.document_type === "quotation" && selected.status === "accepted" && has("commercial_documents.manage") && <button disabled={busy} onClick={() => void promote(selected)} className="min-h-10 rounded-lg bg-[var(--color-accent)] px-4 text-sm font-bold text-white disabled:opacity-50">Promote to invoice</button>}{selected.document_type === "quotation" && ["draft", "issued"].includes(selected.status) && has("commercial_documents.manage") && <button disabled={busy} onClick={() => void action(selected, "cancel")} className="min-h-10 rounded-lg border px-4 text-sm font-semibold" style={{ borderColor: "var(--color-border)" }}>Cancel</button>}{selected.document_type === "invoice" && selected.status === "issued" && has("commercial_documents.void") && <button disabled={busy} onClick={() => void action(selected, "void")} className="min-h-10 rounded-lg border px-4 text-sm font-semibold text-[var(--color-danger)]" style={{ borderColor: "var(--color-border)" }}>Void invoice</button>}</div></> : <p className="mt-3 text-sm text-[var(--color-text-secondary)]">Select a document to review its line-item snapshots and available actions.</p>}{selected?.document_type === "invoice" && selected.related_document_id && <p className="mt-3 text-xs text-[var(--color-text-secondary)]">Promoted from quotation #{selected.related_document_id}.</p>}{schedulePanel()}{selected?.document_type === "invoice" && invoicePayment && <InvoicePaymentPanel payment={invoicePayment} canConfirmCash={canConfirmCash} canManageCredit={canManageCredit} busy={paymentBusy} onConfirmCash={confirmCash} onRecordCash={recordCash} onApplyCredit={applyCredit} />}</div>
    </section>
  </main>;
}
