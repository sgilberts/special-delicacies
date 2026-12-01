import { useCallback, useEffect, useState } from "react";
import { Loader2, Plus, RefreshCw } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useToast } from "@/components/ui/useToast";
import {
  apiMessage,
  formatDate,
  formatDateTime,
  formatMoney,
  formatQuantity,
  humanize,
  statusTone,
  type GoodsReceiptRow,
  type PageMeta,
  type Paged,
  type SupplierInvoiceRow,
  type SupplierRow,
} from "@/lib/inventory";
import {
  EmptyState,
  ErrorBanner,
  Field,
  LoadingState,
  Modal,
  PageHeader,
  Pager,
  Panel,
  StatusPill,
  TableShell,
  Tabs,
  Td,
  Th,
  buttonPrimary,
  buttonSecondary,
  inputClass,
} from "@/components/inventory/InventoryUi";

type TabKey = "requisitions" | "purchase-orders" | "receipts" | "invoices" | "suppliers" | "demand";

interface ReportRequisitionRow {
  id: number;
  reference: string;
  status: string;
  requester: string | null;
  reviewer: string | null;
  location: string | null;
  reason: string;
  required_date: string | null;
  lines_count: number;
  submitted_at: string | null;
  reviewed_at: string | null;
  review_notes: string | null;
}

interface ReportOrderRow {
  id: number;
  reference: string;
  supplier: string | null;
  status: string;
  status_label: string;
  currency: string;
  total_amount: string;
  lines_count: number;
  receipts_count: number;
  ordered_quantity: string;
  received_quantity: string;
  progress: number;
  expected_delivery_date: string | null;
  approved_by: string | null;
  approved_at: string | null;
}

interface ReportSupplierRow {
  id: number;
  code: string;
  name: string;
  contact_person: string | null;
  email: string | null;
  phone: string | null;
  is_active: boolean;
  categories: string[];
  purchase_order_count: number;
  receipt_count: number;
  last_delivery_date: string | null;
  rejected_or_damaged_lines: number;
}

interface DemandSummary {
  confirmed_orders: { count: number; statuses: string[]; items: { menu_item_id: number | null; name: string; quantity: number; orders: number }[] };
  approved_production: { count: number; statuses: string[]; items: { name: string; quantity: number; jobs: number }[] };
  excluded: string[];
  ingredient_demand: { available: boolean; message: string };
}

export default function AdminProcurementReportsPage() {
  const { user } = useAuth();
  const { success } = useToast();
  const canRecordInvoice = hasAnyPermission(user?.permissions ?? [], ["procurement.manage_supplier_invoices"], user?.roles);

  const [tab, setTab] = useState<TabKey>("requisitions");
  const [rows, setRows] = useState<Record<TabKey, unknown[]>>({ requisitions: [], "purchase-orders": [], receipts: [], invoices: [], suppliers: [], demand: [] });
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [page, setPage] = useState(1);
  const [statusFilter, setStatusFilter] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [outstanding, setOutstanding] = useState<string | null>(null);
  const [policy, setPolicy] = useState<string | null>(null);
  const [demand, setDemand] = useState<DemandSummary | null>(null);

  const [suppliers, setSuppliers] = useState<SupplierRow[]>([]);
  const [invoiceOpen, setInvoiceOpen] = useState(false);
  const [invoiceForm, setInvoiceForm] = useState({
    supplier_id: "",
    invoice_number: "",
    invoice_date: new Date().toISOString().slice(0, 10),
    due_date: "",
    currency: "GHS",
    amount: "",
    document_reference: "",
    notes: "",
  });
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      if (tab === "demand") {
        const response = await api.get<{ data: DemandSummary }>("/admin/procurement/reports/demand");
        setDemand(response.data.data);
        setMeta(null);
        return;
      }

      const endpoint =
        tab === "requisitions"
          ? "/admin/procurement/reports/requisitions"
          : tab === "purchase-orders"
            ? "/admin/procurement/reports/purchase-orders"
            : tab === "receipts"
              ? "/admin/procurement/reports/receipts"
              : tab === "invoices"
                ? "/admin/procurement/reports/invoices"
                : "/admin/procurement/reports/suppliers";

      const params: Record<string, string | number> = { page, per_page: 25 };
      if (statusFilter && (tab === "requisitions" || tab === "purchase-orders")) params.status = statusFilter;

      const response = await api.get<{ data: unknown[]; meta: PageMeta; outstanding_recorded_amount?: string; policy?: string }>(endpoint, { params });
      setRows((previous) => ({ ...previous, [tab]: response.data.data }));
      setMeta(response.data.meta);
      setOutstanding(response.data.outstanding_recorded_amount ?? null);
      setPolicy(response.data.policy ?? null);
    } catch (requestError) {
      setError(apiMessage(requestError, "The procurement report could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [tab, page, statusFilter]);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    api
      .get<Paged<SupplierRow>>("/admin/suppliers", { params: { per_page: 100 } })
      .then((response) => setSuppliers(response.data.data))
      .catch(() => undefined);
  }, []);

  const recordInvoice = async () => {
    setBusy(true);
    setFormError("");
    try {
      await api.post("/admin/supplier-invoices", {
        supplier_id: Number(invoiceForm.supplier_id),
        invoice_number: invoiceForm.invoice_number.trim(),
        invoice_date: invoiceForm.invoice_date,
        due_date: invoiceForm.due_date || null,
        currency: invoiceForm.currency || null,
        amount: invoiceForm.amount,
        document_reference: invoiceForm.document_reference.trim() || null,
        notes: invoiceForm.notes.trim() || null,
      });
      success("Supplier invoice recorded. No payment or settlement was created.");
      setInvoiceOpen(false);
      setInvoiceForm({ ...invoiceForm, invoice_number: "", amount: "", due_date: "", document_reference: "", notes: "" });
      if (tab === "invoices") await load();
    } catch (requestError) {
      setFormError(apiMessage(requestError, "The supplier invoice could not be recorded."));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div>
      <PageHeader
        title="Procurement reports"
        subtitle="Operational counts, receipts and recorded invoices. No payable settlement is calculated."
        actions={
          <>
            <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading}>
              <RefreshCw className={`h-4 w-4 ${loading ? "animate-spin" : ""}`} /> Refresh
            </button>
            {canRecordInvoice && (
              <button type="button" className={buttonPrimary} onClick={() => setInvoiceOpen(true)}>
                <Plus className="h-4 w-4" /> Record invoice
              </button>
            )}
          </>
        }
      />

      <Tabs
        tabs={[
          { key: "requisitions", label: "Requisitions" },
          { key: "purchase-orders", label: "Purchase orders" },
          { key: "receipts", label: "Goods receipts" },
          { key: "invoices", label: "Supplier invoices" },
          { key: "suppliers", label: "Supplier activity" },
          { key: "demand", label: "Demand" },
        ]}
        active={tab}
        onChange={(next) => {
          setTab(next);
          setPage(1);
          setStatusFilter("");
          setError("");
        }}
      />

      <ErrorBanner message={error} />

      <Panel>
        {(tab === "requisitions" || tab === "purchase-orders") && (
          <div className="mb-4 flex flex-wrap gap-2">
            <select
              className={`${inputClass} max-w-xs`}
              value={statusFilter}
              onChange={(event) => {
                setPage(1);
                setStatusFilter(event.target.value);
              }}
            >
              <option value="">All statuses</option>
              {(tab === "requisitions"
                ? ["draft", "submitted", "approved", "rejected", "cancelled"]
                : ["draft", "submitted", "approved", "partially_received", "fully_received", "cancelled"]
              ).map((status) => (
                <option key={status} value={status}>
                  {humanize(status)}
                </option>
              ))}
            </select>
          </div>
        )}

        {tab === "invoices" && outstanding && (
          <div className="mb-3 rounded-xl bg-[var(--color-surface-secondary)] px-4 py-3 text-sm">
            <span className="font-semibold text-[var(--color-text)]">Recorded invoice amount: {formatMoney(outstanding)}</span>
            <span className="block text-xs text-[var(--color-text-secondary)]">{policy}</span>
          </div>
        )}

        {loading ? (
          <LoadingState />
        ) : tab === "demand" ? (
          demand ? (
            <div className="space-y-4">
              <div className="grid gap-3 sm:grid-cols-2">
                <div className="rounded-xl border border-[var(--color-border)] p-4">
                  <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Confirmed orders</p>
                  <p className="mt-1 text-2xl font-bold text-[var(--color-text)]">{demand.confirmed_orders.count}</p>
                  <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{demand.confirmed_orders.statuses.join(", ")}</p>
                </div>
                <div className="rounded-xl border border-[var(--color-border)] p-4">
                  <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Approved production jobs</p>
                  <p className="mt-1 text-2xl font-bold text-[var(--color-text)]">{demand.approved_production.count}</p>
                </div>
              </div>

              <div>
                <h3 className="mb-2 text-sm font-bold text-[var(--color-text)]">Demanded menu items</h3>
                {demand.confirmed_orders.items.length === 0 ? (
                  <EmptyState message="No confirmed order line is outstanding." />
                ) : (
                  <TableShell>
                    <thead>
                      <tr>
                        <Th>Item</Th>
                        <Th className="text-right">Quantity</Th>
                        <Th className="text-right">Orders</Th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-[var(--color-border)]">
                      {demand.confirmed_orders.items.map((item) => (
                        <tr key={item.name}>
                          <Td className="font-semibold">{item.name}</Td>
                          <Td className="text-right">{item.quantity}</Td>
                          <Td className="text-right">{item.orders}</Td>
                        </tr>
                      ))}
                    </tbody>
                  </TableShell>
                )}
              </div>

              <div className="rounded-xl border border-[var(--color-border)] p-4 text-xs text-[var(--color-text-secondary)]">
                <p className="font-semibold text-[var(--color-text)]">Excluded from demand</p>
                <p>{demand.excluded.join(" · ")}</p>
                <p className="mt-2">{demand.ingredient_demand.message}</p>
              </div>
            </div>
          ) : (
            <EmptyState message="Demand visibility is unavailable." />
          )
        ) : rows[tab].length === 0 ? (
          <EmptyState message="No record matches this filter." />
        ) : (
          <>
            {tab === "requisitions" ? (
              <TableShell>
                <thead>
                  <tr>
                    <Th>Reference</Th>
                    <Th>Status</Th>
                    <Th>Requester</Th>
                    <Th>Reviewer</Th>
                    <Th>Location</Th>
                    <Th className="text-right">Lines</Th>
                    <Th>Submitted</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {(rows.requisitions as ReportRequisitionRow[]).map((row) => (
                    <tr key={row.id}>
                      <Td className="font-mono text-xs">{row.reference}</Td>
                      <Td>
                        <StatusPill label={humanize(row.status)} tone={statusTone(row.status)} />
                      </Td>
                      <Td>{row.requester ?? "—"}</Td>
                      <Td>{row.reviewer ?? "—"}</Td>
                      <Td>{row.location ?? "—"}</Td>
                      <Td className="text-right">{row.lines_count}</Td>
                      <Td className="text-xs">{formatDateTime(row.submitted_at)}</Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            ) : tab === "purchase-orders" ? (
              <TableShell>
                <thead>
                  <tr>
                    <Th>Reference</Th>
                    <Th>Supplier</Th>
                    <Th>Status</Th>
                    <Th className="text-right">Total</Th>
                    <Th className="text-right">Progress</Th>
                    <Th>Expected</Th>
                    <Th>Approved by</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {(rows["purchase-orders"] as ReportOrderRow[]).map((row) => (
                    <tr key={row.id}>
                      <Td className="font-mono text-xs">{row.reference}</Td>
                      <Td>{row.supplier ?? "—"}</Td>
                      <Td>
                        <StatusPill label={row.status_label ?? humanize(row.status)} tone={statusTone(row.status)} />
                      </Td>
                      <Td className="text-right">{formatMoney(row.total_amount, row.currency)}</Td>
                      <Td className="text-right text-xs">
                        {row.progress}%
                        <span className="block text-[var(--color-text-secondary)]">
                          {formatQuantity(row.received_quantity)} / {formatQuantity(row.ordered_quantity)}
                        </span>
                      </Td>
                      <Td className="text-xs">{formatDate(row.expected_delivery_date)}</Td>
                      <Td className="text-xs">{row.approved_by ?? "—"}</Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            ) : tab === "receipts" ? (
              <TableShell>
                <thead>
                  <tr>
                    <Th>Reference</Th>
                    <Th>Purchase order</Th>
                    <Th>Supplier</Th>
                    <Th>Received by</Th>
                    <Th>Received</Th>
                    <Th>Lines</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {(rows.receipts as GoodsReceiptRow[]).map((row) => (
                    <tr key={row.id}>
                      <Td className="font-mono text-xs">{row.reference}</Td>
                      <Td className="font-mono text-xs">{row.purchase_order ?? "—"}</Td>
                      <Td>{row.supplier ?? "—"}</Td>
                      <Td>{row.received_by ?? "—"}</Td>
                      <Td className="text-xs">{formatDateTime(row.received_at)}</Td>
                      <Td className="text-xs">
                        {row.lines
                          .map((line) => `${line.item ?? line.sku}: ${line.accepted_quantity} accepted / ${line.delivered_quantity}`)
                          .join(" · ")}
                      </Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            ) : tab === "invoices" ? (
              <TableShell>
                <thead>
                  <tr>
                    <Th>Reference</Th>
                    <Th>Supplier</Th>
                    <Th>Invoice</Th>
                    <Th>Date</Th>
                    <Th>Due</Th>
                    <Th className="text-right">Amount</Th>
                    <Th>Purchase order</Th>
                    <Th>Status</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {(rows.invoices as SupplierInvoiceRow[]).map((row) => (
                    <tr key={row.id}>
                      <Td className="font-mono text-xs">{row.reference}</Td>
                      <Td>{row.supplier ?? "—"}</Td>
                      <Td>{row.invoice_number}</Td>
                      <Td className="text-xs">{formatDate(row.invoice_date)}</Td>
                      <Td className="text-xs">{formatDate(row.due_date)}</Td>
                      <Td className="text-right font-semibold">{formatMoney(row.amount, row.currency)}</Td>
                      <Td className="font-mono text-xs">{row.purchase_order ?? "—"}</Td>
                      <Td>
                        <StatusPill label={humanize(row.status)} tone="neutral" />
                      </Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            ) : (
              <TableShell>
                <thead>
                  <tr>
                    <Th>Supplier</Th>
                    <Th>Categories</Th>
                    <Th className="text-right">Orders</Th>
                    <Th className="text-right">Receipts</Th>
                    <Th>Last delivery</Th>
                    <Th className="text-right">Rejected / damaged</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {(rows.suppliers as ReportSupplierRow[]).map((row) => (
                    <tr key={row.id}>
                      <Td>
                        <span className="font-semibold">{row.name}</span>
                        <span className="block font-mono text-xs text-[var(--color-text-secondary)]">{row.code}</span>
                      </Td>
                      <Td className="text-xs">{row.categories.join(", ") || "—"}</Td>
                      <Td className="text-right">{row.purchase_order_count}</Td>
                      <Td className="text-right">{row.receipt_count}</Td>
                      <Td className="text-xs">{formatDate(row.last_delivery_date)}</Td>
                      <Td className="text-right">{row.rejected_or_damaged_lines}</Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            )}
            <Pager meta={meta} onPage={setPage} />
          </>
        )}
      </Panel>

      {invoiceOpen && (
        <Modal
          title="Record supplier invoice"
          onClose={() => setInvoiceOpen(false)}
          footer={
            <>
              <button type="button" className={buttonSecondary} onClick={() => setInvoiceOpen(false)}>
                Cancel
              </button>
              <button type="button" className={buttonPrimary} disabled={busy} onClick={() => void recordInvoice()}>
                {busy && <Loader2 className="h-4 w-4 animate-spin" />} Record invoice
              </button>
            </>
          }
        >
          <ErrorBanner message={formError} />
          <div className="grid gap-3 sm:grid-cols-2">
            <Field label="Supplier">
              <select className={inputClass} value={invoiceForm.supplier_id} onChange={(event) => setInvoiceForm({ ...invoiceForm, supplier_id: event.target.value })}>
                <option value="">Select supplier</option>
                {suppliers.map((supplier) => (
                  <option key={supplier.id} value={supplier.id}>
                    {supplier.name}
                  </option>
                ))}
              </select>
            </Field>
            <Field label="Invoice number">
              <input className={inputClass} value={invoiceForm.invoice_number} onChange={(event) => setInvoiceForm({ ...invoiceForm, invoice_number: event.target.value })} />
            </Field>
            <Field label="Invoice date">
              <input type="date" className={inputClass} value={invoiceForm.invoice_date} onChange={(event) => setInvoiceForm({ ...invoiceForm, invoice_date: event.target.value })} />
            </Field>
            <Field label="Due date" hint="Stored only when the supplier supplied one.">
              <input type="date" className={inputClass} value={invoiceForm.due_date} onChange={(event) => setInvoiceForm({ ...invoiceForm, due_date: event.target.value })} />
            </Field>
            <Field label="Amount">
              <input type="number" min="0" step="0.01" className={inputClass} value={invoiceForm.amount} onChange={(event) => setInvoiceForm({ ...invoiceForm, amount: event.target.value })} />
            </Field>
            <Field label="Currency">
              <input className={inputClass} maxLength={3} value={invoiceForm.currency} onChange={(event) => setInvoiceForm({ ...invoiceForm, currency: event.target.value.toUpperCase() })} />
            </Field>
            <div className="sm:col-span-2">
              <Field label="Document reference">
                <input className={inputClass} value={invoiceForm.document_reference} onChange={(event) => setInvoiceForm({ ...invoiceForm, document_reference: event.target.value })} />
              </Field>
            </div>
            <div className="sm:col-span-2">
              <Field label="Notes">
                <textarea className={inputClass} rows={2} value={invoiceForm.notes} onChange={(event) => setInvoiceForm({ ...invoiceForm, notes: event.target.value })} />
              </Field>
            </div>
          </div>
          <p className="mt-3 text-xs text-[var(--color-text-secondary)]">
            Recording an invoice creates no payment, no paid status and no accounts-payable settlement.
          </p>
        </Modal>
      )}
    </div>
  );
}
