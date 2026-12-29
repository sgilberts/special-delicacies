import { useCallback, useEffect, useState } from "react";
import { Loader2, Pencil, Plus, Power, RefreshCw } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useToast } from "@/components/ui/useToast";
import {
  apiMessage,
  formatDate,
  formatDateTime,
  formatMoney,
  humanize,
  statusTone,
  type Paged,
  type PageMeta,
  type StockCategory,
  type SupplierDetail,
  type SupplierRow,
} from "@/lib/inventory";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { DEFAULT_PAGE_SIZE, serverSortParams, type PageSizeOption, type SortState } from "@/lib/tableModel";
import {
  ErrorBanner,
  Field,
  LoadingState,
  Modal,
  PageHeader,
  Panel,
  StatusPill,
  buttonPrimary,
  buttonSecondary,
  inputClass,
} from "@/components/inventory/InventoryUi";

interface SupplierFormState {
  code: string;
  name: string;
  contact_person: string;
  email: string;
  phone: string;
  address: string;
  notes: string;
  is_active: boolean;
  category_ids: number[];
}

const emptyForm: SupplierFormState = {
  code: "",
  name: "",
  contact_person: "",
  email: "",
  phone: "",
  address: "",
  notes: "",
  is_active: true,
  category_ids: [],
};

type SupplierPurchaseOrder = SupplierDetail["recent_purchase_orders"][number];
type SupplierInvoice = SupplierDetail["recent_invoices"][number];

// The supplier detail lists arrive with the supplier record, so they sort and page on the client.
const purchaseOrderColumns: DataTableColumn<SupplierPurchaseOrder>[] = [
  {
    key: "reference",
    label: "Reference",
    cardTitle: true,
    sortValue: (order) => order.reference,
    sortType: "reference",
    render: (order) => <span className="font-mono text-xs">{order.reference}</span>,
  },
  {
    key: "status",
    label: "Status",
    sortValue: (order) => order.status_label ?? humanize(order.status),
    sortType: "status",
    render: (order) => <StatusPill label={order.status_label ?? humanize(order.status)} tone={statusTone(order.status)} />,
  },
  {
    key: "total",
    label: "Total",
    align: "right",
    sortValue: (order) => order.total_amount,
    sortType: "currency",
    render: (order) => <span className="tabular-nums">{formatMoney(order.total_amount, order.currency)}</span>,
  },
  {
    key: "lines",
    label: "Lines",
    align: "right",
    sortValue: (order) => order.lines_count,
    sortType: "number",
    render: (order) => <span className="tabular-nums">{order.lines_count}</span>,
  },
  {
    key: "created",
    label: "Created",
    hideBelow: "md",
    sortValue: (order) => order.created_at,
    sortType: "date",
    render: (order) => <span className="text-xs">{formatDate(order.created_at)}</span>,
  },
];

const invoiceColumns: DataTableColumn<SupplierInvoice>[] = [
  {
    key: "reference",
    label: "Reference",
    cardTitle: true,
    sortValue: (invoice) => invoice.reference,
    sortType: "reference",
    render: (invoice) => <span className="font-mono text-xs">{invoice.reference}</span>,
  },
  {
    key: "invoice_number",
    label: "Invoice",
    sortValue: (invoice) => invoice.invoice_number,
    sortType: "text",
    render: (invoice) => invoice.invoice_number,
  },
  {
    key: "invoice_date",
    label: "Date",
    hideBelow: "md",
    sortValue: (invoice) => invoice.invoice_date,
    sortType: "date",
    render: (invoice) => <span className="text-xs">{formatDate(invoice.invoice_date)}</span>,
  },
  {
    key: "due_date",
    label: "Due",
    hideBelow: "md",
    sortValue: (invoice) => invoice.due_date,
    sortType: "date",
    render: (invoice) => <span className="text-xs">{formatDate(invoice.due_date)}</span>,
  },
  {
    key: "amount",
    label: "Amount",
    align: "right",
    sortValue: (invoice) => invoice.amount,
    sortType: "currency",
    render: (invoice) => <span className="tabular-nums">{formatMoney(invoice.amount, invoice.currency)}</span>,
  },
];

export default function AdminSuppliersPage() {
  const { user } = useAuth();
  const { success, error: toastError } = useToast();
  const canManage = hasAnyPermission(user?.permissions ?? [], ["suppliers.manage"], user?.roles);

  const [rows, setRows] = useState<SupplierRow[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState<PageSizeOption>(DEFAULT_PAGE_SIZE);
  const [sort, setSort] = useState<SortState>(null);
  const [search, setSearch] = useState("");
  const [statusFilter, setStatusFilter] = useState("");
  const [categoryFilter, setCategoryFilter] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const [categories, setCategories] = useState<StockCategory[]>([]);
  const [modal, setModal] = useState<{ open: boolean; supplier: SupplierRow | null }>({ open: false, supplier: null });
  const [form, setForm] = useState<SupplierFormState>(emptyForm);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState("");

  const [detail, setDetail] = useState<SupplierDetail | null>(null);
  const [detailLoading, setDetailLoading] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get<Paged<SupplierRow>>("/admin/suppliers", {
        params: {
          page,
          per_page: pageSize,
          ...serverSortParams(sort),
          ...(search ? { search } : {}),
          ...(statusFilter ? { status: statusFilter } : {}),
          ...(categoryFilter ? { category_id: categoryFilter } : {}),
        },
      });
      setRows(response.data.data);
      setMeta(response.data.meta);
    } catch (requestError) {
      setError(apiMessage(requestError, "The supplier directory could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [page, pageSize, sort, search, statusFilter, categoryFilter]);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    api
      .get<{ data: StockCategory[] }>("/admin/inventory/catalogue/categories")
      .then((response) => setCategories(response.data.data))
      .catch(() => undefined);
  }, []);

  const handlePageSizeChange = (size: PageSizeOption) => {
    setPageSize(size);
    setPage(1);
  };

  const handleSortChange = (next: SortState) => {
    setSort(next);
    setPage(1);
  };

  const openCreate = () => {
    setForm(emptyForm);
    setFormError("");
    setModal({ open: true, supplier: null });
  };

  const openEdit = (supplier: SupplierRow) => {
    setForm({
      code: supplier.code,
      name: supplier.name,
      contact_person: supplier.contact_person ?? "",
      email: supplier.email ?? "",
      phone: supplier.phone ?? "",
      address: "",
      notes: "",
      is_active: supplier.is_active,
      category_ids: supplier.categories.map((category) => category.id),
    });
    setFormError("");
    setModal({ open: true, supplier });
  };

  const save = async () => {
    setSaving(true);
    setFormError("");
    try {
      const payload = {
        code: form.code.trim() || null,
        name: form.name.trim(),
        contact_person: form.contact_person.trim() || null,
        email: form.email.trim() || null,
        phone: form.phone.trim() || null,
        address: form.address.trim() || null,
        notes: form.notes.trim() || null,
        is_active: form.is_active,
        category_ids: form.category_ids,
      };
      if (modal.supplier) {
        await api.put(`/admin/suppliers/${modal.supplier.id}`, payload);
        success("Supplier updated.");
      } else {
        await api.post("/admin/suppliers", payload);
        success("Supplier created.");
      }
      setModal({ open: false, supplier: null });
      await load();
    } catch (requestError) {
      setFormError(apiMessage(requestError, "The supplier could not be saved."));
    } finally {
      setSaving(false);
    }
  };

  const deactivate = async (supplier: SupplierRow) => {
    try {
      await api.post(`/admin/suppliers/${supplier.id}/deactivate`);
      success("Supplier deactivated. Historical orders and invoices are preserved.");
      await load();
    } catch (requestError) {
      toastError(apiMessage(requestError, "The supplier could not be deactivated."));
    }
  };

  const openDetail = async (supplier: SupplierRow) => {
    setDetailLoading(true);
    try {
      const response = await api.get<{ data: SupplierDetail }>(`/admin/suppliers/${supplier.id}`);
      setDetail(response.data.data);
    } catch (requestError) {
      toastError(apiMessage(requestError, "The supplier record could not be opened."));
    } finally {
      setDetailLoading(false);
    }
  };

  // The API sorts and paginates; `sortValue` only marks the headers it accepts as sort keys.
  const columns: DataTableColumn<SupplierRow>[] = [
    {
      key: "code",
      label: "Code",
      hideBelow: "md",
      sortValue: (supplier) => supplier.code,
      sortType: "reference",
      render: (supplier) => <span className="font-mono text-xs">{supplier.code}</span>,
    },
    {
      key: "supplier",
      label: "Supplier",
      cardTitle: true,
      sortValue: (supplier) => supplier.name,
      sortType: "text",
      render: (supplier) => <span className="font-semibold">{supplier.name}</span>,
    },
    {
      key: "contact",
      label: "Contact",
      sortValue: (supplier) => supplier.contact_person,
      sortType: "text",
      render: (supplier) => (
        <span className="text-xs">
          {supplier.contact_person ?? "—"}
          {supplier.phone && <span className="block text-[var(--color-text-secondary)]">{supplier.phone}</span>}
          {supplier.email && <span className="block text-[var(--color-text-secondary)]">{supplier.email}</span>}
        </span>
      ),
    },
    {
      key: "categories",
      label: "Categories",
      hideBelow: "md",
      render: (supplier) => <span className="text-xs">{supplier.categories.map((category) => category.name).join(", ") || "—"}</span>,
    },
    {
      key: "status",
      label: "Status",
      sortValue: (supplier) => supplier.is_active ? "Active" : "Inactive",
      sortType: "status",
      render: (supplier) => (
        <StatusPill label={supplier.is_active ? "Active" : "Inactive"} tone={supplier.is_active ? "success" : "neutral"} />
      ),
    },
    {
      key: "actions",
      label: "",
      align: "right",
      cardActions: true,
      render: (supplier) => (
        <div className="flex justify-end gap-1">
          <Tooltip label={`Open ${supplier.name}`}>
            <button
              type="button"
              className={buttonSecondary}
              onClick={() => void openDetail(supplier)}
              aria-label={`Open ${supplier.name}`}
            >
              Open
            </button>
          </Tooltip>
          {canManage && (
            <>
              <Tooltip label={`Edit ${supplier.name}`}>
                <button
                  type="button"
                  className={buttonSecondary}
                  onClick={() => openEdit(supplier)}
                  aria-label={`Edit ${supplier.name}`}
                >
                  <Pencil className="h-3.5 w-3.5" />
                </button>
              </Tooltip>
              {supplier.is_active && (
                <Tooltip label={`Deactivate ${supplier.name}`}>
                  <button
                    type="button"
                    className={buttonSecondary}
                    onClick={() => void deactivate(supplier)}
                    aria-label={`Deactivate ${supplier.name}`}
                  >
                    <Power className="h-3.5 w-3.5" />
                  </button>
                </Tooltip>
              )}
            </>
          )}
        </div>
      ),
    },
  ];

  return (
    <div>
      <PageHeader
        title="Suppliers"
        subtitle="Directory and raw operational activity. No supplier score or rating is calculated."
        actions={
          <>
            <Tooltip label="Reload the supplier directory">
              <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading} aria-label="Refresh suppliers">
                <RefreshCw className={`h-4 w-4 ${loading ? "animate-spin" : ""}`} /> Refresh
              </button>
            </Tooltip>
            {canManage && (
              <button type="button" className={buttonPrimary} onClick={openCreate}>
                <Plus className="h-4 w-4" /> New supplier
              </button>
            )}
          </>
        }
      />

      <ErrorBanner message={error} />

      <Panel>
        <DataTable
          columns={columns}
          rows={rows}
          rowKey={(supplier) => supplier.id}
          caption="Supplier directory"
          loading={loading}
          emptyLabel="No supplier matches these filters."
          defaultPageSize={DEFAULT_PAGE_SIZE}
          toolbar={
            <div className="grid w-full gap-2 sm:grid-cols-3">
              <input
                className={inputClass}
                placeholder="Search name, code, email or phone"
                value={search}
                onChange={(event) => {
                  setPage(1);
                  setSearch(event.target.value);
                }}
              />
              <select
                className={inputClass}
                value={statusFilter}
                onChange={(event) => {
                  setPage(1);
                  setStatusFilter(event.target.value);
                }}
              >
                <option value="">All statuses</option>
                <option value="active">Active</option>
                <option value="inactive">Inactive</option>
              </select>
              <select
                className={inputClass}
                value={categoryFilter}
                onChange={(event) => {
                  setPage(1);
                  setCategoryFilter(event.target.value);
                }}
              >
                <option value="">All categories</option>
                {categories.map((category) => (
                  <option key={category.id} value={category.id}>
                    {category.name}
                  </option>
                ))}
              </select>
            </div>
          }
          server={{
            page,
            pageCount: meta?.last_page ?? 1,
            total: meta?.total ?? rows.length,
            pageSize,
            sort,
            onPage: setPage,
            onPageSizeChange: handlePageSizeChange,
            onSort: handleSortChange,
            busy: loading,
          }}
        />
      </Panel>

      {modal.open && (
        <Modal
          title={modal.supplier ? `Edit ${modal.supplier.name}` : "New supplier"}
          wide
          onClose={() => setModal({ open: false, supplier: null })}
          footer={
            <>
              <button type="button" className={buttonSecondary} onClick={() => setModal({ open: false, supplier: null })}>
                Cancel
              </button>
              <button type="button" className={buttonPrimary} onClick={() => void save()} disabled={saving}>
                {saving && <Loader2 className="h-4 w-4 animate-spin" />} Save supplier
              </button>
            </>
          }
        >
          <ErrorBanner message={formError} />
          <div className="grid gap-3 sm:grid-cols-2">
            <Field label="Code" hint="Leave empty to generate one.">
              <input className={inputClass} value={form.code} onChange={(event) => setForm({ ...form, code: event.target.value })} />
            </Field>
            <Field label="Name">
              <input className={inputClass} value={form.name} onChange={(event) => setForm({ ...form, name: event.target.value })} />
            </Field>
            <Field label="Contact person">
              <input className={inputClass} value={form.contact_person} onChange={(event) => setForm({ ...form, contact_person: event.target.value })} />
            </Field>
            <Field label="Phone">
              <input className={inputClass} value={form.phone} onChange={(event) => setForm({ ...form, phone: event.target.value })} />
            </Field>
            <Field label="Email">
              <input type="email" className={inputClass} value={form.email} onChange={(event) => setForm({ ...form, email: event.target.value })} />
            </Field>
            <Field label="Status">
              <select
                className={inputClass}
                value={form.is_active ? "1" : "0"}
                onChange={(event) => setForm({ ...form, is_active: event.target.value === "1" })}
              >
                <option value="1">Active</option>
                <option value="0">Inactive</option>
              </select>
            </Field>
            <div className="sm:col-span-2">
              <Field label="Address">
                <input className={inputClass} value={form.address} onChange={(event) => setForm({ ...form, address: event.target.value })} />
              </Field>
            </div>
            <div className="sm:col-span-2">
              <Field label="Notes">
                <textarea className={inputClass} rows={2} value={form.notes} onChange={(event) => setForm({ ...form, notes: event.target.value })} />
              </Field>
            </div>
          </div>
          <div className="mt-3">
            <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Supplied categories</span>
            <div className="flex flex-wrap gap-2">
              {categories.map((category) => (
                <label key={category.id} className="flex items-center gap-2 rounded-lg border border-[var(--color-border)] px-3 py-1.5 text-sm">
                  <input
                    type="checkbox"
                    checked={form.category_ids.includes(category.id)}
                    onChange={(event) =>
                      setForm({
                        ...form,
                        category_ids: event.target.checked
                          ? [...form.category_ids, category.id]
                          : form.category_ids.filter((id) => id !== category.id),
                      })
                    }
                  />
                  {category.name}
                </label>
              ))}
            </div>
          </div>
        </Modal>
      )}

      {(detail || detailLoading) && (
        <Modal title={detail ? detail.name : "Loading supplier…"} wide onClose={() => setDetail(null)}>
          {detailLoading || !detail ? (
            <LoadingState />
          ) : (
            <>
              <div className="mb-4 grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
                <div>
                  <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Code</p>
                  <p className="font-mono text-xs">{detail.code}</p>
                </div>
                <div>
                  <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Status</p>
                  <StatusPill label={detail.is_active ? "Active" : "Inactive"} tone={detail.is_active ? "success" : "neutral"} />
                </div>
                <div>
                  <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Purchase orders</p>
                  <p className="font-semibold">{detail.activity.purchase_orders}</p>
                </div>
                <div>
                  <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Receipts</p>
                  <p className="font-semibold">{detail.activity.completed_receipts}</p>
                </div>
                <div>
                  <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Partial receipts</p>
                  <p className="font-semibold">{detail.activity.partial_receipts}</p>
                </div>
                <div>
                  <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Rejected / damaged lines</p>
                  <p className="font-semibold">{detail.activity.rejected_or_damaged_lines}</p>
                </div>
                <div>
                  <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Last delivery</p>
                  <p className="text-xs">{formatDate(detail.activity.last_delivery_date)}</p>
                </div>
                <div>
                  <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Recorded invoices</p>
                  <p className="font-semibold">{formatMoney(detail.activity.recorded_invoice_amount)}</p>
                  <p className="text-[10px] text-[var(--color-text-secondary)]">{detail.activity.recorded_invoice_count} recorded</p>
                </div>
              </div>

              {(detail.contact_person || detail.phone || detail.email || detail.address) && (
                <div className="mb-4 rounded-xl bg-[var(--color-surface-secondary)] px-4 py-3 text-xs text-[var(--color-text-secondary)]">
                  {[detail.contact_person, detail.phone, detail.email, detail.address].filter(Boolean).join(" · ")}
                </div>
              )}

              <h3 className="mb-2 text-sm font-bold text-[var(--color-text)]">Recent purchase orders</h3>
              {detail.recent_purchase_orders.length === 0 ? (
                <p className="mb-4 text-xs text-[var(--color-text-secondary)]">No purchase order has been raised for this supplier.</p>
              ) : (
                <DataTable
                  columns={purchaseOrderColumns}
                  rows={detail.recent_purchase_orders}
                  rowKey={(order) => order.reference}
                  caption={`Recent purchase orders for ${detail.name}`}
                  defaultPageSize={DEFAULT_PAGE_SIZE}
                  emptyLabel="No purchase order has been raised for this supplier."
                />
              )}

              <h3 className="mb-2 mt-4 text-sm font-bold text-[var(--color-text)]">Recent invoices</h3>
              {detail.recent_invoices.length === 0 ? (
                <p className="text-xs text-[var(--color-text-secondary)]">No supplier invoice has been recorded.</p>
              ) : (
                <DataTable
                  columns={invoiceColumns}
                  rows={detail.recent_invoices}
                  rowKey={(invoice) => invoice.reference}
                  caption={`Recent invoices from ${detail.name}`}
                  defaultPageSize={DEFAULT_PAGE_SIZE}
                  emptyLabel="No supplier invoice has been recorded."
                />
              )}
              {detail.notes && <p className="mt-4 text-xs text-[var(--color-text-secondary)]">Notes: {detail.notes}</p>}
              {detail.recent_receipts.length > 0 && (
                <p className="mt-3 text-xs text-[var(--color-text-secondary)]">
                  Last receipt: {detail.recent_receipts[0].reference} · {formatDateTime(detail.recent_receipts[0].received_at)}
                </p>
              )}
            </>
          )}
        </Modal>
      )}
    </div>
  );
}
