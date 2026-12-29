import { useCallback, useEffect, useState } from "react";
import { Calculator, Loader2, RefreshCw } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { useToast } from "@/components/ui/useToast";
import { apiMessage, formatDateTime, formatQuantity, type PageMeta } from "@/lib/inventory";
import {
  EmptyState,
  ErrorBanner,
  Field,
  LoadingState,
  PageHeader,
  Panel,
  StatCard,
  StatusPill,
  buttonPrimary,
  buttonSecondary,
  inputClass,
} from "@/components/inventory/InventoryUi";
import type { CatalogueLocation, RequirementLine, RequirementRun, UnresolvedRequirement } from "@/lib/recipes";
import { DEFAULT_PAGE_SIZE, serverSortParams, type PageSizeOption, type SortState } from "@/lib/tableModel";

// A run is loaded with every line it produced, so these two tables sort and
// page in the browser.
const lineColumns: DataTableColumn<RequirementLine>[] = [
  {
    key: "ingredient",
    label: "Ingredient",
    cardTitle: true,
    sortValue: (line) => line.item?.name,
    sortType: "text",
    render: (line) => (
      <>
        <p className="font-semibold text-[var(--color-text)]">{line.item?.name ?? "—"}</p>
        <p className="text-xs text-[var(--color-text-secondary)]">{line.item?.sku}</p>
      </>
    ),
  },
  { key: "location", label: "Location", sortValue: (line) => line.location, sortType: "text", render: (line) => line.location ?? "—" },
  {
    key: "required",
    label: "Required",
    align: "right",
    sortValue: (line) => line.required_base_quantity,
    sortType: "number",
    render: (line) => formatQuantity(line.required_base_quantity, line.base_unit),
  },
  {
    key: "available",
    label: "Available",
    align: "right",
    sortValue: (line) => line.available_quantity,
    sortType: "number",
    render: (line) => formatQuantity(line.available_quantity, line.base_unit),
  },
  {
    key: "shortage",
    label: "Shortage at location",
    align: "right",
    sortValue: (line) => line.shortage_quantity,
    sortType: "number",
    render: (line) =>
      Number(line.shortage_quantity) > 0
        ? <span className="font-semibold text-[var(--color-warning)]">{formatQuantity(line.shortage_quantity, line.base_unit)}</span>
        : "—",
  },
  {
    key: "minimum",
    label: "Minimum",
    align: "right",
    hideBelow: "lg",
    sortValue: (line) => line.minimum_quantity,
    sortType: "number",
    render: (line) => (line.minimum_quantity ? formatQuantity(line.minimum_quantity, line.base_unit) : "—"),
  },
  {
    key: "sources",
    label: "Sources",
    hideBelow: "lg",
    cellClassName: "text-xs",
    render: (line) =>
      line.sources.map((source, index) => (
        <p key={index}>
          {source.source_type === "order" ? "Order" : "Production"} {source.reference ?? ""} · {source.menu_item} × {source.portions} · recipe v{source.recipe_version_number}
        </p>
      )),
  },
];

function unresolvedSource(entry: UnresolvedRequirement): string {
  return `${entry.source === "order" ? "Order" : "Production"} ${entry.reference ?? ""}`;
}

const unresolvedColumns: DataTableColumn<UnresolvedRequirement>[] = [
  { key: "source", label: "Source", sortValue: unresolvedSource, sortType: "reference", render: unresolvedSource },
  { key: "item", label: "Item", cardTitle: true, sortValue: (entry) => entry.item_name, sortType: "text", render: (entry) => entry.item_name },
  { key: "quantity", label: "Quantity", align: "right", sortValue: (entry) => entry.quantity, sortType: "number", render: (entry) => entry.quantity },
  { key: "reason", label: "Reason", cellClassName: "text-xs", sortValue: (entry) => entry.reason, sortType: "text", render: (entry) => entry.reason },
];

export default function AdminIngredientRequirementsPage() {
  const { user } = useAuth();
  const { success, error: toastError } = useToast();
  const canCalculate = hasAnyPermission(user?.permissions ?? [], ["ingredient_requirements.calculate"], user?.roles);

  const [runs, setRuns] = useState<RequirementRun[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState<PageSizeOption>(DEFAULT_PAGE_SIZE);
  const [sort, setSort] = useState<SortState>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const [locations, setLocations] = useState<CatalogueLocation[]>([]);
  const [catalogueError, setCatalogueError] = useState("");
  const [form, setForm] = useState({ from: "", to: "", location_id: "" });
  const [calculating, setCalculating] = useState(false);

  const [selected, setSelected] = useState<RequirementRun | null>(null);
  const [selectedLoading, setSelectedLoading] = useState(false);

  const loadRuns = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get("/admin/ingredient-requirements", {
        params: { page, per_page: pageSize, ...serverSortParams(sort) },
      });
      setRuns(response.data.data ?? []);
      setMeta(response.data.meta ?? null);
    } catch (cause) {
      setError(apiMessage(cause, "Requirement runs could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [page, pageSize, sort]);

  useEffect(() => {
    void loadRuns();
  }, [loadRuns]);

  useEffect(() => {
    api
      .get("/admin/ingredient-requirements/catalogue")
      .then((response) => {
        setLocations(response.data.data.locations ?? []);
        setCatalogueError("");
      })
      .catch((cause) => {
        setLocations([]);
        setCatalogueError(apiMessage(cause, "Stock locations could not be loaded, so the location filter is unavailable."));
      });
  }, []);

  const loadRun = async (id: number) => {
    setSelectedLoading(true);
    try {
      const response = await api.get(`/admin/ingredient-requirements/${id}`);
      setSelected(response.data.data);
    } catch (cause) {
      toastError(apiMessage(cause, "The requirement run could not be loaded."));
    } finally {
      setSelectedLoading(false);
    }
  };

  const calculate = async () => {
    setCalculating(true);
    try {
      const response = await api.post("/admin/ingredient-requirements/calculate", {
        from: form.from || null,
        to: form.to || null,
        location_id: form.location_id ? Number(form.location_id) : null,
      });
      success("Ingredient requirements calculated.");
      setPage(1);
      await loadRuns();
      setSelected(response.data.data);
    } catch (cause) {
      toastError(apiMessage(cause, "The requirement calculation failed."));
    } finally {
      setCalculating(false);
    }
  };

  const summary = selected?.summary ?? {};

  // Order, job, item and shortage counts live in the run's JSON summary, so the
  // API sorts only on the run's own columns.
  const runColumns: DataTableColumn<RequirementRun>[] = [
    {
      key: "reference",
      label: "Run",
      cardTitle: true,
      sortValue: (run) => run.reference,
      sortType: "reference",
      render: (run) => <span className="font-semibold text-[var(--color-text)]">{run.reference}</span>,
    },
    {
      key: "created_at",
      label: "Calculated",
      sortValue: (run) => run.created_at,
      sortType: "date",
      render: (run) => <span className="text-xs text-[var(--color-text-secondary)]">{formatDateTime(run.created_at)}</span>,
    },
    {
      key: "window_from",
      label: "Window",
      cellClassName: "text-xs",
      sortValue: (run) => run.window_from,
      sortType: "date",
      render: (run) =>
        run.window_from || run.window_to
          ? `${formatDateTime(run.window_from)} → ${formatDateTime(run.window_to)}`
          : "All open work",
    },
    { key: "orders", label: "Confirmed orders", align: "right", hideBelow: "lg", render: (run) => run.summary.confirmed_orders ?? 0 },
    { key: "jobs", label: "Production jobs", align: "right", hideBelow: "lg", render: (run) => run.summary.approved_production_jobs ?? 0 },
    { key: "items", label: "Items", align: "right", hideBelow: "md", render: (run) => run.summary.items ?? 0 },
    {
      key: "shortages",
      label: "Shortages",
      render: (run) =>
        (run.summary.shortages ?? 0) > 0
          ? <StatusPill label={`${run.summary.shortages} short`} tone="warning" />
          : <StatusPill label="Covered" tone="success" />,
    },
    { key: "unresolved", label: "Unresolved", align: "right", render: (run) => run.summary.unresolved ?? 0 },
    {
      key: "actions",
      label: "Actions",
      align: "right",
      cardActions: true,
      render: (run) => (
        <Tooltip label="Open requirement run">
          <button type="button" className={buttonSecondary} aria-label={`Open requirement run ${run.reference}`} onClick={() => void loadRun(run.id)}>Open</button>
        </Tooltip>
      ),
    },
  ];

  return (
    <div>
      <PageHeader
        title="Ingredient requirements"
        subtitle="Read-only projection over confirmed orders and accepted production jobs. Nothing is reserved or deducted."
        actions={
          <button type="button" className={buttonSecondary} onClick={() => void loadRuns()} disabled={loading}>
            <RefreshCw className={`h-4 w-4 ${loading ? "animate-spin" : ""}`} /> Refresh
          </button>
        }
      />

      <ErrorBanner message={error} />
      <ErrorBanner message={catalogueError} />

      {canCalculate && (
        <Panel className="mb-4">
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <Field label="From (optional)">
              <input type="date" className={inputClass} value={form.from} onChange={(event) => setForm((current) => ({ ...current, from: event.target.value }))} />
            </Field>
            <Field label="To (optional)">
              <input type="date" className={inputClass} value={form.to} onChange={(event) => setForm((current) => ({ ...current, to: event.target.value }))} />
            </Field>
            <Field label="Location" hint="Leave empty to report every location holding the item.">
              <select className={inputClass} value={form.location_id} onChange={(event) => setForm((current) => ({ ...current, location_id: event.target.value }))}>
                <option value="">All locations</option>
                {locations.map((location) => <option key={location.id} value={location.id}>{location.name}</option>)}
              </select>
            </Field>
            <div className="flex items-end">
              <button type="button" className={`${buttonPrimary} w-full`} disabled={calculating} onClick={() => void calculate()}>
                {calculating ? <Loader2 className="h-4 w-4 animate-spin" /> : <Calculator className="h-4 w-4" />} Calculate requirements
              </button>
            </div>
          </div>
        </Panel>
      )}

      <Panel className="mb-4">
        <h2 className="mb-3 text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Recent runs</h2>
        <DataTable
          columns={runColumns}
          rows={runs}
          rowKey={(run) => run.id}
          caption="Recent ingredient requirement runs"
          loading={loading}
          emptyLabel="No requirement run yet. Calculate one from confirmed work."
          server={{
            page,
            pageCount: Math.max(1, meta?.last_page ?? 1),
            total: meta?.total ?? runs.length,
            pageSize,
            sort,
            onPage: setPage,
            onPageSizeChange: (size) => { setPageSize(size); setPage(1); },
            onSort: (next) => { setSort(next); setPage(1); },
            busy: loading,
          }}
        />
      </Panel>

      {selectedLoading ? (
        <LoadingState label="Loading requirement run…" />
      ) : selected ? (
        <div className="space-y-4">
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
            <StatCard label="Confirmed orders" value={summary.confirmed_orders ?? 0} />
            <StatCard label="Production jobs" value={summary.approved_production_jobs ?? 0} />
            <StatCard label="Ingredients" value={summary.items ?? 0} />
            <StatCard label="Shortages" value={summary.shortages ?? 0} tone={(summary.shortages ?? 0) > 0 ? "warning" : "success"} />
            <StatCard label="Unresolved lines" value={summary.unresolved ?? 0} tone={(summary.unresolved ?? 0) > 0 ? "warning" : "neutral"} />
          </div>

          <Panel>
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
              <div>
                <h2 className="text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">{selected.reference}</h2>
                <p className="text-xs text-[var(--color-text-secondary)]">Calculated {formatDateTime(selected.created_at)} by {selected.requested_by?.name ?? "—"}</p>
              </div>
              <StatusPill label="Read-only projection" tone="info" />
            </div>

            {(selected.lines ?? []).length === 0 ? (
              <EmptyState message="This run produced no ingredient requirement." />
            ) : (
              <DataTable
                key={selected.id}
                columns={lineColumns}
                rows={selected.lines ?? []}
                rowKey={(line) => line.id}
                caption={`Ingredient requirements for ${selected.reference}`}
              />
            )}
          </Panel>

          {selected.unresolved.length > 0 && (
            <Panel>
              <h2 className="mb-2 text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Unresolved demand</h2>
              <p className="mb-3 text-xs text-[var(--color-text-secondary)]">
                These lines were never guessed: link a menu item to an approved recipe, or add the recipe&apos;s portion count.
              </p>
              <DataTable
                key={selected.id}
                columns={unresolvedColumns}
                rows={selected.unresolved}
                rowKey={(_, index) => index}
                caption={`Unresolved demand for ${selected.reference}`}
              />
            </Panel>
          )}

          <Panel>
            <h2 className="mb-2 text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Excluded from this calculation</h2>
            <ul className="grid gap-1 text-sm text-[var(--color-text-secondary)] sm:grid-cols-2">
              {selected.excluded.map((entry) => <li key={entry}>• {entry}</li>)}
            </ul>
          </Panel>
        </div>
      ) : null}
    </div>
  );
}
