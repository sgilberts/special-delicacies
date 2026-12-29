import { useCallback, useEffect, useState } from "react";
import { useNavigate } from "react-router-dom";
import { Archive, ChefHat, Loader2, Plus, RefreshCw, Search } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { useToast } from "@/components/ui/useToast";
import { apiMessage, formatDate, type PageMeta } from "@/lib/inventory";
import {
  ErrorBanner,
  Field,
  Modal,
  PageHeader,
  Panel,
  StatusPill,
  buttonPrimary,
  buttonSecondary,
  inputClass,
} from "@/components/inventory/InventoryUi";
import {
  RECIPE_STATUSES,
  label,
  recipeStatusTone,
  type RecipeCatalogue,
  type RecipeRow,
} from "@/lib/recipes";
import { DEFAULT_PAGE_SIZE, serverSortParams, type PageSizeOption, type SortState } from "@/lib/tableModel";

export default function AdminRecipesPage() {
  const navigate = useNavigate();
  const { user } = useAuth();
  const { success, error: toastError } = useToast();
  const permissions = user?.permissions ?? [];
  const canCreate = hasAnyPermission(permissions, ["recipes.create"], user?.roles);
  const canArchive = hasAnyPermission(permissions, ["recipes.archive"], user?.roles);

  const [recipes, setRecipes] = useState<RecipeRow[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState<PageSizeOption>(DEFAULT_PAGE_SIZE);
  const [sort, setSort] = useState<SortState>(null);
  const [filters, setFilters] = useState({ search: "", status: "", category_id: "", include_archived: false });
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const [catalogue, setCatalogue] = useState<RecipeCatalogue | null>(null);
  const [catalogueError, setCatalogueError] = useState("");
  const [createOpen, setCreateOpen] = useState(false);
  const [creating, setCreating] = useState(false);
  const [formError, setFormError] = useState("");
  const [form, setForm] = useState({ name: "", recipe_category_id: "", menu_item_id: "", description: "" });

  const [archiveTarget, setArchiveTarget] = useState<RecipeRow | null>(null);
  const [archiveReason, setArchiveReason] = useState("");
  const [archiving, setArchiving] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get("/admin/recipes", {
        params: {
          page,
          per_page: pageSize,
          ...serverSortParams(sort),
          search: filters.search || undefined,
          status: filters.status || undefined,
          category_id: filters.category_id || undefined,
          include_archived: filters.include_archived ? "true" : undefined,
        },
      });
      setRecipes(response.data.data ?? []);
      setMeta(response.data.meta ?? null);
    } catch (cause) {
      setError(apiMessage(cause, "Recipes could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [page, pageSize, sort, filters]);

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
        setCatalogueError(apiMessage(cause, "Recipe categories and menu items could not be loaded."));
      });
  }, []);

  const openCreate = () => {
    setForm({
      name: "",
      recipe_category_id: catalogue?.categories[0] ? String(catalogue.categories[0].id) : "",
      menu_item_id: "",
      description: "",
    });
    setFormError("");
    setCreateOpen(true);
  };

  const createRecipe = async () => {
    setCreating(true);
    setFormError("");
    try {
      const response = await api.post("/admin/recipes", {
        name: form.name,
        recipe_category_id: Number(form.recipe_category_id),
        menu_item_id: form.menu_item_id ? Number(form.menu_item_id) : null,
        description: form.description || null,
      });
      success("Recipe created with draft version v1.");
      setCreateOpen(false);
      navigate(`/admin/recipes/${response.data.data.id}`);
    } catch (cause) {
      setFormError(apiMessage(cause, "The recipe could not be created."));
    } finally {
      setCreating(false);
    }
  };

  const archiveRecipe = async () => {
    if (!archiveTarget) return;
    setArchiving(true);
    try {
      await api.post(`/admin/recipes/${archiveTarget.id}/archive`, { reason: archiveReason || null });
      success("Recipe archived. Its history remains readable.");
      setArchiveTarget(null);
      setArchiveReason("");
      await load();
    } catch (cause) {
      toastError(apiMessage(cause, "The recipe could not be archived."));
    } finally {
      setArchiving(false);
    }
  };

  // The keys of the sortable columns are the sort keys the recipes API accepts.
  const columns: DataTableColumn<RecipeRow>[] = [
    {
      key: "name",
      label: "Recipe",
      cardTitle: true,
      sortValue: (recipe) => recipe.name,
      sortType: "text",
      render: (recipe) => (
        <>
          <button
            type="button"
            className="text-left font-semibold text-[var(--color-accent)] hover:underline"
            onClick={() => navigate(`/admin/recipes/${recipe.id}`)}
          >
            {recipe.name}
          </button>
          <p className="text-xs text-[var(--color-text-secondary)]">{recipe.reference}</p>
        </>
      ),
    },
    { key: "category", label: "Category", render: (recipe) => recipe.category ?? "—" },
    {
      key: "menu_item",
      label: "Menu item",
      hideBelow: "md",
      render: (recipe) => recipe.menu_item?.name ?? <span className="text-[var(--color-text-secondary)]">Not linked</span>,
    },
    {
      key: "status",
      label: "Status",
      sortValue: (recipe) => recipe.status,
      sortType: "status",
      render: (recipe) => <StatusPill label={recipe.status_label} tone={recipeStatusTone(recipe.status)} />,
    },
    {
      key: "current_version",
      label: "Current version",
      hideBelow: "lg",
      render: (recipe) =>
        recipe.current_version
          ? `v${recipe.current_version.version_number} · ${recipe.current_version.ingredients_count ?? 0} ingredient(s)`
          : "—",
    },
    {
      key: "active",
      label: "Active",
      render: (recipe) => <StatusPill label={recipe.is_active ? "Active" : "Inactive"} tone={recipe.is_active ? "success" : "neutral"} />,
    },
    {
      key: "actions",
      label: "Actions",
      align: "right",
      cardActions: true,
      render: (recipe) => (
        <div className="flex flex-wrap justify-end gap-2">
          <Tooltip label="Open recipe">
            <button type="button" className={buttonSecondary} aria-label={`Open ${recipe.name}`} onClick={() => navigate(`/admin/recipes/${recipe.id}`)}>
              Open
            </button>
          </Tooltip>
          {canArchive && recipe.status !== "archived" && (
            <Tooltip label="Archive recipe">
              <button
                type="button"
                className={buttonSecondary}
                aria-label={`Archive ${recipe.name}`}
                onClick={() => {
                  setArchiveReason("");
                  setArchiveTarget(recipe);
                }}
              >
                <Archive className="h-4 w-4" /> Archive
              </button>
            </Tooltip>
          )}
        </div>
      ),
    },
  ];

  return (
    <div>
      <PageHeader
        title="Recipes"
        subtitle="Bills of materials for every dish, with immutable versions, approval and estimated costing."
        actions={
          <>
            <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading}>
              <RefreshCw className={`h-4 w-4 ${loading ? "animate-spin" : ""}`} /> Refresh
            </button>
            {canCreate && (
              <button type="button" className={buttonPrimary} onClick={openCreate}>
                <Plus className="h-4 w-4" /> New recipe
              </button>
            )}
          </>
        }
      />

      <ErrorBanner message={error} />
      <ErrorBanner message={catalogueError} />

      <Panel className="mb-4">
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <Field label="Search">
            <div className="relative">
              <Search className="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-[var(--color-text-secondary)]" />
              <input
                className={`${inputClass} pl-9`}
                value={filters.search}
                placeholder="Name or reference"
                onChange={(event) => {
                  setPage(1);
                  setFilters((current) => ({ ...current, search: event.target.value }));
                }}
              />
            </div>
          </Field>
          <Field label="Status">
            <select
              className={inputClass}
              value={filters.status}
              onChange={(event) => {
                setPage(1);
                setFilters((current) => ({ ...current, status: event.target.value }));
              }}
            >
              <option value="">All statuses</option>
              {RECIPE_STATUSES.map((status) => (
                <option key={status} value={status}>{label(status)}</option>
              ))}
            </select>
          </Field>
          <Field label="Category">
            <select
              className={inputClass}
              value={filters.category_id}
              onChange={(event) => {
                setPage(1);
                setFilters((current) => ({ ...current, category_id: event.target.value }));
              }}
            >
              <option value="">All categories</option>
              {(catalogue?.categories ?? []).map((category) => (
                <option key={category.id} value={category.id}>{category.name}</option>
              ))}
            </select>
          </Field>
          <Field label="Archived">
            <label className="flex h-[38px] items-center gap-2 text-sm text-[var(--color-text-secondary)]">
              <input
                type="checkbox"
                checked={filters.include_archived}
                onChange={(event) => {
                  setPage(1);
                  setFilters((current) => ({ ...current, include_archived: event.target.checked }));
                }}
              />
              Include archived recipes
            </label>
          </Field>
        </div>
      </Panel>

      <Panel>
        <DataTable
          columns={columns}
          rows={recipes}
          rowKey={(recipe) => recipe.id}
          caption="Recipes"
          loading={loading}
          emptyLabel="No recipes yet. Create the first recipe to define its ingredients and yield."
          server={{
            page,
            pageCount: Math.max(1, meta?.last_page ?? 1),
            total: meta?.total ?? recipes.length,
            pageSize,
            sort,
            onPage: setPage,
            onPageSizeChange: (size) => { setPageSize(size); setPage(1); },
            onSort: (next) => { setSort(next); setPage(1); },
            busy: loading,
          }}
        />
      </Panel>

      {createOpen && (
        <Modal
          title="New recipe"
          onClose={() => setCreateOpen(false)}
          footer={
            <>
              <button type="button" className={buttonSecondary} onClick={() => setCreateOpen(false)}>Cancel</button>
              <button type="button" className={buttonPrimary} disabled={creating || !form.name || !form.recipe_category_id} onClick={() => void createRecipe()}>
                {creating ? <Loader2 className="h-4 w-4 animate-spin" /> : <ChefHat className="h-4 w-4" />} Create recipe
              </button>
            </>
          }
        >
          <ErrorBanner message={formError} />
          <div className="space-y-3">
            <Field label="Recipe name">
              <input className={inputClass} value={form.name} onChange={(event) => setForm((current) => ({ ...current, name: event.target.value }))} />
            </Field>
            <Field label="Category">
              <select className={inputClass} value={form.recipe_category_id} onChange={(event) => setForm((current) => ({ ...current, recipe_category_id: event.target.value }))}>
                <option value="">Select a category</option>
                {(catalogue?.categories ?? []).map((category) => (
                  <option key={category.id} value={category.id}>{category.name}</option>
                ))}
              </select>
            </Field>
            <Field label="Menu item" hint="Requirement calculation links confirmed order lines to a recipe through this menu item.">
              <select className={inputClass} value={form.menu_item_id} onChange={(event) => setForm((current) => ({ ...current, menu_item_id: event.target.value }))}>
                <option value="">Not linked yet</option>
                {(catalogue?.menu_items ?? []).map((item) => (
                  <option key={item.id} value={item.id}>{item.name}</option>
                ))}
              </select>
            </Field>
            <Field label="Description">
              <textarea className={`${inputClass} min-h-[80px]`} value={form.description} onChange={(event) => setForm((current) => ({ ...current, description: event.target.value }))} />
            </Field>
          </div>
        </Modal>
      )}

      {archiveTarget && (
        <Modal
          title={`Archive ${archiveTarget.name}?`}
          onClose={() => setArchiveTarget(null)}
          footer={
            <>
              <button type="button" className={buttonSecondary} onClick={() => setArchiveTarget(null)}>Cancel</button>
              <button type="button" className={buttonPrimary} disabled={archiving} onClick={() => void archiveRecipe()}>
                {archiving && <Loader2 className="h-4 w-4 animate-spin" />} Archive recipe
              </button>
            </>
          }
        >
          <p className="mb-3 text-sm text-[var(--color-text-secondary)]">
            An archived recipe is removed from new requirement calculations but every version, requirement and issue stays readable.
            Nothing is deleted.
          </p>
          <Field label="Reason (optional)">
            <input className={inputClass} value={archiveReason} onChange={(event) => setArchiveReason(event.target.value)} />
          </Field>
          <p className="mt-3 text-xs text-[var(--color-text-secondary)]">Created {formatDate(archiveTarget.created_at)}</p>
        </Modal>
      )}
    </div>
  );
}
