import { useCallback, useEffect, useState } from "react";
import { Loader2, Plus, RefreshCw } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useToast } from "@/components/ui/useToast";
import DataTable, { type DataTableColumn, type DataTableServer } from "@/components/ui/DataTable";
import { DEFAULT_PAGE_SIZE, serverSortParams, type PageSizeOption, type SortState } from "@/lib/tableModel";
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
  Panel,
  StatusPill,
  Tabs,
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

type DemandItem = DemandSummary["confirmed_orders"]["items"][number];

interface ReportRows {
  requisitions: ReportRequisitionRow[];
  "purchase-orders": ReportOrderRow[];
  receipts: GoodsReceiptRow[];
  invoices: SupplierInvoiceRow[];
  suppliers: ReportSupplierRow[];
}

const EMPTY_ROWS: ReportRows = { requisitions: [], "purchase-orders": [], receipts: [], invoices: [], suppliers: [] };

// Sort keys match the whitelists in ProcurementReportService; columns resolved
// from a relation or computed per row carry no sortValue.
const REQUISITION_COLUMNS: DataTableColumn<ReportRequisitionRow>[] = [
  {
    key: "reference",
    label: "Reference",
    cardTitle: true,
    cellClassName: "font-mono text-xs",
    sortValue: (row) => row.reference,
    sortType: "reference",
    render: (row) => row.reference,
  },
  {
    key: "status",
    label: "Status",
    sortValue: (row) => row.status,
    sortType: "status",
    render: (row) => <StatusPill label={humanize(row.status)} tone={statusTone(row.status)} />,
  },
  {
    key: "requester",
    label: "Requester",
    render: (row) => row.requester ?? "—",
  },
  {
    key: "reviewer",
    label: "Reviewer",
    hideBelow: "lg",
    render: (row) => row.reviewer ?? "—",
  },
  {
    key: "location",
    label: "Location",
    hideBelow: "md",
    render: (row) => row.location ?? "—",
  },
  {
    key: "lines_count",
    label: "Lines",
    align: "right",
    sortValue: (row) => row.lines_count,
    sortType: "number",
    render: (row) => row.lines_count,
  },
  {
    key: "submitted_at",
    label: "Submitted",
    cellClassName: "text-xs",
    sortValue: (row) => row.submitted_at,
    sortType: "date",
    render: (row) => formatDateTime(row.submitted_at),
  },
];

const ORDER_COLUMNS: DataTableColumn<ReportOrderRow>[] = [
  {
    key: "reference",
    label: "Reference",
    cardTitle: true,
    cellClassName: "font-mono text-xs",
    sortValue: (row) => row.reference,
    sortType: "reference",
    render: (row) => row.reference,
  },
  {
    key: "supplier",
    label: "Supplier",
    render: (row) => row.supplier ?? "—",
  },
  {
    key: "status",
    label: "Status",
    sortValue: (row) => row.status,
    sortType: "status",
    render: (row) => <StatusPill label={row.status_label ?? humanize(row.status)} tone={statusTone(row.status)} />,
  },
  {
    key: "total_amount",
    label: "Total",
    align: "right",
    sortValue: (row) => row.total_amount,
    sortType: "currency",
    render: (row) => formatMoney(row.total_amount, row.currency),
  },
  {
    key: "progress",
    label: "Progress",
    align: "right",
    cellClassName: "text-xs",
    render: (row) => (
      <>
        {row.progress}%
        <span className="block text-[var(--color-text-secondary)]">
          {formatQuantity(row.received_quantity)} / {formatQuantity(row.ordered_quantity)}
        </span>
      </>
    ),
  },
  {
    key: "expected_delivery_date",
    label: "Expected",
    cellClassName: "text-xs",
    sortValue: (row) => row.expected_delivery_date,
    sortType: "date",
    render: (row) => formatDate(row.expected_delivery_date),
  },
  {
    key: "approved_by",
    label: "Approved by",
    hideBelow: "lg",
    cellClassName: "text-xs",
    render: (row) => row.approved_by ?? "—",
  },
];

const RECEIPT_COLUMNS: DataTableColumn<GoodsReceiptRow>[] = [
  {
    key: "reference",
    label: "Reference",
    cardTitle: true,
    cellClassName: "font-mono text-xs",
    sortValue: (row) => row.reference,
    sortType: "reference",
    render: (row) => row.reference,
  },
  {
    key: "purchase_order",
    label: "Purchase order",
    cellClassName: "font-mono text-xs",
    render: (row) => row.purchase_order ?? "—",
  },
  {
    key: "supplier",
    label: "Supplier",
    render: (row) => row.supplier ?? "—",
  },
  {
    key: "received_by",
    label: "Received by",
    hideBelow: "lg",
    render: (row) => row.received_by ?? "—",
  },
  {
    key: "received_at",
    label: "Received",
    cellClassName: "text-xs",
    sortValue: (row) => row.received_at,
    sortType: "date",
    render: (row) => formatDateTime(row.received_at),
  },
  {
    key: "lines",
    label: "Lines",
    cellClassName: "text-xs",
    render: (row) => row.lines
        .map((line) => `${line.item ?? line.sku}: ${line.accepted_quantity} accepted / ${line.delivered_quantity}`)
        .join(" · "),
  },
];

const INVOICE_COLUMNS: DataTableColumn<SupplierInvoiceRow>[] = [
  {
    key: "reference",
    label: "Reference",
    cardTitle: true,
    cellClassName: "font-mono text-xs",
    sortValue: (row) => row.reference,
    sortType: "reference",
    render: (row) => row.reference,
  },
  {
    key: "supplier",
    label: "Supplier",
    render: (row) => row.supplier ?? "—",
  },
  {
    key: "invoice_number",
    label: "Invoice",
    sortValue: (row) => row.invoice_number,
    sortType: "reference",
    render: (row) => row.invoice_number,
  },
  {
    key: "invoice_date",
    label: "Date",
    hideBelow: "md",
    cellClassName: "text-xs",
    sortValue: (row) => row.invoice_date,
    sortType: "date",
    render: (row) => formatDate(row.invoice_date),
  },
  {
    key: "due_date",
    label: "Due",
    cellClassName: "text-xs",
    sortValue: (row) => row.due_date,
    sortType: "date",
    render: (row) => formatDate(row.due_date),
  },
  {
    key: "amount",
    label: "Amount",
    align: "right",
    cellClassName: "font-semibold",
    sortValue: (row) => row.amount,
    sortType: "currency",
    render: (row) => formatMoney(row.amount, row.currency),
  },
  {
    key: "purchase_order",
    label: "Purchase order",
    hideBelow: "lg",
    cellClassName: "font-mono text-xs",
    render: (row) => row.purchase_order ?? "—",
  },
  {
    key: "status",
    label: "Status",
    render: (row) => <StatusPill label={humanize(row.status)} tone="neutral" />,
  },
];

const SUPPLIER_COLUMNS: DataTableColumn<ReportSupplierRow>[] = [
  {
    key: "name",
    label: "Supplier",
    cardTitle: true,
    sortValue: (row) => row.name,
    sortType: "text",
    render: (row) => (
      <>
        <span className="font-semibold">{row.name}</span>
        <span className="block font-mono text-xs text-[var(--color-text-secondary)]">{row.code}</span>
      </>
    ),
  },
  {
    key: "categories",
    label: "Categories",
    hideBelow: "lg",
    cellClassName: "text-xs",
    render: (row) => row.categories.join(", ") || "—",
  },
  {
    key: "purchase_order_count",
    label: "Orders",
    align: "right",
    render: (row) => row.purchase_order_count,
  },
  {
    key: "receipt_count",
    label: "Receipts",
    align: "right",
    render: (row) => row.receipt_count,
  },
  {
    key: "last_delivery_date",
    label: "Last delivery",
    hideBelow: "md",
    cellClassName: "text-xs",
    render: (row) => formatDate(row.last_delivery_date),
  },
  {
    key: "rejected_or_damaged_lines",
    label: "Rejected / damaged",
    align: "right",
    render: (row) => row.rejected_or_damaged_lines,
  },
];

const DEMAND_COLUMNS: DataTableColumn<DemandItem>[] = [
  {
    key: "name",
    label: "Item",
    cardTitle: true,
    cellClassName: "font-semibold",
    sortValue: (row) => row.name,
    sortType: "text",
    render: (row) => row.name,
  },
  {
    key: "quantity",
    label: "Quantity",
    align: "right",
    sortValue: (row) => row.quantity,
    sortType: "number",
    render: (row) => row.quantity,
  },
  {
    key: "orders",
    label: "Orders",
    align: "right",
    sortValue: (row) => row.orders,
    sortType: "number",
    render: (row) => row.orders,
  },
];

export default function AdminProcurementReportsPage() {
  const { user } = useAuth();
  const { success } = useToast();
  const canRecordInvoice = hasAnyPermission(user?.permissions ?? [], ["procurement.manage_supplier_invoices"], user?.roles);

  const [tab, setTab] = useState<TabKey>("requisitions");
  const [rows, setRows] = useState<ReportRows>(EMPTY_ROWS);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState<PageSizeOption>(DEFAULT_PAGE_SIZE);
  const [sort, setSort] = useState<SortState>(null);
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

      const params: Record<string, string | number> = { page, per_page: pageSize, ...serverSortParams(sort) };
      if (statusFilter && (tab === "requisitions" || tab === "purchase-orders")) params.status = statusFilter;

      const response = await api.get<{ data: ReportRows[typeof tab]; meta: PageMeta; outstanding_recorded_amount?: string; policy?: string }>(`/admin/procurement/reports/${tab}`, { params });
      setRows((previous) => ({ ...previous, [tab]: response.data.data }));
      setMeta(response.data.meta);
      setOutstanding(response.data.outstanding_recorded_amount ?? null);
      setPolicy(response.data.policy ?? null);
    } catch (requestError) {
      setError(apiMessage(requestError, "The procurement report could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [tab, page, pageSize, sort, statusFilter]);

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

  const server: DataTableServer = {
    page,
    pageCount: meta?.last_page ?? 1,
    total: meta?.total ?? 0,
    pageSize,
    sort,
    onPage: setPage,
    onPageSizeChange: (size) => {
      setPageSize(size);
      setPage(1);
    },
    onSort: (next) => {
      setSort(next);
      setPage(1);
    },
    busy: loading,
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
          setSort(null);
          if (next !== tab) setMeta(null);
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

        {tab === "demand" ? (
          loading ? (
            <LoadingState />
          ) : demand ? (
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
                <DataTable
                  columns={DEMAND_COLUMNS}
                  rows={demand.confirmed_orders.items}
                  rowKey={(row) => row.name}
                  caption="Demanded menu items"
                  density="compact"
                  emptyLabel="No confirmed order line is outstanding."
                />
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
        ) : tab === "requisitions" ? (
          <DataTable
            columns={REQUISITION_COLUMNS}
            rows={rows.requisitions}
            rowKey={(row) => row.id}
            caption="Requisition report"
            density="compact"
            key={tab}
            loading={loading}
            server={server}
            emptyLabel="No record matches this filter."
          />
        ) : tab === "purchase-orders" ? (
          <DataTable
            columns={ORDER_COLUMNS}
            rows={rows["purchase-orders"]}
            rowKey={(row) => row.id}
            caption="Purchase order report"
            density="compact"
            key={tab}
            loading={loading}
            server={server}
            emptyLabel="No record matches this filter."
          />
        ) : tab === "receipts" ? (
          <DataTable
            columns={RECEIPT_COLUMNS}
            rows={rows.receipts}
            rowKey={(row) => row.id}
            caption="Goods receipt report"
            density="compact"
            key={tab}
            loading={loading}
            server={server}
            emptyLabel="No record matches this filter."
          />
        ) : tab === "invoices" ? (
          <DataTable
            columns={INVOICE_COLUMNS}
            rows={rows.invoices}
            rowKey={(row) => row.id}
            caption="Supplier invoice report"
            density="compact"
            key={tab}
            loading={loading}
            server={server}
            emptyLabel="No record matches this filter."
          />
        ) : (
          <DataTable
            columns={SUPPLIER_COLUMNS}
            rows={rows.suppliers}
            rowKey={(row) => row.id}
            caption="Supplier activity report"
            density="compact"
            key={tab}
            loading={loading}
            server={server}
            emptyLabel="No record matches this filter."
          />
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
