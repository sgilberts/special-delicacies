import { useCallback, useEffect, useMemo, useState } from "react";
import { ArrowLeftRight, Loader2, RefreshCw } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useToast } from "@/components/ui/useToast";
import {
  MOVEMENT_TYPE_OPTIONS,
  apiMessage,
  directionSign,
  directionTone,
  formatDateTime,
  formatQuantity,
  humanize,
  type PageMeta,
  type StockBatchRow,
  type StockItemSelection,
  type StockLocation,
  type StockMovementRow,
  type StockUnit,
} from "@/lib/inventory";
import {
  EmptyState,
  ErrorBanner,
  Field,
  LoadingState,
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

type TabKey = "ledger" | "opening" | "issue" | "adjustment" | "wastage" | "transfers";

interface OperationFormState {
  stock_item_id: string;
  stock_location_id: string;
  stock_batch_id: string;
  batch_reference: string;
  expiry_date: string;
  quantity: string;
  unit_id: string;
  reason: string;
  source_reference: string;
  direction: "increase" | "decrease";
  classification: "wastage" | "spoilage";
  destination_location_id: string;
}

const emptyOperation: OperationFormState = {
  stock_item_id: "",
  stock_location_id: "",
  stock_batch_id: "",
  batch_reference: "",
  expiry_date: "",
  quantity: "",
  unit_id: "",
  reason: "",
  source_reference: "",
  direction: "decrease",
  classification: "wastage",
  destination_location_id: "",
};

export default function AdminStockOperationsPage() {
  const { user } = useAuth();
  const { success } = useToast();
  const permissions = user?.permissions ?? [];

  const [tab, setTab] = useState<TabKey>("ledger");
  const [items, setItems] = useState<StockItemSelection[]>([]);
  const [units, setUnits] = useState<StockUnit[]>([]);
  const [locations, setLocations] = useState<StockLocation[]>([]);
  const [form, setForm] = useState<OperationFormState>(emptyOperation);
  const [batches, setBatches] = useState<StockBatchRow[]>([]);
  const [submitting, setSubmitting] = useState(false);
  const [formError, setFormError] = useState("");
  const [lastResult, setLastResult] = useState("");

  const [movements, setMovements] = useState<StockMovementRow[]>([]);
  const [movementMeta, setMovementMeta] = useState<PageMeta | null>(null);
  const [movementPage, setMovementPage] = useState(1);
  const [filters, setFilters] = useState({ search: "", movement_type: "", location_id: "", from: "", to: "" });
  const [loadingMovements, setLoadingMovements] = useState(true);

  const [transfers, setTransfers] = useState<
    { reference: string; item: { sku: string; name: string } | null; from: string | null; to: string | null; quantity: string; unit: string | null; batch: string | null; actor: string | null; reason: string | null; transferred_at: string | null; atomic: boolean }[]
  >([]);
  const [transferMeta, setTransferMeta] = useState<PageMeta | null>(null);
  const [transferPage, setTransferPage] = useState(1);
  const [loadingTransfers, setLoadingTransfers] = useState(false);

  const [error, setError] = useState("");

  const loadReference = useCallback(async () => {
    try {
      const [itemResponse, unitResponse, locationResponse] = await Promise.all([
        api.get<{ data: StockItemSelection[] }>("/admin/inventory/catalogue/items-for-selection"),
        api.get<{ data: StockUnit[] }>("/admin/inventory/catalogue/units"),
        api.get<{ data: StockLocation[] }>("/admin/inventory/catalogue/locations"),
      ]);
      setItems(itemResponse.data.data);
      setUnits(unitResponse.data.data);
      setLocations(locationResponse.data.data.filter((location) => location.is_active));
    } catch (requestError) {
      setError(apiMessage(requestError, "The stock reference data could not be loaded."));
    }
  }, []);

  const loadMovements = useCallback(async () => {
    setLoadingMovements(true);
    try {
      const response = await api.get<{ data: StockMovementRow[]; meta: PageMeta }>("/admin/inventory/movements", {
        params: {
          page: movementPage,
          per_page: 25,
          ...(filters.search ? { search: filters.search } : {}),
          ...(filters.movement_type ? { movement_type: filters.movement_type } : {}),
          ...(filters.location_id ? { location_id: filters.location_id } : {}),
          ...(filters.from ? { from: filters.from } : {}),
          ...(filters.to ? { to: filters.to } : {}),
        },
      });
      setMovements(response.data.data);
      setMovementMeta(response.data.meta);
    } catch (requestError) {
      setError(apiMessage(requestError, "The stock ledger could not be loaded."));
    } finally {
      setLoadingMovements(false);
    }
  }, [movementPage, filters]);

  const loadTransfers = useCallback(async () => {
    setLoadingTransfers(true);
    try {
      const response = await api.get<{ data: typeof transfers; meta: PageMeta }>("/admin/inventory/transfers", {
        params: { page: transferPage, per_page: 25 },
      });
      setTransfers(response.data.data);
      setTransferMeta(response.data.meta);
    } catch (requestError) {
      setError(apiMessage(requestError, "Transfers could not be loaded."));
    } finally {
      setLoadingTransfers(false);
    }
  }, [transferPage]);

  useEffect(() => {
    void loadReference();
  }, [loadReference]);

  useEffect(() => {
    if (tab === "ledger") void loadMovements();
  }, [tab, loadMovements]);

  useEffect(() => {
    if (tab === "transfers") void loadTransfers();
  }, [tab, loadTransfers]);

  const selectedItem = useMemo(() => items.find((item) => String(item.id) === form.stock_item_id) ?? null, [items, form.stock_item_id]);

  useEffect(() => {
    if (!selectedItem) {
      setBatches([]);
      return;
    }
    const baseUnit = units.find((unit) => unit.code === selectedItem.base_unit);
    setForm((previous) => ({
      ...previous,
      unit_id: baseUnit ? String(baseUnit.id) : previous.unit_id,
      stock_batch_id: "",
      batch_reference: "",
    }));

    if (!selectedItem.tracks_batches || !form.stock_location_id) {
      setBatches([]);
      return;
    }

    let cancelled = false;
    api
      .get<{ data: StockBatchRow[] }>("/admin/inventory/batches", {
        params: { item_id: selectedItem.id, location_id: form.stock_location_id, per_page: 100 },
      })
      .then((response) => {
        if (!cancelled) setBatches(response.data.data);
      })
      .catch(() => {
        if (!cancelled) setBatches([]);
      });

    return () => {
      cancelled = true;
    };
    // The item and location are the only inputs that change the batch list.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [selectedItem?.id, form.stock_location_id, units]);

  const canPerform = (permission: string) => hasAnyPermission(permissions, [permission], user?.roles);

  const operationConfig: Record<Exclude<TabKey, "ledger" | "transfers">, { title: string; endpoint: string; permission: string; hint: string }> = {
    opening: {
      title: "Record opening balance",
      endpoint: "/admin/inventory/movements/opening-balance",
      permission: "inventory.record_opening_balances",
      hint: "The opening balance is posted once per item, location and batch.",
    },
    issue: {
      title: "Issue stock",
      endpoint: "/admin/inventory/movements/issue",
      permission: "inventory.issue_stock",
      hint: "Issuing stock reduces the ledger balance. Batch selection is always explicit.",
    },
    adjustment: {
      title: "Record adjustment",
      endpoint: "/admin/inventory/movements/adjustment",
      permission: "inventory.adjust_stock",
      hint: "An adjustment corrects a known discrepancy and keeps the original movements.",
    },
    wastage: {
      title: "Record wastage",
      endpoint: "/admin/inventory/movements/wastage",
      permission: "inventory.record_wastage",
      hint: "Wastage and spoilage are recorded as their own movement type.",
    },
  };

  const submitOperation = async (kind: Exclude<TabKey, "ledger" | "transfers">) => {
    setSubmitting(true);
    setFormError("");
    setLastResult("");
    try {
      const config = operationConfig[kind];
      const payload: Record<string, unknown> = {
        stock_item_id: Number(form.stock_item_id),
        stock_location_id: Number(form.stock_location_id),
        stock_batch_id: form.stock_batch_id ? Number(form.stock_batch_id) : null,
        quantity: form.quantity,
        unit_id: Number(form.unit_id),
        reason: form.reason.trim(),
        source_reference: form.source_reference.trim() || null,
      };
      if (kind === "opening") {
        if (form.batch_reference.trim()) payload.batch_reference = form.batch_reference.trim();
        if (form.expiry_date) payload.expiry_date = form.expiry_date;
      }
      if (kind === "adjustment") payload.direction = form.direction;
      if (kind === "wastage") payload.classification = form.classification;

      const response = await api.post<{ message: string; data: { reference: string; balance_after: string } }>(config.endpoint, payload);
      setLastResult(`${response.data.message} Reference ${response.data.data.reference}. Balance after: ${response.data.data.balance_after}.`);
      success(response.data.message);
      setForm({ ...emptyOperation, stock_item_id: form.stock_item_id, stock_location_id: form.stock_location_id });
      if (tab === "ledger") await loadMovements();
    } catch (requestError) {
      setFormError(apiMessage(requestError, "The stock movement could not be posted."));
    } finally {
      setSubmitting(false);
    }
  };

  const submitTransfer = async () => {
    setSubmitting(true);
    setFormError("");
    setLastResult("");
    try {
      const response = await api.post<{ message: string; data: { reference: string } }>("/admin/inventory/transfers", {
        stock_item_id: Number(form.stock_item_id),
        source_location_id: Number(form.stock_location_id),
        destination_location_id: Number(form.destination_location_id),
        stock_batch_id: form.stock_batch_id ? Number(form.stock_batch_id) : null,
        quantity: form.quantity,
        unit_id: Number(form.unit_id),
        reason: form.reason.trim() || null,
      });
      setLastResult(`${response.data.message} Reference ${response.data.data.reference}.`);
      success(response.data.message);
      setForm({ ...emptyOperation, stock_item_id: form.stock_item_id, stock_location_id: form.stock_location_id });
      await loadTransfers();
    } catch (requestError) {
      setFormError(apiMessage(requestError, "The transfer could not be completed."));
    } finally {
      setSubmitting(false);
    }
  };

  const renderOperationForm = (kind: Exclude<TabKey, "ledger" | "transfers">) => {
    const config = operationConfig[kind];
    if (!canPerform(config.permission)) {
      return <EmptyState message="Your account does not have permission to perform this stock operation." />;
    }
    return (
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label="Stock item">
          <select className={inputClass} value={form.stock_item_id} onChange={(event) => setForm({ ...form, stock_item_id: event.target.value })}>
            <option value="">Select an item</option>
            {items.map((item) => (
              <option key={item.id} value={item.id}>
                {item.sku} — {item.name}
              </option>
            ))}
          </select>
        </Field>
        <Field label="Location">
          <select className={inputClass} value={form.stock_location_id} onChange={(event) => setForm({ ...form, stock_location_id: event.target.value })}>
            <option value="">Select a location</option>
            {locations.map((location) => (
              <option key={location.id} value={location.id}>
                {location.name}
              </option>
            ))}
          </select>
        </Field>
        {selectedItem?.tracks_batches && (
          <Field label="Batch" hint={kind === "opening" ? "Select an existing batch or create one below." : "Select the batch explicitly."}>
            <select className={inputClass} value={form.stock_batch_id} onChange={(event) => setForm({ ...form, stock_batch_id: event.target.value })}>
              <option value="">No batch selected</option>
              {batches.map((batch) => (
                <option key={batch.id} value={batch.id}>
                  {batch.batch_reference} · {batch.remaining_quantity} left
                </option>
              ))}
            </select>
          </Field>
        )}
        {kind === "opening" && selectedItem?.tracks_batches && !form.stock_batch_id && (
          <>
            <Field label="New batch reference">
              <input className={inputClass} value={form.batch_reference} onChange={(event) => setForm({ ...form, batch_reference: event.target.value })} />
            </Field>
            <Field label="Expiry date">
              <input type="date" className={inputClass} value={form.expiry_date} onChange={(event) => setForm({ ...form, expiry_date: event.target.value })} />
            </Field>
          </>
        )}
        <Field label={`Quantity (${selectedItem?.base_unit ?? "unit"})`}>
          <input type="number" min="0" step="0.001" className={inputClass} value={form.quantity} onChange={(event) => setForm({ ...form, quantity: event.target.value })} />
        </Field>
        <Field label="Unit">
          <select className={inputClass} value={form.unit_id} onChange={(event) => setForm({ ...form, unit_id: event.target.value })}>
            <option value="">Select a unit</option>
            {units.map((unit) => (
              <option key={unit.id} value={unit.id}>
                {unit.code} — {unit.name}
              </option>
            ))}
          </select>
        </Field>
        {kind === "adjustment" && (
          <Field label="Direction">
            <select
              className={inputClass}
              value={form.direction}
              onChange={(event) => setForm({ ...form, direction: event.target.value as "increase" | "decrease" })}
            >
              <option value="increase">Increase</option>
              <option value="decrease">Decrease</option>
            </select>
          </Field>
        )}
        {kind === "wastage" && (
          <Field label="Classification">
            <select
              className={inputClass}
              value={form.classification}
              onChange={(event) => setForm({ ...form, classification: event.target.value as "wastage" | "spoilage" })}
            >
              <option value="wastage">Wastage</option>
              <option value="spoilage">Spoilage</option>
            </select>
          </Field>
        )}
        <Field label="Source reference">
          <input className={inputClass} value={form.source_reference} onChange={(event) => setForm({ ...form, source_reference: event.target.value })} />
        </Field>
        <div className="sm:col-span-2">
          <Field label="Reason">
            <textarea className={inputClass} rows={2} value={form.reason} onChange={(event) => setForm({ ...form, reason: event.target.value })} />
          </Field>
        </div>
        <div className="sm:col-span-2">
          <button type="button" className={buttonPrimary} disabled={submitting} onClick={() => void submitOperation(kind)}>
            {submitting && <Loader2 className="h-4 w-4 animate-spin" />} {config.title}
          </button>
        </div>
      </div>
    );
  };

  return (
    <div>
      <PageHeader
        title="Stock operations"
        subtitle="Every stock change posts an immutable movement to the ledger."
        actions={
          <button
            type="button"
            className={buttonSecondary}
            onClick={() => (tab === "ledger" ? void loadMovements() : void loadTransfers())}
          >
            <RefreshCw className="h-4 w-4" /> Refresh
          </button>
        }
      />

      <Tabs
        tabs={[
          { key: "ledger", label: "Ledger" },
          { key: "opening", label: "Opening balance" },
          { key: "issue", label: "Issue" },
          { key: "adjustment", label: "Adjustment" },
          { key: "wastage", label: "Wastage" },
          { key: "transfers", label: "Transfers" },
        ]}
        active={tab}
        onChange={(next) => {
          setTab(next);
          setFormError("");
          setLastResult("");
        }}
      />

      <ErrorBanner message={error} />

      {tab === "ledger" && (
        <Panel>
          <div className="mb-4 grid gap-2 sm:grid-cols-2 lg:grid-cols-5">
            <input
              className={inputClass}
              placeholder="Search item or reference"
              value={filters.search}
              onChange={(event) => {
                setMovementPage(1);
                setFilters({ ...filters, search: event.target.value });
              }}
            />
            <select
              className={inputClass}
              value={filters.movement_type}
              onChange={(event) => {
                setMovementPage(1);
                setFilters({ ...filters, movement_type: event.target.value });
              }}
            >
              {MOVEMENT_TYPE_OPTIONS.map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </select>
            <select
              className={inputClass}
              value={filters.location_id}
              onChange={(event) => {
                setMovementPage(1);
                setFilters({ ...filters, location_id: event.target.value });
              }}
            >
              <option value="">All locations</option>
              {locations.map((location) => (
                <option key={location.id} value={location.id}>
                  {location.name}
                </option>
              ))}
            </select>
            <input type="date" className={inputClass} value={filters.from} onChange={(event) => setFilters({ ...filters, from: event.target.value })} />
            <input type="date" className={inputClass} value={filters.to} onChange={(event) => setFilters({ ...filters, to: event.target.value })} />
          </div>

          {loadingMovements ? (
            <LoadingState />
          ) : movements.length === 0 ? (
            <EmptyState message="No stock movement matches these filters." />
          ) : (
            <>
              <TableShell>
                <thead>
                  <tr>
                    <Th>When</Th>
                    <Th>Reference</Th>
                    <Th>Item</Th>
                    <Th>Type</Th>
                    <Th>Location</Th>
                    <Th className="text-right">Quantity</Th>
                    <Th>Batch</Th>
                    <Th>By</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {movements.map((movement) => (
                    <tr key={movement.id}>
                      <Td className="whitespace-nowrap text-xs">{formatDateTime(movement.occurred_at)}</Td>
                      <Td className="font-mono text-xs">{movement.reference}</Td>
                      <Td>
                        <span className="font-semibold">{movement.item?.name ?? "—"}</span>
                        <span className="block text-xs text-[var(--color-text-secondary)]">{movement.item?.sku}</span>
                      </Td>
                      <Td>
                        <StatusPill label={movement.movement_label} tone={directionTone(movement.direction)} />
                      </Td>
                      <Td>{movement.location ?? "—"}</Td>
                      <Td className="text-right font-semibold">
                        {directionSign(movement.direction)}
                        {formatQuantity(movement.quantity, movement.unit)}
                      </Td>
                      <Td>{movement.batch ?? "—"}</Td>
                      <Td className="text-xs">{movement.actor ?? "—"}</Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
              <Pager meta={movementMeta} onPage={setMovementPage} />
            </>
          )}
        </Panel>
      )}

      {tab !== "ledger" && tab !== "transfers" && (
        <Panel>
          <h2 className="mb-1 text-sm font-bold text-[var(--color-text)]">{operationConfig[tab].title}</h2>
          <p className="mb-4 text-xs text-[var(--color-text-secondary)]">{operationConfig[tab].hint}</p>
          <ErrorBanner message={formError} />
          {lastResult && (
            <div className="mb-4 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-800 dark:bg-emerald-900/20 dark:text-emerald-200">
              {lastResult}
            </div>
          )}
          {renderOperationForm(tab)}
        </Panel>
      )}

      {tab === "transfers" && (
        <div className="space-y-4">
          <Panel>
            <div className="mb-1 flex items-center gap-2">
              <ArrowLeftRight className="h-4 w-4 text-[var(--color-text-secondary)]" />
              <h2 className="text-sm font-bold text-[var(--color-text)]">Transfer stock</h2>
            </div>
            <p className="mb-4 text-xs text-[var(--color-text-secondary)]">
              Both movements share one reference and commit together. A transfer never leaves a partial result.
            </p>
            <ErrorBanner message={formError} />
            {lastResult && (
              <div className="mb-4 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-800 dark:bg-emerald-900/20 dark:text-emerald-200">
                {lastResult}
              </div>
            )}
            {!canPerform("inventory.transfer_stock") ? (
              <EmptyState message="Your account does not have permission to transfer stock." />
            ) : (
              <div className="grid gap-3 sm:grid-cols-2">
                <Field label="Stock item">
                  <select className={inputClass} value={form.stock_item_id} onChange={(event) => setForm({ ...form, stock_item_id: event.target.value })}>
                    <option value="">Select an item</option>
                    {items.map((item) => (
                      <option key={item.id} value={item.id}>
                        {item.sku} — {item.name}
                      </option>
                    ))}
                  </select>
                </Field>
                <Field label="Source location">
                  <select className={inputClass} value={form.stock_location_id} onChange={(event) => setForm({ ...form, stock_location_id: event.target.value })}>
                    <option value="">Select a location</option>
                    {locations.map((location) => (
                      <option key={location.id} value={location.id}>
                        {location.name}
                      </option>
                    ))}
                  </select>
                </Field>
                <Field label="Destination location">
                  <select
                    className={inputClass}
                    value={form.destination_location_id}
                    onChange={(event) => setForm({ ...form, destination_location_id: event.target.value })}
                  >
                    <option value="">Select a location</option>
                    {locations
                      .filter((location) => String(location.id) !== form.stock_location_id)
                      .map((location) => (
                        <option key={location.id} value={location.id}>
                          {location.name}
                        </option>
                      ))}
                  </select>
                </Field>
                {selectedItem?.tracks_batches && (
                  <Field label="Batch">
                    <select className={inputClass} value={form.stock_batch_id} onChange={(event) => setForm({ ...form, stock_batch_id: event.target.value })}>
                      <option value="">No batch selected</option>
                      {batches.map((batch) => (
                        <option key={batch.id} value={batch.id}>
                          {batch.batch_reference} · {batch.remaining_quantity} left
                        </option>
                      ))}
                    </select>
                  </Field>
                )}
                <Field label={`Quantity (${selectedItem?.base_unit ?? "unit"})`}>
                  <input type="number" min="0" step="0.001" className={inputClass} value={form.quantity} onChange={(event) => setForm({ ...form, quantity: event.target.value })} />
                </Field>
                <Field label="Unit">
                  <select className={inputClass} value={form.unit_id} onChange={(event) => setForm({ ...form, unit_id: event.target.value })}>
                    <option value="">Select a unit</option>
                    {units.map((unit) => (
                      <option key={unit.id} value={unit.id}>
                        {unit.code} — {unit.name}
                      </option>
                    ))}
                  </select>
                </Field>
                <div className="sm:col-span-2">
                  <Field label="Reason">
                    <textarea className={inputClass} rows={2} value={form.reason} onChange={(event) => setForm({ ...form, reason: event.target.value })} />
                  </Field>
                </div>
                <div className="sm:col-span-2">
                  <button type="button" className={buttonPrimary} disabled={submitting} onClick={() => void submitTransfer()}>
                    {submitting && <Loader2 className="h-4 w-4 animate-spin" />} Transfer stock
                  </button>
                </div>
              </div>
            )}
          </Panel>

          <Panel>
            <h2 className="mb-3 text-sm font-bold text-[var(--color-text)]">Recent transfers</h2>
            {loadingTransfers ? (
              <LoadingState />
            ) : transfers.length === 0 ? (
              <EmptyState message="No stock transfer has been recorded." />
            ) : (
              <>
                <TableShell>
                  <thead>
                    <tr>
                      <Th>When</Th>
                      <Th>Reference</Th>
                      <Th>Item</Th>
                      <Th>From</Th>
                      <Th>To</Th>
                      <Th className="text-right">Quantity</Th>
                      <Th>Atomic</Th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-[var(--color-border)]">
                    {transfers.map((transfer) => (
                      <tr key={transfer.reference}>
                        <Td className="whitespace-nowrap text-xs">{formatDateTime(transfer.transferred_at)}</Td>
                        <Td className="font-mono text-xs">{transfer.reference}</Td>
                        <Td>{transfer.item?.name ?? "—"}</Td>
                        <Td>{transfer.from ?? "—"}</Td>
                        <Td>{transfer.to ?? "—"}</Td>
                        <Td className="text-right">{formatQuantity(transfer.quantity, transfer.unit)}</Td>
                        <Td>
                          <StatusPill label={transfer.atomic ? "Both posted" : "Incomplete"} tone={transfer.atomic ? "success" : "danger"} />
                        </Td>
                      </tr>
                    ))}
                  </tbody>
                </TableShell>
                <Pager meta={transferMeta} onPage={setTransferPage} />
              </>
            )}
          </Panel>
        </div>
      )}

      {tab !== "ledger" && tab !== "transfers" && (
        <p className="mt-4 text-xs text-[var(--color-text-secondary)]">
          {humanize(tab)} movements are append-only. Correcting a mistake creates a new movement; nothing is edited or deleted.
        </p>
      )}
    </div>
  );
}
