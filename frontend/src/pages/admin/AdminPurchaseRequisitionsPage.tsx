import { useCallback, useEffect, useState } from "react";
import { Loader2, Plus, RefreshCw, Trash2 } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useToast } from "@/components/ui/useToast";
import DataTable, { type DataTableColumn, type DataTableServer } from "@/components/ui/DataTable";
import { DEFAULT_PAGE_SIZE, serverSortParams, type PageSizeOption, type SortState } from "@/lib/tableModel";
import Tooltip from "@/components/ui/Tooltip";
import {
  REQUISITION_STATUSES,
  apiMessage,
  formatDate,
  formatDateTime,
  formatQuantity,
  humanize,
  statusTone,
  type Paged,
  type PageMeta,
  type RequisitionLine,
  type RequisitionRow,
  type StockItemSelection,
  type StockLocation,
  type StockUnit,
  type SupplierRow,
} from "@/lib/inventory";
import {
  ErrorBanner,
  Field,
  Modal,
  PageHeader,
  Panel,
  StatusPill,
  buttonDanger,
  buttonPrimary,
  buttonSecondary,
  inputClass,
} from "@/components/inventory/InventoryUi";

interface DraftLine {
  stock_item_id: string;
  quantity: string;
  unit_id: string;
  preferred_supplier_id: string;
  notes: string;
}

const emptyLine: DraftLine = { stock_item_id: "", quantity: "", unit_id: "", preferred_supplier_id: "", notes: "" };

const LINE_COLUMNS: DataTableColumn<RequisitionLine>[] = [
  {
    key: "item",
    label: "Item",
    cardTitle: true,
    sortValue: (row) => row.item,
    sortType: "text",
    render: (row) => (
      <>
        <span className="font-semibold">{row.item ?? "—"}</span>
        <span className="block text-xs text-[var(--color-text-secondary)]">{row.sku}</span>
      </>
    ),
  },
  {
    key: "quantity",
    label: "Quantity",
    align: "right",
    sortValue: (row) => row.quantity,
    sortType: "number",
    render: (row) => formatQuantity(row.quantity, row.unit),
  },
  {
    key: "preferred_supplier",
    label: "Preferred supplier",
    sortValue: (row) => row.preferred_supplier,
    sortType: "text",
    render: (row) => row.preferred_supplier ?? "—",
  },
  {
    key: "notes",
    label: "Notes",
    hideBelow: "sm",
    cellClassName: "text-xs",
    sortValue: (row) => row.notes,
    sortType: "text",
    render: (row) => row.notes ?? "—",
  },
];

export default function AdminPurchaseRequisitionsPage() {
  const { user } = useAuth();
  const { success, error: toastError } = useToast();
  const permissions = user?.permissions ?? [];
  const canCreate = hasAnyPermission(permissions, ["procurement.create_requisitions"], user?.roles);
  const canApprove = hasAnyPermission(permissions, ["procurement.approve_requisitions"], user?.roles);

  const [rows, setRows] = useState<RequisitionRow[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState<PageSizeOption>(DEFAULT_PAGE_SIZE);
  const [sort, setSort] = useState<SortState>(null);
  const [statusFilter, setStatusFilter] = useState("");
  const [mine, setMine] = useState(false);
  const [search, setSearch] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const [items, setItems] = useState<StockItemSelection[]>([]);
  const [units, setUnits] = useState<StockUnit[]>([]);
  const [locations, setLocations] = useState<StockLocation[]>([]);
  const [suppliers, setSuppliers] = useState<SupplierRow[]>([]);

  const [createOpen, setCreateOpen] = useState(false);
  const [draft, setDraft] = useState({ reason: "", required_date: "", requesting_location_id: "", notes: "", lines: [{ ...emptyLine }] });
  const [busy, setBusy] = useState(false);
  const [actionError, setActionError] = useState("");

  const [detail, setDetail] = useState<RequisitionRow | null>(null);
  const [reviewNotes, setReviewNotes] = useState("");
  const [cancelReason, setCancelReason] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get<Paged<RequisitionRow>>("/admin/purchase-requisitions", {
        params: {
          page,
          per_page: pageSize,
          ...serverSortParams(sort),
          ...(statusFilter ? { status: statusFilter } : {}),
          ...(mine ? { mine: "1" } : {}),
          ...(search ? { search } : {}),
        },
      });
      setRows(response.data.data);
      setMeta(response.data.meta);
    } catch (requestError) {
      setError(apiMessage(requestError, "Purchase requisitions could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [page, pageSize, sort, statusFilter, mine, search]);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    Promise.all([
      api.get<{ data: StockItemSelection[] }>("/admin/inventory/catalogue/items-for-selection"),
      api.get<{ data: StockUnit[] }>("/admin/inventory/catalogue/units"),
      api.get<{ data: StockLocation[] }>("/admin/inventory/catalogue/locations"),
      api.get<Paged<SupplierRow>>("/admin/suppliers", { params: { per_page: 100, status: "active" } }),
    ])
      .then(([itemResponse, unitResponse, locationResponse, supplierResponse]) => {
        setItems(itemResponse.data.data);
        setUnits(unitResponse.data.data);
        setLocations(locationResponse.data.data.filter((location) => location.is_active));
        setSuppliers(supplierResponse.data.data);
      })
      .catch(() => undefined);
  }, []);

  const unitIdForItem = (itemId: string): string => {
    const item = items.find((entry) => String(entry.id) === itemId);
    if (!item) return "";
    const unit = units.find((entry) => entry.code === item.base_unit);
    return unit ? String(unit.id) : "";
  };

  const updateLine = (index: number, patch: Partial<DraftLine>) => {
    setDraft((previous) => ({
      ...previous,
      lines: previous.lines.map((line, lineIndex) => (lineIndex === index ? { ...line, ...patch } : line)),
    }));
  };

  const create = async () => {
    setBusy(true);
    setActionError("");
    try {
      await api.post("/admin/purchase-requisitions", {
        reason: draft.reason.trim(),
        required_date: draft.required_date || null,
        requesting_location_id: draft.requesting_location_id ? Number(draft.requesting_location_id) : null,
        notes: draft.notes.trim() || null,
        lines: draft.lines.map((line) => ({
          stock_item_id: Number(line.stock_item_id),
          quantity: line.quantity,
          unit_id: Number(line.unit_id),
          preferred_supplier_id: line.preferred_supplier_id ? Number(line.preferred_supplier_id) : null,
          notes: line.notes.trim() || null,
        })),
      });
      success("Requisition created as a draft.");
      setCreateOpen(false);
      setDraft({ reason: "", required_date: "", requesting_location_id: "", notes: "", lines: [{ ...emptyLine }] });
      await load();
    } catch (requestError) {
      setActionError(apiMessage(requestError, "The requisition could not be created."));
    } finally {
      setBusy(false);
    }
  };

  const openDetail = async (id: number) => {
    setActionError("");
    setReviewNotes("");
    setCancelReason("");
    try {
      const response = await api.get<{ data: RequisitionRow }>(`/admin/purchase-requisitions/${id}`);
      setDetail(response.data.data);
    } catch (requestError) {
      toastError(apiMessage(requestError, "The requisition could not be opened."));
    }
  };

  const act = async (action: "submit" | "approve" | "reject" | "cancel") => {
    if (!detail) return;
    setBusy(true);
    setActionError("");
    try {
      const payload = action === "reject" ? { review_notes: reviewNotes } : action === "approve" ? { review_notes: reviewNotes || null } : action === "cancel" ? { reason: cancelReason } : {};
      const response = await api.post<{ message: string }>(`/admin/purchase-requisitions/${detail.id}/${action}`, payload);
      success(response.data.message);
      await openDetail(detail.id);
      await load();
    } catch (requestError) {
      setActionError(apiMessage(requestError, "The requisition action failed."));
    } finally {
      setBusy(false);
    }
  };

  // Only plain columns offer a sort; the backend whitelists the same keys.
  const columns: DataTableColumn<RequisitionRow>[] = [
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
      key: "reason",
      label: "Reason",
      hideBelow: "md",
      cellClassName: "max-w-[18rem] truncate",
      sortValue: (row) => row.reason,
      sortType: "text",
      render: (row) => row.reason,
    },
    {
      key: "location",
      label: "Location",
      hideBelow: "lg",
      render: (row) => row.location ?? "—",
    },
    {
      key: "requester",
      label: "Requester",
      render: (row) => row.requester ?? "—",
    },
    {
      key: "required_date",
      label: "Required",
      cellClassName: "text-xs",
      sortValue: (row) => row.required_date,
      sortType: "date",
      render: (row) => formatDate(row.required_date),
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
      key: "actions",
      label: "Actions",
      cardActions: true,
      render: (row) => (
        <Tooltip label={`Open ${row.reference}`}>
          <button type="button" className={buttonSecondary} onClick={() => void openDetail(row.id)} aria-label={`Open ${row.reference}`}>
            Open
          </button>
        </Tooltip>
      ),
    },
  ];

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
        title="Purchase requisitions"
        subtitle="Requests are approved independently of the person who raised them."
        actions={
          <>
            <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading}>
              <RefreshCw className={`h-4 w-4 ${loading ? "animate-spin" : ""}`} /> Refresh
            </button>
            {canCreate && (
              <button type="button" className={buttonPrimary} onClick={() => setCreateOpen(true)}>
                <Plus className="h-4 w-4" /> New requisition
              </button>
            )}
          </>
        }
      />

      <ErrorBanner message={error} />

      <Panel>
        <div className="mb-4 grid gap-2 sm:grid-cols-4">
          <input
            className={inputClass}
            placeholder="Search reference or reason"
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
            {REQUISITION_STATUSES.map((status) => (
              <option key={status} value={status}>
                {humanize(status)}
              </option>
            ))}
          </select>
          <label className="flex items-center gap-2 text-sm text-[var(--color-text)]">
            <input
              type="checkbox"
              checked={mine}
              onChange={(event) => {
                setPage(1);
                setMine(event.target.checked);
              }}
            />
            Only mine
          </label>
        </div>

        <DataTable
          columns={columns}
          rows={rows}
          rowKey={(row) => row.id}
          caption="Purchase requisitions"
          density="compact"
          loading={loading}
          server={server}
          emptyLabel="No requisition matches these filters."
        />
      </Panel>

      {createOpen && (
        <Modal
          title="New purchase requisition"
          wide
          onClose={() => setCreateOpen(false)}
          footer={
            <>
              <button type="button" className={buttonSecondary} onClick={() => setCreateOpen(false)}>
                Cancel
              </button>
              <button type="button" className={buttonPrimary} disabled={busy} onClick={() => void create()}>
                {busy && <Loader2 className="h-4 w-4 animate-spin" />} Create draft
              </button>
            </>
          }
        >
          <ErrorBanner message={actionError} />
          <div className="grid gap-3 sm:grid-cols-2">
            <Field label="Reason">
              <input className={inputClass} value={draft.reason} onChange={(event) => setDraft({ ...draft, reason: event.target.value })} />
            </Field>
            <Field label="Required date">
              <input type="date" className={inputClass} value={draft.required_date} onChange={(event) => setDraft({ ...draft, required_date: event.target.value })} />
            </Field>
            <Field label="Requesting location">
              <select className={inputClass} value={draft.requesting_location_id} onChange={(event) => setDraft({ ...draft, requesting_location_id: event.target.value })}>
                <option value="">No specific location</option>
                {locations.map((location) => (
                  <option key={location.id} value={location.id}>
                    {location.name}
                  </option>
                ))}
              </select>
            </Field>
            <Field label="Notes">
              <input className={inputClass} value={draft.notes} onChange={(event) => setDraft({ ...draft, notes: event.target.value })} />
            </Field>
          </div>

          <div className="mt-4 space-y-3">
            <div className="flex items-center justify-between">
              <span className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Lines</span>
              <button type="button" className={buttonSecondary} onClick={() => setDraft({ ...draft, lines: [...draft.lines, { ...emptyLine }] })}>
                <Plus className="h-3.5 w-3.5" /> Add line
              </button>
            </div>
            {draft.lines.map((line, index) => (
              <div key={index} className="grid gap-2 rounded-xl border border-[var(--color-border)] p-3 sm:grid-cols-2 lg:grid-cols-6">
                <div className="lg:col-span-2">
                  <Field label="Item">
                    <select
                      className={inputClass}
                      value={line.stock_item_id}
                      onChange={(event) => updateLine(index, { stock_item_id: event.target.value, unit_id: unitIdForItem(event.target.value) })}
                    >
                      <option value="">Select item</option>
                      {items.map((item) => (
                        <option key={item.id} value={item.id}>
                          {item.sku} — {item.name}
                        </option>
                      ))}
                    </select>
                  </Field>
                </div>
                <Field label="Quantity">
                  <input type="number" min="0" step="0.001" className={inputClass} value={line.quantity} onChange={(event) => updateLine(index, { quantity: event.target.value })} />
                </Field>
                <Field label="Unit">
                  <select className={inputClass} value={line.unit_id} onChange={(event) => updateLine(index, { unit_id: event.target.value })}>
                    <option value="">Unit</option>
                    {units.map((unit) => (
                      <option key={unit.id} value={unit.id}>
                        {unit.code}
                      </option>
                    ))}
                  </select>
                </Field>
                <Field label="Preferred supplier">
                  <select className={inputClass} value={line.preferred_supplier_id} onChange={(event) => updateLine(index, { preferred_supplier_id: event.target.value })}>
                    <option value="">Any supplier</option>
                    {suppliers.map((supplier) => (
                      <option key={supplier.id} value={supplier.id}>
                        {supplier.name}
                      </option>
                    ))}
                  </select>
                </Field>
                <div className="flex items-end">
                  <button
                    type="button"
                    className={buttonSecondary}
                    disabled={draft.lines.length === 1}
                    onClick={() => setDraft({ ...draft, lines: draft.lines.filter((_, lineIndex) => lineIndex !== index) })}
                  >
                    <Trash2 className="h-3.5 w-3.5" />
                  </button>
                </div>
              </div>
            ))}
          </div>
        </Modal>
      )}

      {detail && (
        <Modal
          title={`Requisition ${detail.reference}`}
          wide
          onClose={() => setDetail(null)}
          footer={
            <>
              <button type="button" className={buttonSecondary} onClick={() => setDetail(null)}>
                Close
              </button>
              {detail.status === "draft" && canCreate && (
                <>
                  <button type="button" className={buttonDanger} disabled={busy || cancelReason.trim().length < 3} onClick={() => void act("cancel")}>
                    Cancel
                  </button>
                  <button type="button" className={buttonPrimary} disabled={busy} onClick={() => void act("submit")}>
                    Submit for approval
                  </button>
                </>
              )}
              {detail.status === "submitted" && canApprove && (
                <>
                  <button type="button" className={buttonDanger} disabled={busy || reviewNotes.trim().length < 3} onClick={() => void act("reject")}>
                    Reject
                  </button>
                  <button type="button" className={buttonPrimary} disabled={busy} onClick={() => void act("approve")}>
                    Approve
                  </button>
                </>
              )}
            </>
          }
        >
          <ErrorBanner message={actionError} />
          <div className="mb-4 grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
            <div>
              <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Status</p>
              <StatusPill label={humanize(detail.status)} tone={statusTone(detail.status)} />
            </div>
            <div>
              <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Requester</p>
              <p className="text-xs">{detail.requester ?? "—"}</p>
            </div>
            <div>
              <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Required</p>
              <p className="text-xs">{formatDate(detail.required_date)}</p>
            </div>
            <div>
              <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Reviewer</p>
              <p className="text-xs">{detail.reviewer ?? "—"}</p>
            </div>
          </div>
          <p className="mb-4 text-sm text-[var(--color-text)]">{detail.reason}</p>

          <DataTable
            key={detail.id}
            columns={LINE_COLUMNS}
            rows={detail.lines}
            rowKey={(line, index) => line.id ?? index}
            caption="Requisition lines"
            density="compact"
            emptyLabel="This requisition has no lines."
          />

          {(detail.status === "submitted" && canApprove) || (detail.status === "draft" && canCreate) ? (
            <div className="mt-4 grid gap-3 sm:grid-cols-2">
              {detail.status === "submitted" && canApprove && (
                <Field label="Review notes" hint="Required when rejecting.">
                  <input className={inputClass} value={reviewNotes} onChange={(event) => setReviewNotes(event.target.value)} />
                </Field>
              )}
              {detail.status === "draft" && canCreate && (
                <Field label="Cancellation reason" hint="Required to cancel a draft.">
                  <input className={inputClass} value={cancelReason} onChange={(event) => setCancelReason(event.target.value)} />
                </Field>
              )}
            </div>
          ) : null}

          {detail.review_notes && <p className="mt-3 text-xs text-[var(--color-text-secondary)]">Review notes: {detail.review_notes}</p>}

          {detail.events && detail.events.length > 0 && (
            <div className="mt-4">
              <h3 className="mb-2 text-sm font-bold text-[var(--color-text)]">History</h3>
              <ul className="space-y-1 text-xs text-[var(--color-text-secondary)]">
                {detail.events.map((event, index) => (
                  <li key={index}>
                    {humanize(event.action)} · {event.actor ?? "system"} · {formatDateTime(event.at)}
                    {event.notes ? ` — ${event.notes}` : ""}
                  </li>
                ))}
              </ul>
            </div>
          )}
        </Modal>
      )}
    </div>
  );
}
