import { useCallback, useEffect, useState } from "react";
import { useNavigate, useParams } from "react-router-dom";
import { AlertTriangle, Check, ChevronLeft, Loader2, Plus, RefreshCw, Send, Trash2, X } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import { useToast } from "@/components/ui/useToast";
import { apiMessage, formatDateTime, formatMoney, formatQuantity } from "@/lib/inventory";
import {
  EmptyState,
  ErrorBanner,
  Field,
  LoadingState,
  Modal,
  PageHeader,
  Panel,
  StatCard,
  StatusPill,
  Tabs,
  buttonPrimary,
  buttonSecondary,
  inputClass,
} from "@/components/inventory/InventoryUi";
import {
  ALLERGENS,
  DIETARY_TAGS,
  costStatusTone,
  label,
  recipeStatusTone,
  versionStatusTone,
  type CostEstimate,
  type CostLine,
  type CostSnapshot,
  type RecipeCatalogue,
  type RecipeDetail,
  type RecipeIngredientRow,
  type RecipeVersionDetail,
  type RecipeVersionSummary,
} from "@/lib/recipes";

// The recipe is loaded with all of its cost lines, versions and ingredients, so
// these tables sort and page in the browser. Quantities may be entered in
// different units, so they sort on the converted base quantity.
const costColumns: DataTableColumn<CostLine>[] = [
  {
    key: "ingredient",
    label: "Ingredient",
    cardTitle: true,
    sortValue: (line) => line.name,
    sortType: "text",
    render: (line) => <>{line.name}<p className="text-xs text-[var(--color-text-secondary)]">{line.sku}</p></>,
  },
  {
    key: "quantity",
    label: "Quantity",
    align: "right",
    sortValue: (line) => line.base_quantity,
    sortType: "number",
    render: (line) => <>{formatQuantity(line.quantity, line.unit)} <span className="text-xs text-[var(--color-text-secondary)]">({formatQuantity(line.base_quantity, line.base_unit)})</span></>,
  },
  {
    key: "source",
    label: "Cost source",
    hideBelow: "md",
    sortValue: (line) => label(line.source),
    sortType: "text",
    render: (line) => (
      <>
        {label(line.source)}
        <p className="text-xs text-[var(--color-text-secondary)]">{formatMoney(line.source_unit_cost, line.currency)} / {line.source_unit}{line.source_reference ? ` · ${line.source_reference}` : ""}</p>
      </>
    ),
  },
  {
    key: "line_cost",
    label: "Line cost",
    align: "right",
    sortValue: (line) => line.line_cost,
    sortType: "currency",
    render: (line) => formatMoney(line.line_cost, line.currency),
  },
];

const ingredientColumns: DataTableColumn<RecipeIngredientRow>[] = [
  { key: "ingredient", label: "Ingredient", cardTitle: true, sortValue: (row) => row.item?.name, sortType: "text", render: (row) => row.item?.name ?? "—" },
  { key: "quantity", label: "Quantity", align: "right", sortValue: (row) => row.base_quantity, sortType: "number", render: (row) => formatQuantity(row.quantity, row.unit) },
  { key: "base_quantity", label: "Base quantity", align: "right", hideBelow: "md", sortValue: (row) => row.base_quantity, sortType: "number", render: (row) => formatQuantity(row.base_quantity, row.base_unit) },
  { key: "note", label: "Note", sortValue: (row) => row.preparation_note, sortType: "text", render: (row) => row.preparation_note ?? "—" },
];

function versionColumns(currentVersionId: number | undefined): DataTableColumn<RecipeVersionSummary>[] {
  return [
    {
      key: "version",
      label: "Version",
      cardTitle: true,
      sortValue: (version) => version.version_number,
      sortType: "number",
      render: (version) => (
        <span className="inline-flex flex-wrap items-center gap-2">
          v{version.version_number}
          {currentVersionId === version.id && <StatusPill label="Current" tone="success" />}
        </span>
      ),
    },
    {
      key: "status",
      label: "Status",
      sortValue: (version) => version.status_label ?? label(version.status),
      sortType: "status",
      render: (version) => <StatusPill label={version.status_label ?? label(version.status)} tone={versionStatusTone(version.status)} />,
    },
    { key: "yield", label: "Yield", align: "right", hideBelow: "md", sortValue: (version) => version.yield_quantity, sortType: "number", render: (version) => (version.yield_quantity ? formatQuantity(version.yield_quantity) : "—") },
    { key: "portions", label: "Portions", align: "right", hideBelow: "md", sortValue: (version) => version.portion_count, sortType: "number", render: (version) => version.portion_count ?? "—" },
    { key: "ingredients", label: "Ingredients", align: "right", hideBelow: "md", sortValue: (version) => version.ingredients_count ?? 0, sortType: "number", render: (version) => version.ingredients_count ?? 0 },
    {
      // An approval date or a rejection reason: two kinds of value, so no single order.
      key: "decision",
      label: "Decision",
      render: (version) =>
        version.approved_at ? `Approved ${formatDateTime(version.approved_at)}` : version.rejection_reason ? `Rejected: ${version.rejection_reason}` : "—",
    },
  ];
}

type TabKey = "workflow" | "ingredients" | "costing" | "history";

interface IngredientFormRow {
  stock_item_id: string;
  quantity: string;
  unit_id: string;
  preparation_note: string;
}

interface VersionForm {
  yield_quantity: string;
  yield_unit_id: string;
  portion_count: string;
  preparation_minutes: string;
  cooking_minutes: string;
  notes: string;
  contains_allergens: string[];
  allergens_verified: boolean;
  dietary_tags: string[];
  vegetarian_status: string;
  vegan_status: string;
  handling_notes: string;
  ingredients: IngredientFormRow[];
  steps: string[];
}

const emptyForm: VersionForm = {
  yield_quantity: "",
  yield_unit_id: "",
  portion_count: "",
  preparation_minutes: "",
  cooking_minutes: "",
  notes: "",
  contains_allergens: [],
  allergens_verified: false,
  dietary_tags: [],
  vegetarian_status: "unknown",
  vegan_status: "unknown",
  handling_notes: "",
  ingredients: [],
  steps: [],
};

function formFromVersion(version: RecipeVersionDetail | null): VersionForm {
  if (!version) return emptyForm;

  return {
    yield_quantity: version.yield_quantity ?? "",
    yield_unit_id: version.yield_unit_id ? String(version.yield_unit_id) : "",
    portion_count: version.portion_count ? String(version.portion_count) : "",
    preparation_minutes: version.preparation_minutes ? String(version.preparation_minutes) : "",
    cooking_minutes: version.cooking_minutes ? String(version.cooking_minutes) : "",
    notes: version.notes ?? "",
    contains_allergens: version.contains_allergens ?? [],
    allergens_verified: version.allergens_verified,
    dietary_tags: version.dietary_tags ?? [],
    vegetarian_status: version.vegetarian_status,
    vegan_status: version.vegan_status,
    handling_notes: version.handling_notes ?? "",
    ingredients: version.ingredients.map((ingredient) => ({
      stock_item_id: String(ingredient.stock_item_id),
      quantity: ingredient.quantity,
      unit_id: String(ingredient.unit_id),
      preparation_note: ingredient.preparation_note ?? "",
    })),
    steps: version.steps.map((step) => step.instruction),
  };
}

export default function AdminRecipeDetailPage() {
  const { id } = useParams();
  const navigate = useNavigate();
  const { user } = useAuth();
  const { success } = useToast();
  const permissions = user?.permissions ?? [];

  const canUpdate = hasAnyPermission(permissions, ["recipes.update"], user?.roles);
  const canEditIngredients = hasAnyPermission(permissions, ["recipes.manage_ingredients"], user?.roles);
  const canSubmit = hasAnyPermission(permissions, ["recipes.submit"], user?.roles);
  const canApprove = hasAnyPermission(permissions, ["recipes.approve"], user?.roles);
  const canViewCosts = hasAnyPermission(permissions, ["recipes.view_costs"], user?.roles);
  const canRecalculate = hasAnyPermission(permissions, ["recipes.calculate_costs"], user?.roles);

  const [recipe, setRecipe] = useState<RecipeDetail | null>(null);
  const [catalogue, setCatalogue] = useState<RecipeCatalogue | null>(null);
  const [catalogueError, setCatalogueError] = useState("");
  const [tab, setTab] = useState<TabKey>("workflow");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState("");
  const [actionError, setActionError] = useState("");
  const [form, setForm] = useState<VersionForm>(emptyForm);
  const [rejectionReason, setRejectionReason] = useState("");

  const [editOpen, setEditOpen] = useState(false);
  const [editForm, setEditForm] = useState({ name: "", recipe_category_id: "", menu_item_id: "", description: "" });
  const [editSaving, setEditSaving] = useState(false);
  const [editError, setEditError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get(`/admin/recipes/${id}`);
      const data: RecipeDetail = response.data.data;
      setRecipe(data);
      setForm(formFromVersion(data.latest_version));
    } catch (cause) {
      setError(apiMessage(cause, "The recipe could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [id]);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    api
      .get("/admin/recipes/catalogue")
      .then((response) => {
        setCatalogue(response.data.data);
        setCatalogueError("");
      })
      .catch((cause) => {
        setCatalogue(null);
        setCatalogueError(apiMessage(cause, "Stock items, units and menu items could not be loaded."));
      });
  }, []);

  const editableVersion = recipe?.latest_version && ["draft", "rejected"].includes(recipe.latest_version.status)
    ? recipe.latest_version
    : null;

  const canEdit = Boolean(editableVersion && canEditIngredients);

  const runAction = async (key: string, action: () => Promise<void>) => {
    setBusy(key);
    setActionError("");
    try {
      await action();
    } catch (cause) {
      setActionError(apiMessage(cause, "The action could not be completed."));
    } finally {
      setBusy("");
    }
  };

  const submitVersion = () => {
    if (!editableVersion) return;
    void runAction("submit", async () => {
      await api.post(`/admin/recipe-versions/${editableVersion.id}/submit`);
      success("Version submitted for approval.");
      await load();
    });
  };

  const approveVersion = () => {
    if (!recipe?.latest_version) return;
    void runAction("approve", async () => {
      await api.post(`/admin/recipe-versions/${recipe.latest_version!.id}/approve`);
      success("Version approved and its estimated cost frozen.");
      await load();
    });
  };

  const rejectVersion = () => {
    if (!recipe?.latest_version || rejectionReason.trim() === "") return;
    void runAction("reject", async () => {
      await api.post(`/admin/recipe-versions/${recipe.latest_version!.id}/reject`, { reason: rejectionReason });
      success("Version rejected and returned to its author.");
      setRejectionReason("");
      await load();
    });
  };

  const openNewVersion = () => {
    void runAction("open", async () => {
      await api.post(`/admin/recipes/${id}/versions`);
      success("A new draft version is open for editing.");
      setTab("ingredients");
      await load();
    });
  };

  const saveDraft = () => {
    if (!editableVersion) return;
    void runAction("save", async () => {
      await api.put(`/admin/recipe-versions/${editableVersion.id}`, {
        yield_quantity: form.yield_quantity || null,
        yield_unit_id: form.yield_unit_id ? Number(form.yield_unit_id) : null,
        portion_count: form.portion_count ? Number(form.portion_count) : null,
        preparation_minutes: form.preparation_minutes ? Number(form.preparation_minutes) : null,
        cooking_minutes: form.cooking_minutes ? Number(form.cooking_minutes) : null,
        notes: form.notes || null,
        contains_allergens: form.contains_allergens,
        allergens_verified: form.allergens_verified,
        dietary_tags: form.dietary_tags,
        vegetarian_status: form.vegetarian_status,
        vegan_status: form.vegan_status,
        handling_notes: form.handling_notes || null,
        ingredients: form.ingredients
          .filter((row) => row.stock_item_id && row.quantity && row.unit_id)
          .map((row, index) => ({
            stock_item_id: Number(row.stock_item_id),
            quantity: row.quantity,
            unit_id: Number(row.unit_id),
            preparation_note: row.preparation_note || null,
            sort_order: index,
          })),
        steps: form.steps.filter((step) => step.trim() !== "").map((instruction) => ({ instruction })),
      });
      success("Draft version saved.");
      await load();
    });
  };

  const recalculate = () => {
    void runAction("cost", async () => {
      await api.post(`/admin/recipes/${id}/cost/recalculate`);
      success("Estimated cost recalculated.");
      await load();
    });
  };

  const openEdit = () => {
    if (!recipe) return;
    setEditForm({
      name: recipe.name,
      recipe_category_id: String(recipe.category_id),
      menu_item_id: recipe.menu_item_id ? String(recipe.menu_item_id) : "",
      description: recipe.description ?? "",
    });
    setEditError("");
    setEditOpen(true);
  };

  const saveDetails = async () => {
    setEditSaving(true);
    setEditError("");
    try {
      await api.put(`/admin/recipes/${id}`, {
        name: editForm.name,
        recipe_category_id: Number(editForm.recipe_category_id),
        menu_item_id: editForm.menu_item_id ? Number(editForm.menu_item_id) : null,
        description: editForm.description || null,
      });
      success("Recipe details updated.");
      setEditOpen(false);
      await load();
    } catch (cause) {
      setEditError(apiMessage(cause, "The recipe details could not be saved."));
    } finally {
      setEditSaving(false);
    }
  };

  const cost: CostEstimate | undefined = recipe?.current_cost;
  const approvedSnapshot: CostSnapshot | null | undefined = recipe?.approved_snapshot;

  const ingredientOptions = catalogue?.stock_items ?? [];
  const unitOptions = catalogue?.units ?? [];

  if (loading) return <LoadingState label="Loading recipe…" />;
  if (!recipe) return <ErrorBanner message={error || "The recipe could not be loaded."} />;

  return (
    <div>
      <PageHeader
        title={recipe.name}
        subtitle={`${recipe.reference} · ${recipe.category ?? "Uncategorised"}${recipe.menu_item ? ` · ${recipe.menu_item.name}` : ""}`}
        actions={
          <>
            <button type="button" className={buttonSecondary} onClick={() => navigate("/admin/recipes")}>
              <ChevronLeft className="h-4 w-4" /> Back
            </button>
            {canUpdate && recipe.status !== "archived" && (
              <button type="button" className={buttonSecondary} onClick={openEdit}>Edit details</button>
            )}
            <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading}>
              <RefreshCw className={`h-4 w-4 ${loading ? "animate-spin" : ""}`} /> Refresh
            </button>
          </>
        }
      />

      <div className="mb-4 flex flex-wrap items-center gap-2">
        <StatusPill label={recipe.status_label} tone={recipeStatusTone(recipe.status)} />
        <StatusPill label={recipe.is_active ? "Operationally active" : "Not active"} tone={recipe.is_active ? "success" : "neutral"} />
        {recipe.latest_version && (
          <StatusPill label={`Latest v${recipe.latest_version.version_number} · ${recipe.latest_version.status_label}`} tone={versionStatusTone(recipe.latest_version.status)} />
        )}
        {recipe.archived_at && <span className="text-xs text-[var(--color-text-secondary)]">Archived {formatDateTime(recipe.archived_at)}</span>}
      </div>

      <ErrorBanner message={error} />
      <ErrorBanner message={actionError} />
      <ErrorBanner message={catalogueError} />

      <Tabs
        active={tab}
        onChange={setTab}
        tabs={[
          { key: "workflow", label: "Workflow" },
          { key: "ingredients", label: "Ingredients & method" },
          { key: "costing", label: "Estimated costing" },
          { key: "history", label: "Version history" },
        ]}
      />

      {tab === "workflow" && (
        <div className="grid gap-4 lg:grid-cols-2">
          <Panel>
            <h2 className="mb-3 text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Current version</h2>
            {recipe.current_version ? (
              <div className="space-y-2 text-sm">
                <p className="font-semibold text-[var(--color-text)]">Version {recipe.current_version.version_number}</p>
                <p className="text-[var(--color-text-secondary)]">
                  Yield {formatQuantity(recipe.current_version.yield_quantity, recipe.current_version.yield_unit)}
                  {recipe.current_version.portion_count ? ` · ${recipe.current_version.portion_count} portions` : ""}
                </p>
                <p className="text-[var(--color-text-secondary)]">Approved by {recipe.current_version.approved_by?.name ?? "—"} on {formatDateTime(recipe.current_version.approved_at)}</p>
                <p className="text-[var(--color-text-secondary)]">{recipe.current_version.ingredients.length} ingredient(s), {recipe.current_version.steps.length} step(s)</p>
                <div className="mt-3 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)] p-3">
                  <p className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Food safety</p>
                  <p className="mt-1 text-sm text-[var(--color-text)]">{recipe.current_version.allergen_statement}</p>
                </div>
              </div>
            ) : (
              <EmptyState message="No approved version yet. Complete a draft and approve it to make this recipe operational." />
            )}
          </Panel>

          <Panel>
            <h2 className="mb-3 text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Review actions</h2>
            {recipe.status === "archived" ? (
              <EmptyState message="This recipe is archived. Its history stays readable but it cannot be changed." />
            ) : (
              <div className="space-y-3">
                {editableVersion && (
                  <div className="rounded-xl border border-[var(--color-border)] p-3">
                    <p className="text-sm font-semibold text-[var(--color-text)]">Draft v{editableVersion.version_number}</p>
                    <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                      {editableVersion.ingredients.length} ingredient(s) · {editableVersion.yield_quantity ? `yield ${formatQuantity(editableVersion.yield_quantity, editableVersion.yield_unit)}` : "yield not set"}
                    </p>
                    {editableVersion.rejection_reason && (
                      <p className="mt-2 text-xs text-red-600 dark:text-red-300">Returned: {editableVersion.rejection_reason}</p>
                    )}
                    <div className="mt-3 flex flex-wrap gap-2">
                      <button type="button" className={buttonSecondary} onClick={() => setTab("ingredients")}>Edit content</button>
                      {canSubmit && (
                        <button type="button" className={buttonPrimary} disabled={busy === "submit"} onClick={submitVersion}>
                          {busy === "submit" ? <Loader2 className="h-4 w-4 animate-spin" /> : <Send className="h-4 w-4" />} Submit for approval
                        </button>
                      )}
                    </div>
                  </div>
                )}

                {recipe.latest_version?.status === "submitted" && (
                  <div className="rounded-xl border border-[var(--color-border)] p-3">
                    <p className="text-sm font-semibold text-[var(--color-text)]">Version {recipe.latest_version.version_number} awaits approval</p>
                    <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                      Submitted by {recipe.latest_version.submitted_by?.name ?? "—"}. The approver must be a different person.
                    </p>
                    {canApprove && (
                      <div className="mt-3 space-y-2">
                        <div className="flex flex-wrap gap-2">
                          <button type="button" className={buttonPrimary} disabled={busy === "approve"} onClick={approveVersion}>
                            {busy === "approve" ? <Loader2 className="h-4 w-4 animate-spin" /> : <Check className="h-4 w-4" />} Approve
                          </button>
                        </div>
                        <Field label="Rejection reason">
                          <div className="flex gap-2">
                            <input className={inputClass} value={rejectionReason} onChange={(event) => setRejectionReason(event.target.value)} />
                            <button type="button" className={buttonSecondary} disabled={busy === "reject" || rejectionReason.trim() === ""} onClick={rejectVersion}>
                              {busy === "reject" ? <Loader2 className="h-4 w-4 animate-spin" /> : <X className="h-4 w-4" />} Reject
                            </button>
                          </div>
                        </Field>
                      </div>
                    )}
                  </div>
                )}

                {recipe.current_version && !editableVersion && recipe.latest_version?.status === "approved" && canUpdate && (
                  <div className="rounded-xl border border-[var(--color-border)] p-3">
                    <p className="text-sm font-semibold text-[var(--color-text)]">Change an approved recipe</p>
                    <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                      Editing opens a new draft version. The approved version stays current until the new one is approved.
                    </p>
                    <button type="button" className={`${buttonSecondary} mt-3`} disabled={busy === "open"} onClick={openNewVersion}>
                      {busy === "open" ? <Loader2 className="h-4 w-4 animate-spin" /> : <Plus className="h-4 w-4" />} Open new version
                    </button>
                  </div>
                )}

                {!editableVersion && recipe.latest_version?.status === "rejected" && (
                  <p className="text-sm text-[var(--color-text-secondary)]">The last version was rejected. Open a new version to continue.</p>
                )}
              </div>
            )}
          </Panel>
        </div>
      )}

      {tab === "ingredients" && (
        <Panel>
          {!editableVersion ? (
            <div>
              <div className="mb-3 flex items-start gap-2 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)] p-3 text-sm text-[var(--color-text-secondary)]">
                <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
                <span>
                  {recipe.latest_version?.status === "approved"
                    ? "This version is approved and immutable. Open a new version from the Workflow tab to change it."
                    : "There is no editable version. Use the Workflow tab to continue the lifecycle."}
                </span>
              </div>
              {recipe.latest_version && <ReadOnlyVersion version={recipe.latest_version} />}
            </div>
          ) : (
            <div className="space-y-5">
              <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Field label="Yield quantity">
                  <input type="number" step="0.001" className={inputClass} value={form.yield_quantity} disabled={!canEdit} onChange={(event) => setForm((current) => ({ ...current, yield_quantity: event.target.value }))} />
                </Field>
                <Field label="Yield unit">
                  <select className={inputClass} value={form.yield_unit_id} disabled={!canEdit} onChange={(event) => setForm((current) => ({ ...current, yield_unit_id: event.target.value }))}>
                    <option value="">Select unit</option>
                    {unitOptions.map((unit) => <option key={unit.id} value={unit.id}>{unit.code} — {unit.name}</option>)}
                  </select>
                </Field>
                <Field label="Portion count" hint="Required for portion-based requirement scaling.">
                  <input type="number" min={1} className={inputClass} value={form.portion_count} disabled={!canEdit} onChange={(event) => setForm((current) => ({ ...current, portion_count: event.target.value }))} />
                </Field>
                <Field label="Preparation / cooking (minutes)">
                  <div className="flex gap-2">
                    <input type="number" min={0} className={inputClass} placeholder="Prep" value={form.preparation_minutes} disabled={!canEdit} onChange={(event) => setForm((current) => ({ ...current, preparation_minutes: event.target.value }))} />
                    <input type="number" min={0} className={inputClass} placeholder="Cook" value={form.cooking_minutes} disabled={!canEdit} onChange={(event) => setForm((current) => ({ ...current, cooking_minutes: event.target.value }))} />
                  </div>
                </Field>
              </div>

              <div>
                <div className="mb-2 flex items-center justify-between">
                  <h3 className="text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Ingredients</h3>
                  {canEdit && (
                    <button
                      type="button"
                      className={buttonSecondary}
                      onClick={() => setForm((current) => ({ ...current, ingredients: [...current.ingredients, { stock_item_id: "", quantity: "", unit_id: "", preparation_note: "" }] }))}
                    >
                      <Plus className="h-4 w-4" /> Add ingredient
                    </button>
                  )}
                </div>
                {form.ingredients.length === 0 ? (
                  <EmptyState message="No ingredients yet. Add at least one stock item before submitting." />
                ) : (
                  <div className="space-y-2">
                    {form.ingredients.map((row, index) => (
                      <div key={index} className="grid gap-2 rounded-xl border border-[var(--color-border)] p-3 sm:grid-cols-12">
                        <div className="sm:col-span-5">
                          <Field label="Stock item">
                            <select
                              className={inputClass}
                              value={row.stock_item_id}
                              disabled={!canEdit}
                              onChange={(event) => setForm((current) => ({
                                ...current,
                                ingredients: current.ingredients.map((item, position) => position === index ? { ...item, stock_item_id: event.target.value } : item),
                              }))}
                            >
                              <option value="">Select an item</option>
                              {ingredientOptions.map((item) => (
                                <option key={item.id} value={item.id}>{item.name} ({item.base_unit})</option>
                              ))}
                            </select>
                          </Field>
                        </div>
                        <div className="sm:col-span-2">
                          <Field label="Quantity">
                            <input
                              type="number"
                              step="0.001"
                              className={inputClass}
                              value={row.quantity}
                              disabled={!canEdit}
                              onChange={(event) => setForm((current) => ({
                                ...current,
                                ingredients: current.ingredients.map((item, position) => position === index ? { ...item, quantity: event.target.value } : item),
                              }))}
                            />
                          </Field>
                        </div>
                        <div className="sm:col-span-2">
                          <Field label="Unit">
                            <select
                              className={inputClass}
                              value={row.unit_id}
                              disabled={!canEdit}
                              onChange={(event) => setForm((current) => ({
                                ...current,
                                ingredients: current.ingredients.map((item, position) => position === index ? { ...item, unit_id: event.target.value } : item),
                              }))}
                            >
                              <option value="">Unit</option>
                              {unitOptions.map((unit) => <option key={unit.id} value={unit.id}>{unit.code}</option>)}
                            </select>
                          </Field>
                        </div>
                        <div className="sm:col-span-2">
                          <Field label="Preparation note">
                            <input
                              className={inputClass}
                              value={row.preparation_note}
                              disabled={!canEdit}
                              placeholder="e.g. peeled and diced"
                              onChange={(event) => setForm((current) => ({
                                ...current,
                                ingredients: current.ingredients.map((item, position) => position === index ? { ...item, preparation_note: event.target.value } : item),
                              }))}
                            />
                          </Field>
                        </div>
                        <div className="flex items-end sm:col-span-1">
                          {canEdit && (
                            <button
                              type="button"
                              className={buttonSecondary}
                              aria-label="Remove ingredient"
                              onClick={() => setForm((current) => ({ ...current, ingredients: current.ingredients.filter((_, position) => position !== index) }))}
                            >
                              <Trash2 className="h-4 w-4" />
                            </button>
                          )}
                        </div>
                      </div>
                    ))}
                  </div>
                )}
              </div>

              <div>
                <div className="mb-2 flex items-center justify-between">
                  <h3 className="text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Method</h3>
                  {canEdit && (
                    <button type="button" className={buttonSecondary} onClick={() => setForm((current) => ({ ...current, steps: [...current.steps, ""] }))}>
                      <Plus className="h-4 w-4" /> Add step
                    </button>
                  )}
                </div>
                {form.steps.length === 0 ? (
                  <EmptyState message="No method steps recorded." />
                ) : (
                  <div className="space-y-2">
                    {form.steps.map((step, index) => (
                      <div key={index} className="flex gap-2">
                        <span className="mt-2 w-6 shrink-0 text-sm font-bold text-[var(--color-text-secondary)]">{index + 1}.</span>
                        <textarea
                          className={`${inputClass} min-h-[64px]`}
                          value={step}
                          disabled={!canEdit}
                          onChange={(event) => setForm((current) => ({ ...current, steps: current.steps.map((value, position) => position === index ? event.target.value : value) }))}
                        />
                        {canEdit && (
                          <button type="button" className={buttonSecondary} aria-label="Remove step" onClick={() => setForm((current) => ({ ...current, steps: current.steps.filter((_, position) => position !== index) }))}>
                            <Trash2 className="h-4 w-4" />
                          </button>
                        )}
                      </div>
                    ))}
                  </div>
                )}
              </div>

              <div className="grid gap-4 lg:grid-cols-2">
                <div>
                  <h3 className="mb-2 text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Allergens</h3>
                  <div className="grid grid-cols-2 gap-1.5">
                    {ALLERGENS.map((allergen) => (
                      <label key={allergen} className="flex items-center gap-2 text-sm text-[var(--color-text)]">
                        <input
                          type="checkbox"
                          checked={form.contains_allergens.includes(allergen)}
                          disabled={!canEdit}
                          onChange={(event) => setForm((current) => ({
                            ...current,
                            contains_allergens: event.target.checked
                              ? [...current.contains_allergens, allergen]
                              : current.contains_allergens.filter((value) => value !== allergen),
                          }))}
                        />
                        {label(allergen)}
                      </label>
                    ))}
                  </div>
                  <label className="mt-3 flex items-center gap-2 text-sm font-semibold text-[var(--color-text)]">
                    <input
                      type="checkbox"
                      checked={form.allergens_verified}
                      disabled={!canEdit}
                      onChange={(event) => setForm((current) => ({ ...current, allergens_verified: event.target.checked }))}
                    />
                    I have verified this allergen information
                  </label>
                  {!form.allergens_verified && (
                    <p className="mt-2 text-xs text-amber-700 dark:text-amber-300">Allergen information not verified. An empty list is never shown as “free from”.</p>
                  )}
                </div>

                <div className="space-y-3">
                  <h3 className="text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Dietary claims</h3>
                  <div className="grid grid-cols-2 gap-1.5">
                    {DIETARY_TAGS.map((tag) => (
                      <label key={tag} className="flex items-center gap-2 text-sm text-[var(--color-text)]">
                        <input
                          type="checkbox"
                          checked={form.dietary_tags.includes(tag)}
                          disabled={!canEdit}
                          onChange={(event) => setForm((current) => ({
                            ...current,
                            dietary_tags: event.target.checked
                              ? [...current.dietary_tags, tag]
                              : current.dietary_tags.filter((value) => value !== tag),
                          }))}
                        />
                        {label(tag)}
                      </label>
                    ))}
                  </div>
                  <div className="grid gap-2 sm:grid-cols-2">
                    <Field label="Vegetarian">
                      <select className={inputClass} value={form.vegetarian_status} disabled={!canEdit} onChange={(event) => setForm((current) => ({ ...current, vegetarian_status: event.target.value }))}>
                        {["unknown", "yes", "no"].map((value) => <option key={value} value={value}>{label(value)}</option>)}
                      </select>
                    </Field>
                    <Field label="Vegan">
                      <select className={inputClass} value={form.vegan_status} disabled={!canEdit} onChange={(event) => setForm((current) => ({ ...current, vegan_status: event.target.value }))}>
                        {["unknown", "yes", "no"].map((value) => <option key={value} value={value}>{label(value)}</option>)}
                      </select>
                    </Field>
                  </div>
                </div>
              </div>

              <div className="grid gap-3 sm:grid-cols-2">
                <Field label="Internal handling notes">
                  <textarea className={`${inputClass} min-h-[80px]`} value={form.handling_notes} disabled={!canEdit} onChange={(event) => setForm((current) => ({ ...current, handling_notes: event.target.value }))} />
                </Field>
                <Field label="Recipe notes">
                  <textarea className={`${inputClass} min-h-[80px]`} value={form.notes} disabled={!canEdit} onChange={(event) => setForm((current) => ({ ...current, notes: event.target.value }))} />
                </Field>
              </div>

              {canEdit && (
                <div className="flex justify-end">
                  <button type="button" className={buttonPrimary} disabled={busy === "save"} onClick={saveDraft}>
                    {busy === "save" && <Loader2 className="h-4 w-4 animate-spin" />} Save draft version
                  </button>
                </div>
              )}
            </div>
          )}
        </Panel>
      )}

      {tab === "costing" && (
        <div className="space-y-4">
          {!canViewCosts ? (
            <Panel><EmptyState message="You do not have permission to view recipe costs." /></Panel>
          ) : (
            <>
              <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <StatCard label="Estimated batch cost" value={cost?.batch_cost ? formatMoney(cost.batch_cost, cost.currency) : "Unavailable"} hint={cost ? `${cost.lines.length} priced ingredient(s)` : undefined} tone={costStatusTone(cost?.status)} />
                <StatCard label="Estimated cost per portion" value={cost?.cost_per_portion ? formatMoney(cost.cost_per_portion, cost.currency) : "Unavailable"} hint={cost?.portion_count ? `${cost.portion_count} portions` : "Portion count not set"} />
                <StatCard label="Menu price" value={cost?.menu_price ? formatMoney(cost.menu_price, "GHS") : "Unavailable"} hint="Menu price is never written by costing" />
                <StatCard label="Estimated gross margin" value={cost?.margin_amount ? formatMoney(cost.margin_amount, "GHS") : "Unavailable"} hint={cost?.margin_percentage ? `${cost.margin_percentage}% · food cost ${cost.food_cost_percentage}%` : undefined} />
              </div>

              <Panel>
                <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                  <div>
                    <h2 className="text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Current estimate</h2>
                    <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                      Latest accepted goods-receipt cost, falling back to the approved purchase-order price. Estimates exclude labour, tax and overhead.
                    </p>
                  </div>
                  {canRecalculate && (
                    <button type="button" className={buttonSecondary} disabled={busy === "cost"} onClick={recalculate}>
                      {busy === "cost" ? <Loader2 className="h-4 w-4 animate-spin" /> : <RefreshCw className="h-4 w-4" />} Recalculate estimate
                    </button>
                  )}
                </div>

                {!cost || cost.lines.length === 0 ? (
                  <EmptyState message={cost?.message ?? "No ingredient has a verified cost yet."} />
                ) : (
                  <DataTable
                    columns={costColumns}
                    rows={cost.lines}
                    rowKey={(line) => line.stock_item_id}
                    caption="Estimated ingredient costs"
                  />
                )}

                {(cost?.missing_items?.length ?? 0) > 0 && (
                  <div className="mt-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-800 dark:bg-amber-900/20 dark:text-amber-200">
                    <p className="font-semibold">Cost unavailable for {cost?.missing_items.length} ingredient(s)</p>
                    <ul className="mt-1 list-inside list-disc text-xs">
                      {cost?.missing_items.map((item, index) => (
                        <li key={index}>{item.name ?? `Item ${item.stock_item_id}`} — {item.reason}</li>
                      ))}
                    </ul>
                  </div>
                )}
              </Panel>

              <Panel>
                <h2 className="mb-3 text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Approved snapshot</h2>
                {!approvedSnapshot ? (
                  <EmptyState message="No approved cost snapshot yet. Approving a version freezes its estimated cost." />
                ) : (
                  <div className="grid gap-3 text-sm sm:grid-cols-3">
                    <div><p className="text-xs uppercase tracking-wider text-[var(--color-text-secondary)]">Frozen batch cost</p><p className="font-semibold">{approvedSnapshot.batch_cost ? formatMoney(approvedSnapshot.batch_cost, approvedSnapshot.currency) : "Unavailable"}</p></div>
                    <div><p className="text-xs uppercase tracking-wider text-[var(--color-text-secondary)]">Frozen cost per portion</p><p className="font-semibold">{approvedSnapshot.cost_per_portion ? formatMoney(approvedSnapshot.cost_per_portion, approvedSnapshot.currency) : "Unavailable"}</p></div>
                    <div><p className="text-xs uppercase tracking-wider text-[var(--color-text-secondary)]">Snapshot</p><p className="font-semibold">{label(approvedSnapshot.reason)} · {formatDateTime(approvedSnapshot.created_at)}</p></div>
                  </div>
                )}
              </Panel>
            </>
          )}
        </div>
      )}

      {tab === "history" && (
        <Panel>
          <DataTable
            columns={versionColumns(recipe.current_version?.id)}
            rows={recipe.versions}
            rowKey={(version) => version.id}
            caption="Recipe version history"
            emptyLabel="No versions yet."
          />
        </Panel>
      )}

      {editOpen && (
        <Modal
          title="Edit recipe details"
          onClose={() => setEditOpen(false)}
          footer={
            <>
              <button type="button" className={buttonSecondary} onClick={() => setEditOpen(false)}>Cancel</button>
              <button type="button" className={buttonPrimary} disabled={editSaving} onClick={() => void saveDetails()}>
                {editSaving && <Loader2 className="h-4 w-4 animate-spin" />} Save details
              </button>
            </>
          }
        >
          <ErrorBanner message={editError} />
          <div className="space-y-3">
            <Field label="Name">
              <input className={inputClass} value={editForm.name} onChange={(event) => setEditForm((current) => ({ ...current, name: event.target.value }))} />
            </Field>
            <Field label="Category">
              <select className={inputClass} value={editForm.recipe_category_id} onChange={(event) => setEditForm((current) => ({ ...current, recipe_category_id: event.target.value }))}>
                {(catalogue?.categories ?? []).map((category) => <option key={category.id} value={category.id}>{category.name}</option>)}
              </select>
            </Field>
            <Field label="Menu item">
              <select className={inputClass} value={editForm.menu_item_id} onChange={(event) => setEditForm((current) => ({ ...current, menu_item_id: event.target.value }))}>
                <option value="">Not linked</option>
                {(catalogue?.menu_items ?? []).map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
              </select>
            </Field>
            <Field label="Description">
              <textarea className={`${inputClass} min-h-[80px]`} value={editForm.description} onChange={(event) => setEditForm((current) => ({ ...current, description: event.target.value }))} />
            </Field>
          </div>
        </Modal>
      )}
    </div>
  );
}

function ReadOnlyVersion({ version }: { version: RecipeVersionDetail }) {
  return (
    <div className="space-y-3">
      <p className="text-sm text-[var(--color-text-secondary)]">
        Version {version.version_number} · {version.status_label} · yield {formatQuantity(version.yield_quantity, version.yield_unit)}
        {version.portion_count ? ` · ${version.portion_count} portions` : ""}
      </p>
      <DataTable
        columns={ingredientColumns}
        rows={version.ingredients}
        rowKey={(ingredient) => ingredient.id}
        caption={`Ingredients in version ${version.version_number}`}
        emptyLabel="No ingredients recorded."
      />
      {version.steps.length > 0 && (
        <ol className="list-inside list-decimal space-y-1 text-sm text-[var(--color-text)]">
          {version.steps.map((step) => <li key={step.id}>{step.instruction}</li>)}
        </ol>
      )}
    </div>
  );
}
