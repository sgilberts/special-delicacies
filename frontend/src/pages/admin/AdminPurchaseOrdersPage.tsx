import { useEffect, useMemo, useState } from "react";
import { Loader2, PackageCheck, Plus, RefreshCw, Trash2 } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useCollection } from "@/hooks/useCollection";
import { useToast } from "@/components/ui/useToast";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import {
  PURCHASE_ORDER_STATUSES,
  apiMessage,
  formatDate,
  formatDateTime,
  formatMoney,
  formatQuantity,
  humanize,
  statusTone,
  type Paged,
  type PurchaseOrderDetail,
  type PurchaseOrderRow,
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
  TableShell,
  Td,
  Th,
  buttonDanger,
  buttonPrimary,
  buttonSecondary,
  inputClass,
} from "@/components/inventory/InventoryUi";

interface DraftLine {
  stock_item_id: string;
  quantity: string;
  unit_id: string;
  unit_price: string;
  notes: string;
}

interface ReceiveLine {
  purchase_order_line_id: number;
  item: string;
  unit: string | null;
  remaining: string;
  tracks_batches: boolean;
  delivered_quantity: string;
  accepted_quantity: string;
  rejected_quantity: string;
  damaged_quantity: string;
  batch_reference: string;
  expiry_date: string;
  rejection_reason: string;
}

const emptyLine: DraftLine = { stock_item_id: "", quantity: "", unit_id: "", unit_price: "", notes: "" };

/** The row fields a purchase order detail response carries. */
function rowFromDetail(detail: PurchaseOrderDetail): Partial<PurchaseOrderRow> {
  return {
    reference: detail.reference,
    status: detail.status,
    status_label: detail.status_label,
    supplier_id: detail.supplier_id,
    supplier: detail.supplier,
    currency: detail.currency,
    total_amount: detail.total_amount,
    expected_delivery_date: detail.expected_delivery_date,
    ordered_quantity: detail.ordered_quantity,
    received_quantity: detail.received_quantity,
    remaining_quantity: detail.remaining_quantity,
    can_receive: detail.can_receive,
  };
}

export default function AdminPurchaseOrdersPage() {
  const { user } = useAuth();
  const { success, error: toastError } = useToast();
  const permissions = user?.permissions ?? [];
  const canManage = hasAnyPermission(permissions, ["procurement.manage_purchase_orders"], user?.roles);
  const canApprove = hasAnyPermission(permissions, ["procurement.approve_purchase_orders"], user?.roles);
  const canReceive = hasAnyPermission(permissions, ["procurement.receive_goods"], user?.roles);

  // The whole purchase order register is read once into the browser cache;
  // paging, sorting and the status, supplier and reference filters then run in
  // the browser, so the table never re-reads the list.
  const { rows, loading, error, merge, add, refresh } = useCollection<PurchaseOrderRow>("/admin/purchase-orders");
  const [statusFilter, setStatusFilter] = useState("");
  const [supplierFilter, setSupplierFilter] = useState("");
  const [search, setSearch] = useState("");

  const [suppliers, setSuppliers] = useState<SupplierRow[]>([]);
  const [items, setItems] = useState<StockItemSelection[]>([]);
  const [units, setUnits] = useState<StockUnit[]>([]);
  const [locations, setLocations] = useState<StockLocation[]>([]);

  const [createOpen, setCreateOpen] = useState(false);
  const [draft, setDraft] = useState({ supplier_id: "", currency: "GHS", expected_delivery_date: "", notes: "", lines: [{ ...emptyLine }] });

  const [detail, setDetail] = useState<PurchaseOrderDetail | null>(null);
  const [busy, setBusy] = useState(false);
  const [actionError, setActionError] = useState("");
  const [cancelReason, setCancelReason] = useState("");

  const [receiveOpen, setReceiveOpen] = useState(false);
  const [receiveForm, setReceiveForm] = useState<{ stock_location_id: string; notes: string; lines: ReceiveLine[] }>({
    stock_location_id: "",
    notes: "",
    lines: [],
  });

  const visibleRows = useMemo(() => {
    const term = search.trim().toLowerCase();
    return rows.filter((row) => {
      if (statusFilter && row.status !== statusFilter) return false;
      if (supplierFilter && String(row.supplier_id) !== supplierFilter) return false;
      if (term && !(row.reference ?? "").toLowerCase().includes(term)) return false;
      return true;
    });
  }, [rows, statusFilter, supplierFilter, search]);

  useEffect(() => {
    Promise.all([
      api.get<Paged<SupplierRow>>("/admin/suppliers", { params: { per_page: 100, status: "active" } }),
      api.get<{ data: StockItemSelection[] }>("/admin/inventory/catalogue/items-for-selection"),
      api.get<{ data: StockUnit[] }>("/admin/inventory/catalogue/units"),
      api.get<{ data: StockLocation[] }>("/admin/inventory/catalogue/locations"),
    ])
      .then(([supplierResponse, itemResponse, unitResponse, locationResponse]) => {
        setSuppliers(supplierResponse.data.data);
        setItems(itemResponse.data.data);
        setUnits(unitResponse.data.data);
        setLocations(locationResponse.data.data.filter((location) => location.is_active));
      })
      .catch(() => undefined);
  }, []);

  const trackedItemIds = useMemo(() => new Set(items.filter((item) => item.tracks_batches).map((item) => item.id)), [items]);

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
      const response = await api.post<{ data: PurchaseOrderRow }>("/admin/purchase-orders", {
        supplier_id: Number(draft.supplier_id),
        currency: draft.currency || null,
        expected_delivery_date: draft.expected_delivery_date || null,
        notes: draft.notes.trim() || null,
        lines: draft.lines.map((line) => ({
          stock_item_id: Number(line.stock_item_id),
          quantity: line.quantity,
          unit_id: Number(line.unit_id),
          unit_price: line.unit_price,
          notes: line.notes.trim() || null,
        })),
      });
      success("Purchase order created as a draft.");
      setCreateOpen(false);
      setDraft({ supplier_id: "", currency: "GHS", expected_delivery_date: "", notes: "", lines: [{ ...emptyLine }] });
      // The response carries the new order, so it joins the cached set in place
      // and the register is never re-read.
      const created = response.data.data;
      if (created?.id) {
        add(created);
        try {
          const detailResponse = await api.get<{ data: PurchaseOrderDetail }>(`/admin/purchase-orders/${created.id}`);
          merge(created.id, rowFromDetail(detailResponse.data.data));
        } catch {
          // The new row is already listed; it keeps the totals the create answered with.
        }
      } else {
        await refresh();
      }
    } catch (requestError) {
      setActionError(apiMessage(requestError, "The purchase order could not be created."));
    } finally {
      setBusy(false);
    }
  };

  const openDetail = async (id: number): Promise<PurchaseOrderDetail | null> => {
    setActionError("");
    setCancelReason("");
    try {
      const response = await api.get<{ data: PurchaseOrderDetail }>(`/admin/purchase-orders/${id}`);
      setDetail(response.data.data);
      return response.data.data;
    } catch (requestError) {
      toastError(apiMessage(requestError, "The purchase order could not be opened."));
      return null;
    }
  };

  const act = async (action: "submit" | "approve" | "cancel") => {
    if (!detail) return;
    setBusy(true);
    setActionError("");
    try {
      const response = await api.post<{ message: string; data: PurchaseOrderRow }>(
        `/admin/purchase-orders/${detail.id}/${action}`,
        action === "cancel" ? { reason: cancelReason } : {},
      );
      success(response.data.message);
      // The detail read carries the line quantities the row shows, so the
      // cached row is patched in place; the action's own row is the fallback.
      const reopened = await openDetail(detail.id);
      const updated = response.data.data;
      if (reopened) merge(reopened.id, rowFromDetail(reopened));
      else if (updated?.id) merge(updated.id, updated);
    } catch (requestError) {
      setActionError(apiMessage(requestError, "The purchase order action failed."));
    } finally {
      setBusy(false);
    }
  };

  const openReceive = () => {
    if (!detail) return;
    setActionError("");
    setReceiveForm({
      stock_location_id: "",
      notes: "",
      lines: detail.lines
        .filter((line) => Number(line.remaining_quantity ?? 0) > 0)
        .map((line) => ({
          purchase_order_line_id: line.id ?? 0,
          item: line.item ?? "—",
          unit: line.unit ?? null,
          remaining: line.remaining_quantity ?? line.quantity,
          tracks_batches: trackedItemIds.has(line.stock_item_id),
          delivered_quantity: line.remaining_quantity ?? line.quantity,
          accepted_quantity: line.remaining_quantity ?? line.quantity,
          rejected_quantity: "",
          damaged_quantity: "",
          batch_reference: "",
          expiry_date: "",
          rejection_reason: "",
        })),
    });
    setReceiveOpen(true);
  };

  const updateReceiveLine = (index: number, patch: Partial<ReceiveLine>) => {
    setReceiveForm((previous) => ({
      ...previous,
      lines: previous.lines.map((line, lineIndex) => (lineIndex === index ? { ...line, ...patch } : line)),
    }));
  };

  const submitReceipt = async () => {
    if (!detail) return;
    setBusy(true);
    setActionError("");
    try {
      const response = await api.post<{ message: string }>("/admin/goods-receipts", {
        purchase_order_id: detail.id,
        stock_location_id: Number(receiveForm.stock_location_id),
        notes: receiveForm.notes.trim() || null,
        lines: receiveForm.lines.map((line) => ({
          purchase_order_line_id: line.purchase_order_line_id,
          delivered_quantity: line.delivered_quantity || "0",
          accepted_quantity: line.accepted_quantity || "0",
          rejected_quantity: line.rejected_quantity || "0",
          damaged_quantity: line.damaged_quantity || "0",
          batch_reference: line.batch_reference.trim() || null,
          expiry_date: line.expiry_date || null,
          rejection_reason: line.rejection_reason.trim() || null,
        })),
      });
      success(response.data.message);
      setReceiveOpen(false);
      const reopened = await openDetail(detail.id);
      if (reopened) merge(reopened.id, rowFromDetail(reopened));
    } catch (requestError) {
      setActionError(apiMessage(requestError, "The goods receipt could not be recorded."));
    } finally {
      setBusy(false);
    }
  };

  // The cached register is paged and sorted in the browser.
  const columns: DataTableColumn<PurchaseOrderRow>[] = [
    {
      key: "reference",
      label: "Reference",
      cardTitle: true,
      sortValue: (row) => row.reference,
      sortType: "reference",
      render: (row) => <span className="font-mono text-xs">{row.reference}</span>,
    },
    {
      key: "supplier",
      label: "Supplier",
      sortValue: (row) => row.supplier,
      sortType: "text",
      render: (row) => <span className="font-semibold">{row.supplier ?? "—"}</span>,
    },
    {
      key: "status",
      label: "Status",
      sortValue: (row) => row.status,
      sortType: "status",
      render: (row) => <StatusPill label={row.status_label ?? humanize(row.status)} tone={statusTone(row.status)} />,
    },
    {
      key: "total",
      label: "Total",
      align: "right",
      sortValue: (row) => row.total_amount,
      sortType: "currency",
      render: (row) => <span className="tabular-nums">{formatMoney(row.total_amount, row.currency)}</span>,
    },
    {
      key: "received",
      label: "Received",
      align: "right",
      sortValue: (row) => row.received_quantity,
      sortType: "number",
      render: (row) => (
        <span className="tabular-nums text-xs">
          {formatQuantity(row.received_quantity)} / {formatQuantity(row.ordered_quantity)}
        </span>
      ),
    },
    {
      key: "expected",
      label: "Expected",
      hideBelow: "md",
      sortValue: (row) => row.expected_delivery_date,
      sortType: "date",
      render: (row) => <span className="text-xs">{formatDate(row.expected_delivery_date)}</span>,
    },
    {
      key: "actions",
      label: "Actions",
      cardActions: true,
      render: (row) => (
        <Tooltip label={`Open purchase order ${row.reference}`}>
          <button type="button" className={buttonSecondary} onClick={() => void openDetail(row.id)}>
            Open
          </button>
        </Tooltip>
      ),
    },
  ];

  return (
    <div>
      <PageHeader
        title="Purchase orders"
        subtitle="An approved order cannot be edited. Receiving records only the accepted quantity into stock."
        actions={
          <>
            <Tooltip label="Reload the purchase order register">
              <button type="button" className={buttonSecondary} onClick={() => void refresh()} disabled={loading}>
                <RefreshCw className={`h-4 w-4 ${loading ? "animate-spin" : ""}`} /> Refresh
              </button>
            </Tooltip>
            {canManage && (
              <button type="button" className={buttonPrimary} onClick={() => setCreateOpen(true)}>
                <Plus className="h-4 w-4" /> New order
              </button>
            )}
          </>
        }
      />

      <ErrorBanner message={error} />

      <Panel>
        <DataTable
          columns={columns}
          rows={visibleRows}
          rowKey={(row) => row.id}
          caption="Purchase orders"
          loading={loading}
          emptyLabel="No purchase order matches these filters."
          toolbar={
            <div className="grid w-full gap-2 sm:grid-cols-3">
              <input
                className={inputClass}
                placeholder="Search reference"
                value={search}
                onChange={(event) => setSearch(event.target.value)}
                aria-label="Search purchase orders by reference"
              />
              <select
                className={inputClass}
                value={statusFilter}
                onChange={(event) => setStatusFilter(event.target.value)}
                aria-label="Filter by purchase order status"
              >
                <option value="">All statuses</option>
                {PURCHASE_ORDER_STATUSES.map((status) => (
                  <option key={status} value={status}>
                    {humanize(status)}
                  </option>
                ))}
              </select>
              <select
                className={inputClass}
                value={supplierFilter}
                onChange={(event) => setSupplierFilter(event.target.value)}
                aria-label="Filter by supplier"
              >
                <option value="">All suppliers</option>
                {suppliers.map((supplier) => (
                  <option key={supplier.id} value={supplier.id}>
                    {supplier.name}
                  </option>
                ))}
              </select>
            </div>
          }
        />
      </Panel>

      {createOpen && (
        <Modal
          title="New purchase order"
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
            <Field label="Supplier">
              <select className={inputClass} value={draft.supplier_id} onChange={(event) => setDraft({ ...draft, supplier_id: event.target.value })}>
                <option value="">Select supplier</option>
                {suppliers.map((supplier) => (
                  <option key={supplier.id} value={supplier.id}>
                    {supplier.name}
                  </option>
                ))}
              </select>
            </Field>
            <Field label="Currency">
              <input className={inputClass} value={draft.currency} onChange={(event) => setDraft({ ...draft, currency: event.target.value.toUpperCase() })} maxLength={3} />
            </Field>
            <Field label="Expected delivery">
              <input type="date" className={inputClass} value={draft.expected_delivery_date} onChange={(event) => setDraft({ ...draft, expected_delivery_date: event.target.value })} />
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
              <div key={index} className="grid gap-2 rounded-xl border border-[var(--color-border)] p-3 sm:grid-cols-2 lg:grid-cols-7">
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
                <Field label="Unit price">
                  <input type="number" min="0" step="0.01" className={inputClass} value={line.unit_price} onChange={(event) => updateLine(index, { unit_price: event.target.value })} />
                </Field>
                <Field label="Notes">
                  <input className={inputClass} value={line.notes} onChange={(event) => updateLine(index, { notes: event.target.value })} />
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

      {detail && !receiveOpen && (
        <Modal
          title={`Purchase order ${detail.reference}`}
          wide
          onClose={() => setDetail(null)}
          footer={
            <>
              <button type="button" className={buttonSecondary} onClick={() => setDetail(null)}>
                Close
              </button>
              {detail.status === "draft" && canManage && (
                <button type="button" className={buttonPrimary} disabled={busy} onClick={() => void act("submit")}>
                  Submit for approval
                </button>
              )}
              {detail.status === "submitted" && canApprove && (
                <button type="button" className={buttonPrimary} disabled={busy} onClick={() => void act("approve")}>
                  Approve order
                </button>
              )}
              {detail.can_receive && canReceive && (
                <button type="button" className={buttonPrimary} onClick={openReceive}>
                  <PackageCheck className="h-4 w-4" /> Receive goods
                </button>
              )}
              {canManage && detail.status !== "cancelled" && detail.status !== "fully_received" && (
                <button type="button" className={buttonDanger} disabled={busy || cancelReason.trim().length < 3} onClick={() => void act("cancel")}>
                  Cancel order
                </button>
              )}
            </>
          }
        >
          <ErrorBanner message={actionError} />
          <div className="mb-4 grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
            <div>
              <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Status</p>
              <StatusPill label={detail.status_label ?? humanize(detail.status)} tone={statusTone(detail.status)} />
            </div>
            <div>
              <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Supplier</p>
              <p className="text-xs">{detail.supplier ?? "—"}</p>
            </div>
            <div>
              <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Total</p>
              <p className="font-semibold">{formatMoney(detail.total_amount, detail.currency)}</p>
            </div>
            <div>
              <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Expected</p>
              <p className="text-xs">{formatDate(detail.expected_delivery_date)}</p>
            </div>
          </div>

          <TableShell>
            <thead>
              <tr>
                <Th>Item</Th>
                <Th className="text-right">Ordered</Th>
                <Th className="text-right">Received</Th>
                <Th className="text-right">Remaining</Th>
                <Th className="text-right">Unit price</Th>
                <Th className="text-right">Line total</Th>
              </tr>
            </thead>
            <tbody className="divide-y divide-[var(--color-border)]">
              {detail.lines.map((line) => (
                <tr key={line.id}>
                  <Td>
                    <span className="font-semibold">{line.item ?? "—"}</span>
                    <span className="block text-xs text-[var(--color-text-secondary)]">{line.sku}</span>
                  </Td>
                  <Td className="text-right">{formatQuantity(line.quantity, line.unit)}</Td>
                  <Td className="text-right">{formatQuantity(line.received_quantity, line.unit)}</Td>
                  <Td className="text-right font-semibold">{formatQuantity(line.remaining_quantity, line.unit)}</Td>
                  <Td className="text-right">{formatMoney(line.unit_price, detail.currency)}</Td>
                  <Td className="text-right">{formatMoney(line.line_total, detail.currency)}</Td>
                </tr>
              ))}
            </tbody>
          </TableShell>

          {canManage && detail.status !== "cancelled" && detail.status !== "fully_received" && (
            <div className="mt-4">
              <Field label="Cancellation reason" hint="Required to cancel an order.">
                <input className={inputClass} value={cancelReason} onChange={(event) => setCancelReason(event.target.value)} />
              </Field>
            </div>
          )}

          {detail.receipts.length > 0 && (
            <div className="mt-4">
              <h3 className="mb-2 text-sm font-bold text-[var(--color-text)]">Goods receipts</h3>
              <ul className="space-y-2 text-xs text-[var(--color-text-secondary)]">
                {detail.receipts.map((receipt) => (
                  <li key={receipt.id} className="rounded-xl border border-[var(--color-border)] px-3 py-2">
                    <span className="font-mono">{receipt.reference}</span> · {formatDateTime(receipt.received_at)} · {receipt.received_by ?? "—"}
                    <span className="block">
                      {receipt.lines
                        .map((line) => `${line.item ?? line.sku}: ${line.accepted_quantity} accepted / ${line.delivered_quantity} delivered`)
                        .join(" · ")}
                    </span>
                  </li>
                ))}
              </ul>
            </div>
          )}

          {detail.invoices.length > 0 && (
            <div className="mt-4">
              <h3 className="mb-2 text-sm font-bold text-[var(--color-text)]">Recorded supplier invoices</h3>
              <ul className="space-y-1 text-xs text-[var(--color-text-secondary)]">
                {detail.invoices.map((invoice) => (
                  <li key={invoice.reference}>
                    {invoice.invoice_number} · {formatMoney(invoice.amount, invoice.currency)} · {formatDate(invoice.invoice_date)}
                  </li>
                ))}
              </ul>
            </div>
          )}
          {detail.cancellation_reason && <p className="mt-3 text-xs text-[var(--color-danger)]">Cancelled: {detail.cancellation_reason}</p>}
          {detail.notes && <p className="mt-3 text-xs text-[var(--color-text-secondary)]">Notes: {detail.notes}</p>}
        </Modal>
      )}

      {detail && receiveOpen && (
        <Modal
          title={`Receive goods · ${detail.reference}`}
          wide
          onClose={() => setReceiveOpen(false)}
          footer={
            <>
              <button type="button" className={buttonSecondary} onClick={() => setReceiveOpen(false)}>
                Back
              </button>
              <button type="button" className={buttonPrimary} disabled={busy || !receiveForm.stock_location_id} onClick={() => void submitReceipt()}>
                {busy && <Loader2 className="h-4 w-4 animate-spin" />} Record receipt
              </button>
            </>
          }
        >
          <ErrorBanner message={actionError} />
          <div className="grid gap-3 sm:grid-cols-2">
            <Field label="Receiving location">
              <select
                className={inputClass}
                value={receiveForm.stock_location_id}
                onChange={(event) => setReceiveForm({ ...receiveForm, stock_location_id: event.target.value })}
              >
                <option value="">Select a location</option>
                {locations.map((location) => (
                  <option key={location.id} value={location.id}>
                    {location.name}
                  </option>
                ))}
              </select>
            </Field>
            <Field label="Notes">
              <input className={inputClass} value={receiveForm.notes} onChange={(event) => setReceiveForm({ ...receiveForm, notes: event.target.value })} />
            </Field>
          </div>

          <div className="mt-4 space-y-3">
            {receiveForm.lines.map((line, index) => (
              <div key={line.purchase_order_line_id} className="rounded-xl border border-[var(--color-border)] p-3">
                <p className="mb-2 text-sm font-semibold text-[var(--color-text)]">
                  {line.item} <span className="text-xs font-normal text-[var(--color-text-secondary)]">· remaining {formatQuantity(line.remaining, line.unit)}</span>
                </p>
                <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                  <Field label="Delivered">
                    <input type="number" min="0" step="0.001" className={inputClass} value={line.delivered_quantity} onChange={(event) => updateReceiveLine(index, { delivered_quantity: event.target.value })} />
                  </Field>
                  <Field label="Accepted">
                    <input type="number" min="0" step="0.001" className={inputClass} value={line.accepted_quantity} onChange={(event) => updateReceiveLine(index, { accepted_quantity: event.target.value })} />
                  </Field>
                  <Field label="Rejected">
                    <input type="number" min="0" step="0.001" className={inputClass} value={line.rejected_quantity} onChange={(event) => updateReceiveLine(index, { rejected_quantity: event.target.value })} />
                  </Field>
                  <Field label="Damaged">
                    <input type="number" min="0" step="0.001" className={inputClass} value={line.damaged_quantity} onChange={(event) => updateReceiveLine(index, { damaged_quantity: event.target.value })} />
                  </Field>
                  {line.tracks_batches && (
                    <>
                      <Field label="Batch reference">
                        <input className={inputClass} value={line.batch_reference} onChange={(event) => updateReceiveLine(index, { batch_reference: event.target.value })} />
                      </Field>
                      <Field label="Expiry date">
                        <input type="date" className={inputClass} value={line.expiry_date} onChange={(event) => updateReceiveLine(index, { expiry_date: event.target.value })} />
                      </Field>
                    </>
                  )}
                  <div className="sm:col-span-2">
                    <Field label="Rejection reason">
                      <input className={inputClass} value={line.rejection_reason} onChange={(event) => updateReceiveLine(index, { rejection_reason: event.target.value })} />
                    </Field>
                  </div>
                </div>
              </div>
            ))}
          </div>
          <p className="mt-3 text-xs text-[var(--color-text-secondary)]">
            Only the accepted quantity enters stock. Rejected and damaged quantities stay on the receipt record.
          </p>
        </Modal>
      )}
    </div>
  );
}
