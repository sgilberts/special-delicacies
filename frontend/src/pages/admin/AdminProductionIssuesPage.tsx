import { useCallback, useEffect, useMemo, useState } from "react";
import { Loader2, PackageMinus, RefreshCw } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import { useToast } from "@/components/ui/useToast";
import { apiMessage, formatDateTime, formatQuantity, type PageMeta } from "@/lib/inventory";
import {
  ErrorBanner,
  Field,
  PageHeader,
  Panel,
  StatusPill,
  buttonPrimary,
  buttonSecondary,
  inputClass,
} from "@/components/inventory/InventoryUi";
import { label, type BatchOption, type IssueCatalogue, type IssueRow } from "@/lib/recipes";
import { DEFAULT_PAGE_SIZE, serverSortParams, type PageSizeOption, type SortState } from "@/lib/tableModel";

// Job, ingredient, location, batch, movement and issuer come from related
// records, so the API sorts only on the issue's own columns. Quantities may be
// in different units, so that column sorts on the converted base quantity.
const issueColumns: DataTableColumn<IssueRow>[] = [
  {
    key: "job",
    label: "Job",
    cardTitle: true,
    render: (issue) => (
      <>
        <p className="font-semibold text-[var(--color-text)]">{issue.production_job?.reference ?? "—"}</p>
        <p className="text-xs text-[var(--color-text-secondary)]">{issue.production_job ? label(issue.production_job.status) : ""}</p>
      </>
    ),
  },
  {
    key: "ingredient",
    label: "Ingredient",
    render: (issue) => (
      <>
        {issue.item?.name ?? "—"}
        <p className="text-xs text-[var(--color-text-secondary)]">Recipe v{issue.recipe_version_number ?? "—"}</p>
      </>
    ),
  },
  {
    key: "base_quantity",
    label: "Quantity",
    align: "right",
    sortValue: (issue) => issue.base_quantity,
    sortType: "number",
    render: (issue) => (
      <>
        {formatQuantity(issue.quantity, issue.unit)}
        <p className="text-xs text-[var(--color-text-secondary)]">{formatQuantity(issue.base_quantity, issue.base_unit)}</p>
      </>
    ),
  },
  { key: "location", label: "Location", hideBelow: "md", render: (issue) => issue.location ?? "—" },
  { key: "batch", label: "Batch", render: (issue) => issue.batch ?? "—" },
  {
    key: "movement",
    label: "Movement",
    hideBelow: "lg",
    render: (issue) => (issue.movement_reference ? <StatusPill label={issue.movement_reference} tone="info" /> : "—"),
  },
  { key: "issued_by", label: "Issued by", hideBelow: "lg", render: (issue) => issue.issued_by?.name ?? "—" },
  {
    key: "created_at",
    label: "When",
    cellClassName: "text-xs",
    sortValue: (issue) => issue.created_at,
    sortType: "date",
    render: (issue) => formatDateTime(issue.created_at),
  },
];

function newKey(): string {
  if (typeof crypto !== "undefined" && "randomUUID" in crypto) return crypto.randomUUID();
  return `issue-${Date.now()}-${Math.random().toString(16).slice(2)}`;
}

export default function AdminProductionIssuesPage() {
  const { user } = useAuth();
  const { success } = useToast();
  const canIssue = hasAnyPermission(user?.permissions ?? [], ["production_ingredients.issue"], user?.roles);

  const [catalogue, setCatalogue] = useState<IssueCatalogue | null>(null);
  const [issues, setIssues] = useState<IssueRow[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState<PageSizeOption>(DEFAULT_PAGE_SIZE);
  const [sort, setSort] = useState<SortState>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [catalogueError, setCatalogueError] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [formError, setFormError] = useState("");
  const [batches, setBatches] = useState<BatchOption[]>([]);

  const [form, setForm] = useState({
    production_job_id: "",
    recipe_id: "",
    stock_item_id: "",
    stock_location_id: "",
    stock_batch_id: "",
    quantity: "",
    unit_id: "",
    notes: "",
  });
  const [idempotencyKey, setIdempotencyKey] = useState(newKey);

  const loadIssues = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get("/admin/production-ingredient-issues", {
        params: { page, per_page: pageSize, ...serverSortParams(sort) },
      });
      setIssues(response.data.data ?? []);
      setMeta(response.data.meta ?? null);
    } catch (cause) {
      setError(apiMessage(cause, "Ingredient issues could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [page, pageSize, sort]);

  useEffect(() => {
    void loadIssues();
  }, [loadIssues]);

  useEffect(() => {
    api
      .get("/admin/production-ingredient-issues/catalogue")
      .then((response) => {
        setCatalogue(response.data.data);
        setCatalogueError("");
      })
      .catch((cause) => {
        setCatalogue(null);
        setCatalogueError(apiMessage(cause, "Eligible jobs, units and locations could not be loaded, so an ingredient cannot be issued."));
      });
  }, []);

  const job = useMemo(
    () => catalogue?.jobs.find((entry) => String(entry.id) === form.production_job_id) ?? null,
    [catalogue, form.production_job_id],
  );

  const recipe = useMemo(
    () => catalogue?.recipes.find((entry) => String(entry.id) === form.recipe_id) ?? null,
    [catalogue, form.recipe_id],
  );

  const ingredient = useMemo(
    () => recipe?.version?.ingredients.find((entry) => String(entry.stock_item_id) === form.stock_item_id) ?? null,
    [recipe, form.stock_item_id],
  );

  const loadBatches = useCallback(async (stockItemId: string, locationId: string) => {
    if (!stockItemId || !locationId) {
      setBatches([]);
      return;
    }
    try {
      const response = await api.get("/admin/production-ingredient-issues/batches", {
        params: { stock_item_id: Number(stockItemId), stock_location_id: Number(locationId) },
      });
      setBatches(response.data.data ?? []);
    } catch {
      setBatches([]);
    }
  }, []);

  const selectJob = (jobId: string) => {
    const selectedJob = catalogue?.jobs.find((entry) => String(entry.id) === jobId);
    const matchingRecipe = selectedJob
      ? catalogue?.recipes.find((entry) => entry.menu_item && selectedJob.items.some((item) => item.item_name === entry.menu_item!.name))
      : null;

    setForm((current) => ({
      ...current,
      production_job_id: jobId,
      recipe_id: matchingRecipe ? String(matchingRecipe.id) : "",
      stock_item_id: "",
      stock_batch_id: "",
      unit_id: "",
    }));
    setBatches([]);
  };

  const selectRecipe = (recipeId: string) => {
    setForm((current) => ({ ...current, recipe_id: recipeId, stock_item_id: "", stock_batch_id: "", unit_id: "" }));
    setBatches([]);
  };

  const selectIngredient = (stockItemId: string) => {
    const entry = recipe?.version?.ingredients.find((item) => String(item.stock_item_id) === stockItemId);
    setForm((current) => ({
      ...current,
      stock_item_id: stockItemId,
      unit_id: entry ? String(entry.unit_id) : "",
      stock_batch_id: "",
    }));

    if (entry?.tracks_batches) {
      void loadBatches(stockItemId, form.stock_location_id);
    } else {
      setBatches([]);
    }
  };

  const selectLocation = (locationId: string) => {
    setForm((current) => ({ ...current, stock_location_id: locationId, stock_batch_id: "" }));
    if (ingredient?.tracks_batches) {
      void loadBatches(form.stock_item_id, locationId);
    }
  };

  const submit = async () => {
    setSubmitting(true);
    setFormError("");
    try {
      await api.post("/admin/production-ingredient-issues", {
        production_job_id: Number(form.production_job_id),
        recipe_version_id: recipe?.version?.id,
        stock_item_id: Number(form.stock_item_id),
        stock_location_id: Number(form.stock_location_id),
        stock_batch_id: form.stock_batch_id ? Number(form.stock_batch_id) : null,
        quantity: form.quantity,
        unit_id: Number(form.unit_id),
        notes: form.notes || null,
        idempotency_key: idempotencyKey,
      });
      success("Ingredient issued through the stock ledger.");
      setIdempotencyKey(newKey());
      setForm((current) => ({ ...current, quantity: "", notes: "", stock_batch_id: "" }));
      await loadIssues();
    } catch (cause) {
      setFormError(apiMessage(cause, "The ingredient could not be issued."));
    } finally {
      setSubmitting(false);
    }
  };

  const requiresBatch = Boolean(ingredient?.tracks_batches);
  const canSubmit = Boolean(
    canIssue &&
    form.production_job_id &&
    recipe?.version?.id &&
    form.stock_item_id &&
    form.stock_location_id &&
    form.quantity &&
    form.unit_id &&
    (!requiresBatch || form.stock_batch_id),
  );

  return (
    <div>
      <PageHeader
        title="Production ingredient issues"
        subtitle="Stock leaves the store only through a manual ledger issue. Nothing is deducted automatically."
        actions={
          <button type="button" className={buttonSecondary} onClick={() => void loadIssues()} disabled={loading}>
            <RefreshCw className={`h-4 w-4 ${loading ? "animate-spin" : ""}`} /> Refresh
          </button>
        }
      />

      <ErrorBanner message={error} />
      <ErrorBanner message={catalogueError} />

      {canIssue && (
        <Panel className="mb-4">
          <h2 className="mb-3 text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Issue an ingredient</h2>
          <ErrorBanner message={formError} />
          <div className="grid gap-3 lg:grid-cols-3">
            <Field label="Production job">
              <select className={inputClass} value={form.production_job_id} onChange={(event) => selectJob(event.target.value)}>
                <option value="">Select an accepted job</option>
                {(catalogue?.jobs ?? []).map((entry) => (
                  <option key={entry.id} value={entry.id}>
                    {entry.reference} · {label(entry.status)} · {entry.items.map((item) => `${item.item_name} × ${item.quantity}`).join(", ")}
                  </option>
                ))}
              </select>
            </Field>
            <Field label="Recipe version" hint={job ? `Job lines: ${job.items.map((item) => item.item_name).join(", ")}` : "Select a job to pre-select its recipe."}>
              <select className={inputClass} value={form.recipe_id} onChange={(event) => selectRecipe(event.target.value)}>
                <option value="">Select an approved recipe</option>
                {(catalogue?.recipes ?? []).map((entry) => (
                  <option key={entry.id} value={entry.id}>
                    {entry.name} · v{entry.version?.version_number}{entry.menu_item ? ` · ${entry.menu_item.name}` : ""}
                  </option>
                ))}
              </select>
            </Field>
            <Field label="Ingredient">
              <select className={inputClass} value={form.stock_item_id} onChange={(event) => selectIngredient(event.target.value)} disabled={!recipe?.version}>
                <option value="">Select an ingredient</option>
                {(recipe?.version?.ingredients ?? []).map((entry) => (
                  <option key={entry.stock_item_id} value={entry.stock_item_id}>
                    {entry.name} — {entry.quantity} {entry.unit}
                  </option>
                ))}
              </select>
            </Field>

            <Field label="Quantity">
              <input type="number" step="0.001" min="0" className={inputClass} value={form.quantity} onChange={(event) => setForm((current) => ({ ...current, quantity: event.target.value }))} />
            </Field>
            <Field label="Unit">
              <select className={inputClass} value={form.unit_id} onChange={(event) => setForm((current) => ({ ...current, unit_id: event.target.value }))}>
                <option value="">Select unit</option>
                {(catalogue?.units ?? []).map((unit) => <option key={unit.id} value={unit.id}>{unit.code} — {unit.name}</option>)}
              </select>
            </Field>
            <Field label="Stock location">
              <select className={inputClass} value={form.stock_location_id} onChange={(event) => selectLocation(event.target.value)}>
                <option value="">Select location</option>
                {(catalogue?.locations ?? []).map((location) => (
                  <option key={location.id} value={location.id}>{location.name}</option>
                ))}
              </select>
            </Field>

            {requiresBatch && (
              <Field label="Batch" hint="This ingredient is batch tracked; select the batch handed over.">
                <select className={inputClass} value={form.stock_batch_id} onChange={(event) => setForm((current) => ({ ...current, stock_batch_id: event.target.value }))}>
                  <option value="">Select a batch</option>
                  {batches.map((batch) => (
                    <option key={batch.id} value={batch.id}>
                      {batch.batch_reference} · {formatQuantity(batch.remaining_quantity, ingredient?.base_unit)}{batch.expiry_date ? ` · exp ${batch.expiry_date}` : ""}
                    </option>
                  ))}
                </select>
              </Field>
            )}

            <div className="lg:col-span-2">
              <Field label="Notes">
                <input className={inputClass} value={form.notes} onChange={(event) => setForm((current) => ({ ...current, notes: event.target.value }))} />
              </Field>
            </div>
            <div className="flex items-end">
              <button type="button" className={`${buttonPrimary} w-full`} disabled={!canSubmit || submitting} onClick={() => void submit()}>
                {submitting ? <Loader2 className="h-4 w-4 animate-spin" /> : <PackageMinus className="h-4 w-4" />} Issue ingredient
              </button>
            </div>
          </div>
          <p className="mt-2 text-xs text-[var(--color-text-secondary)]">
            The issue posts a manual stock movement against the job and is rejected if it exceeds the planned requirement or available stock.
          </p>
        </Panel>
      )}

      <Panel>
        <h2 className="mb-3 text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Recorded issues</h2>
        <DataTable
          columns={issueColumns}
          rows={issues}
          rowKey={(issue) => issue.id}
          caption="Recorded ingredient issues"
          loading={loading}
          emptyLabel="No ingredient has been issued to a production job yet."
          server={{
            page,
            pageCount: Math.max(1, meta?.last_page ?? 1),
            total: meta?.total ?? issues.length,
            pageSize,
            sort,
            onPage: setPage,
            onPageSizeChange: (size) => { setPageSize(size); setPage(1); },
            onSort: (next) => { setSort(next); setPage(1); },
            busy: loading,
          }}
        />
      </Panel>
    </div>
  );
}
