import { useCallback, useEffect, useState } from "react";
import { ClipboardCheck, Loader2, Plus, RefreshCw } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useToast } from "@/components/ui/useToast";
import DataTable, { type DataTableColumn, type DataTableServer } from "@/components/ui/DataTable";
import { DEFAULT_PAGE_SIZE, serverSortParams, type PageSizeOption, type SortState } from "@/lib/tableModel";
import Tooltip from "@/components/ui/Tooltip";
import {
  STOCK_COUNT_STATUSES,
  apiMessage,
  formatDateTime,
  formatQuantity,
  humanize,
  statusTone,
  type Paged,
  type PageMeta,
  type StockCountDetail,
  type StockCountRow,
  type StockItemSelection,
  type StockLocation,
} from "@/lib/inventory";
import {
  ErrorBanner,
  Field,
  LoadingState,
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

export default function AdminStockCountsPage() {
  const { user } = useAuth();
  const { success, error: toastError } = useToast();
  const permissions = user?.permissions ?? [];
  const canManage = hasAnyPermission(permissions, ["inventory.manage_stock_counts"], user?.roles);
  const canApprove = hasAnyPermission(permissions, ["inventory.approve_stock_counts"], user?.roles);

  const [rows, setRows] = useState<StockCountRow[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState<PageSizeOption>(DEFAULT_PAGE_SIZE);
  const [sort, setSort] = useState<SortState>(null);
  const [statusFilter, setStatusFilter] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const [locations, setLocations] = useState<StockLocation[]>([]);
  const [items, setItems] = useState<StockItemSelection[]>([]);

  const [createOpen, setCreateOpen] = useState(false);
  const [createForm, setCreateForm] = useState<{ stock_location_id: string; scope_notes: string; item_ids: number[] }>({
    stock_location_id: "",
    scope_notes: "",
    item_ids: [],
  });

  const [detail, setDetail] = useState<StockCountDetail | null>(null);
  const [detailLoading, setDetailLoading] = useState(false);
  const [counts, setCounts] = useState<Record<number, string>>({});
  const [reviewNotes, setReviewNotes] = useState("");
  const [busy, setBusy] = useState(false);
  const [actionError, setActionError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get<Paged<StockCountRow>>("/admin/inventory/stock-counts", {
        params: { page, per_page: pageSize, ...serverSortParams(sort), ...(statusFilter ? { status: statusFilter } : {}) },
      });
      setRows(response.data.data);
      setMeta(response.data.meta);
    } catch (requestError) {
      setError(apiMessage(requestError, "Stock counts could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [page, pageSize, sort, statusFilter]);

  const loadReference = useCallback(async () => {
    try {
      const [locationResponse, itemResponse] = await Promise.all([
        api.get<{ data: StockLocation[] }>("/admin/inventory/catalogue/locations"),
        api.get<{ data: StockItemSelection[] }>("/admin/inventory/catalogue/items-for-selection"),
      ]);
      setLocations(locationResponse.data.data.filter((location) => location.is_active));
      setItems(itemResponse.data.data);
    } catch {
      // Reference data is only needed by the create dialog.
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    void loadReference();
  }, [loadReference]);

  const openDetail = async (id: number) => {
    setDetailLoading(true);
    setActionError("");
    setReviewNotes("");
    try {
      const response = await api.get<{ data: StockCountDetail }>(`/admin/inventory/stock-counts/${id}`);
      setDetail(response.data.data);
      const initial: Record<number, string> = {};
      response.data.data.lines.forEach((line) => {
        initial[line.id] = line.physical_quantity ?? "";
      });
      setCounts(initial);
    } catch (requestError) {
      toastError(apiMessage(requestError, "The stock count could not be opened."));
    } finally {
      setDetailLoading(false);
    }
  };

  const refreshDetail = async () => {
    if (detail) await openDetail(detail.id);
  };

  const createCount = async () => {
    setBusy(true);
    setActionError("");
    try {
      await api.post("/admin/inventory/stock-counts", {
        stock_location_id: Number(createForm.stock_location_id),
        scope_notes: createForm.scope_notes.trim() || null,
        ...(createForm.item_ids.length > 0 ? { item_ids: createForm.item_ids } : {}),
      });
      success("Stock count created. The system quantity was snapshotted.");
      setCreateOpen(false);
      setCreateForm({ stock_location_id: "", scope_notes: "", item_ids: [] });
      await load();
    } catch (requestError) {
      setActionError(apiMessage(requestError, "The stock count could not be created."));
    } finally {
      setBusy(false);
    }
  };

  const record = async () => {
    if (!detail) return;
    setBusy(true);
    setActionError("");
    try {
      const lines = detail.lines
        .filter((line) => counts[line.id] !== undefined && counts[line.id] !== "")
        .map((line) => ({ line_id: line.id, physical_quantity: counts[line.id] }));
      await api.post(`/admin/inventory/stock-counts/${detail.id}/record`, { lines });
      success("Physical quantities recorded.");
      await refreshDetail();
      await load();
    } catch (requestError) {
      setActionError(apiMessage(requestError, "The physical quantities could not be recorded."));
    } finally {
      setBusy(false);
    }
  };

  const act = async (action: "submit" | "approve" | "reject") => {
    if (!detail) return;
    setBusy(true);
    setActionError("");
    try {
      const response = await api.post<{ message: string }>(`/admin/inventory/stock-counts/${detail.id}/${action}`, {
        ...(action === "reject" ? { review_notes: reviewNotes } : action === "approve" ? { review_notes: reviewNotes || null } : {}),
      });
      success(response.data.message);
      await refreshDetail();
      await load();
    } catch (requestError) {
      setActionError(apiMessage(requestError, "The stock count action failed."));
    } finally {
      setBusy(false);
    }
  };

  const editable = detail?.status === "counting" && canManage;
  const canSubmit = detail?.status === "counting" && canManage;
  const canReview = detail?.status === "submitted" && canApprove;

  // Only plain columns offer a sort; the backend whitelists the same keys.
  const columns: DataTableColumn<StockCountRow>[] = [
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
      key: "location",
      label: "Location",
      cellClassName: "font-semibold",
      render: (row) => row.location ?? "—",
    },
    {
      key: "status",
      label: "Status",
      sortValue: (row) => row.status,
      sortType: "status",
      render: (row) => <StatusPill label={humanize(row.status)} tone={statusTone(row.status)} />,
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
      key: "counter",
      label: "Counter",
      hideBelow: "md",
      render: (row) => row.counter ?? "—",
    },
    {
      key: "reviewer",
      label: "Reviewer",
      hideBelow: "lg",
      render: (row) => row.reviewer ?? "—",
    },
    {
      key: "snapshot_at",
      label: "Snapshot",
      cellClassName: "text-xs",
      sortValue: (row) => row.snapshot_at,
      sortType: "date",
      render: (row) => formatDateTime(row.snapshot_at),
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
        title="Stock counts"
        subtitle="Snapshot, count, submit and independently approve. Reconciliation posts its own movements."
        actions={
          <>
            <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading}>
              <RefreshCw className={`h-4 w-4 ${loading ? "animate-spin" : ""}`} /> Refresh
            </button>
            {canManage && (
              <button type="button" className={buttonPrimary} onClick={() => setCreateOpen(true)}>
                <Plus className="h-4 w-4" /> New count
              </button>
            )}
          </>
        }
      />

      <ErrorBanner message={error} />

      <Panel>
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
            {STOCK_COUNT_STATUSES.map((status) => (
              <option key={status} value={status}>
                {humanize(status)}
              </option>
            ))}
          </select>
        </div>

        <DataTable
          columns={columns}
          rows={rows}
          rowKey={(row) => row.id}
          caption="Stock counts"
          density="compact"
          loading={loading}
          server={server}
          emptyLabel="No stock count matches this filter."
        />
      </Panel>

      {createOpen && (
        <Modal
          title="New stock count"
          wide
          onClose={() => setCreateOpen(false)}
          footer={
            <>
              <button type="button" className={buttonSecondary} onClick={() => setCreateOpen(false)}>
                Cancel
              </button>
              <button type="button" className={buttonPrimary} disabled={busy || !createForm.stock_location_id} onClick={() => void createCount()}>
                {busy && <Loader2 className="h-4 w-4 animate-spin" />} Create count
              </button>
            </>
          }
        >
          <ErrorBanner message={actionError} />
          <div className="space-y-3">
            <Field label="Location">
              <select
                className={inputClass}
                value={createForm.stock_location_id}
                onChange={(event) => setCreateForm({ ...createForm, stock_location_id: event.target.value })}
              >
                <option value="">Select a location</option>
                {locations.map((location) => (
                  <option key={location.id} value={location.id}>
                    {location.name}
                  </option>
                ))}
              </select>
            </Field>
            <Field label="Scope notes">
              <input className={inputClass} value={createForm.scope_notes} onChange={(event) => setCreateForm({ ...createForm, scope_notes: event.target.value })} />
            </Field>
            <div>
              <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                Items (leave empty to count every item at the location)
              </span>
              <div className="max-h-56 space-y-1 overflow-y-auto rounded-xl border border-[var(--color-border)] p-2">
                {items.map((item) => (
                  <label key={item.id} className="flex items-center gap-2 rounded-lg px-2 py-1 text-sm hover:bg-[var(--color-surface-secondary)]">
                    <input
                      type="checkbox"
                      checked={createForm.item_ids.includes(item.id)}
                      onChange={(event) =>
                        setCreateForm({
                          ...createForm,
                          item_ids: event.target.checked
                            ? [...createForm.item_ids, item.id]
                            : createForm.item_ids.filter((id) => id !== item.id),
                        })
                      }
                    />
                    <span className="font-mono text-xs text-[var(--color-text-secondary)]">{item.sku}</span>
                    <span>{item.name}</span>
                  </label>
                ))}
              </div>
            </div>
            <p className="text-xs text-[var(--color-text-secondary)]">
              The system quantity is snapshotted at creation. Movements posted after the snapshot are reported at review time.
            </p>
          </div>
        </Modal>
      )}

      {(detail || detailLoading) && (
        <Modal
          title={detail ? `Stock count ${detail.reference}` : "Loading stock count…"}
          wide
          onClose={() => setDetail(null)}
          footer={
            detail ? (
              <>
                <button type="button" className={buttonSecondary} onClick={() => setDetail(null)}>
                  Close
                </button>
                {canSubmit && (
                  <button type="button" className={buttonPrimary} disabled={busy} onClick={() => void act("submit")}>
                    Submit for review
                  </button>
                )}
                {canReview && (
                  <>
                    <button type="button" className={buttonDanger} disabled={busy || reviewNotes.trim().length < 3} onClick={() => void act("reject")}>
                      Reject
                    </button>
                    <button type="button" className={buttonPrimary} disabled={busy} onClick={() => void act("approve")}>
                      Approve & reconcile
                    </button>
                  </>
                )}
              </>
            ) : undefined
          }
        >
          {detailLoading || !detail ? (
            <LoadingState />
          ) : (
            <>
              <ErrorBanner message={actionError} />
              <div className="mb-4 grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
                <div>
                  <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Location</p>
                  <p className="font-semibold">{detail.location ?? "—"}</p>
                </div>
                <div>
                  <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Status</p>
                  <StatusPill label={humanize(detail.status)} tone={statusTone(detail.status)} />
                </div>
                <div>
                  <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Snapshot</p>
                  <p className="text-xs">{formatDateTime(detail.snapshot_at)}</p>
                </div>
                <div>
                  <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Reviewer</p>
                  <p className="text-xs">{detail.reviewer ?? "—"}</p>
                </div>
              </div>

              {detail.scope_notes && <p className="mb-3 text-xs text-[var(--color-text-secondary)]">Scope: {detail.scope_notes}</p>}

              <TableShell>
                <thead>
                  <tr>
                    <Th>Item</Th>
                    <Th>Batch</Th>
                    <Th className="text-right">System</Th>
                    <Th className="text-right">Physical</Th>
                    <Th className="text-right">Variance</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {detail.lines.map((line) => (
                    <tr key={line.id}>
                      <Td>
                        <span className="font-semibold">{line.item ?? "—"}</span>
                        <span className="block text-xs text-[var(--color-text-secondary)]">{line.sku}</span>
                      </Td>
                      <Td className="text-xs">
                        {line.batch ?? "—"}
                        {line.expiry_date && <span className="block text-[var(--color-text-secondary)]">exp {line.expiry_date}</span>}
                      </Td>
                      <Td className="text-right">{formatQuantity(line.system_quantity, line.unit)}</Td>
                      <Td className="text-right">
                        {editable ? (
                          <input
                            type="number"
                            min="0"
                            step="0.001"
                            className={`${inputClass} w-24 text-right`}
                            value={counts[line.id] ?? ""}
                            onChange={(event) => setCounts({ ...counts, [line.id]: event.target.value })}
                          />
                        ) : (
                          formatQuantity(line.physical_quantity, line.unit)
                        )}
                      </Td>
                      <Td className={`text-right font-semibold ${line.variance && Number(line.variance) !== 0 ? "text-[var(--color-warning)]" : ""}`}>
                        {line.variance === null ? "—" : formatQuantity(line.variance, line.unit)}
                      </Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>

              {detail.intervening_movements.length > 0 && (
                <div className="mt-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-800 dark:border-amber-800 dark:bg-amber-900/20 dark:text-amber-200">
                  <p className="font-semibold">Movements were posted after the snapshot:</p>
                  <ul className="mt-1 list-disc pl-4">
                    {detail.intervening_movements.map((movement) => (
                      <li key={movement.reference}>
                        {movement.reference} · item #{movement.item_id} · {movement.movement_type} · {movement.quantity}
                      </li>
                    ))}
                  </ul>
                  <p className="mt-1">Review before approving so the reconciliation is deliberate.</p>
                </div>
              )}

              <div className="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end">
                {editable && (
                  <button type="button" className={buttonPrimary} disabled={busy} onClick={() => void record()}>
                    {busy && <Loader2 className="h-4 w-4 animate-spin" />} Save physical quantities
                  </button>
                )}
                {canReview && (
                  <div className="flex-1">
                    <Field label="Review notes" hint="Required when rejecting.">
                      <input className={inputClass} value={reviewNotes} onChange={(event) => setReviewNotes(event.target.value)} />
                    </Field>
                  </div>
                )}
              </div>
              {detail.review_notes && <p className="mt-3 text-xs text-[var(--color-text-secondary)]">Review notes: {detail.review_notes}</p>}
            </>
          )}
        </Modal>
      )}

      <Panel className="mt-4">
        <div className="flex items-start gap-3">
          <ClipboardCheck className="mt-0.5 h-4 w-4 text-[var(--color-text-secondary)]" />
          <p className="text-xs text-[var(--color-text-secondary)]">
            Counting and approving are separate permissions. A count cannot be approved by the person who submitted it, and approval
            posts reconciliation movements instead of editing existing ones.
          </p>
        </div>
      </Panel>
    </div>
  );
}
