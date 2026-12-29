import { useEffect, useState, type FormEvent } from "react";
import { Pencil, Plus, Trash2 } from "lucide-react";
import api from "@/lib/api";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { useToast } from "@/components/ui/useToast";
import type { MenuCategory } from "@/types/api";
import {
  ErrorBanner,
  Modal,
  PageHeader,
  Panel,
  StatusPill,
  buttonDanger,
  buttonPrimary,
  buttonSecondary,
  inputClass,
} from "@/components/inventory/InventoryUi";

interface CategoryForm {
  name: string;
  description: string;
  is_active: boolean;
}

const EMPTY_FORM: CategoryForm = { name: "", description: "", is_active: true };

function apiError(cause: unknown, fallback: string): string {
  const response = (cause as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response;
  const firstFieldError = response?.data?.errors ? Object.values(response.data.errors)[0]?.[0] : undefined;
  return firstFieldError || response?.data?.message || fallback;
}

export default function AdminCategoriesPage() {
  const confirm = useConfirm();
  const { success: toastSuccess, error: toastError } = useToast();
  const [categories, setCategories] = useState<MenuCategory[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [busyId, setBusyId] = useState<number | null>(null);

  const [editing, setEditing] = useState<MenuCategory | null>(null);
  const [showForm, setShowForm] = useState(false);
  const [form, setForm] = useState<CategoryForm>(EMPTY_FORM);
  const [formError, setFormError] = useState("");
  const [saving, setSaving] = useState(false);

  const load = async () => {
    setError("");
    try {
      const res = await api.get<{ data: MenuCategory[] }>("/admin/menu/categories");
      setCategories(res.data.data || []);
    } catch (cause) {
      setError(apiError(cause, "We could not load the menu categories. Please retry."));
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    void load();
  }, []);

  const openCreate = () => {
    setEditing(null);
    setForm(EMPTY_FORM);
    setFormError("");
    setShowForm(true);
  };

  const openEdit = (category: MenuCategory) => {
    setEditing(category);
    setForm({
      name: category.name,
      description: category.description ?? "",
      is_active: category.is_active,
    });
    setFormError("");
    setShowForm(true);
  };

  const applySaved = (saved: MenuCategory) => {
    setCategories((current) => {
      const exists = current.some((row) => row.id === saved.id);
      return exists ? current.map((row) => (row.id === saved.id ? { ...row, ...saved } : row)) : [...current, saved];
    });
  };

  const save = async (event: FormEvent) => {
    event.preventDefault();
    setFormError("");
    if (!form.name.trim()) {
      setFormError("A category name is required.");
      return;
    }
    setSaving(true);
    try {
      const payload = {
        name: form.name.trim(),
        description: form.description.trim() || null,
        is_active: form.is_active,
      };
      const res = editing
        ? await api.put<{ data: MenuCategory }>(`/admin/menu/categories/${editing.id}`, payload)
        : await api.post<{ data: MenuCategory }>("/admin/menu/categories", payload);
      applySaved(res.data.data);
      setShowForm(false);
      setEditing(null);
      toastSuccess(editing ? `Category “${res.data.data.name}” updated.` : `Category “${res.data.data.name}” created.`);
    } catch (cause) {
      setFormError(apiError(cause, "The category could not be saved."));
    } finally {
      setSaving(false);
    }
  };

  const toggleStatus = async (category: MenuCategory) => {
    setBusyId(category.id);
    try {
      const res = await api.patch<{ data: MenuCategory }>(`/admin/menu/categories/${category.id}/status`, {
        is_active: !category.is_active,
      });
      applySaved(res.data.data);
      toastSuccess(`Category “${res.data.data.name}” ${res.data.data.is_active ? "activated" : "hidden"}.`);
    } catch (cause) {
      toastError(apiError(cause, "The category status could not be changed."));
    } finally {
      setBusyId(null);
    }
  };

  const remove = async (category: MenuCategory) => {
    const confirmed = await confirm({
      title: "Delete this category?",
      message: `“${category.name}” will be permanently removed. Categories that still contain menu items cannot be deleted.`,
      confirmLabel: "Delete category",
      tone: "danger",
    });
    if (!confirmed) return;

    setBusyId(category.id);
    try {
      await api.delete(`/admin/menu/categories/${category.id}`);
      setCategories((current) => current.filter((row) => row.id !== category.id));
      toastSuccess(`Category “${category.name}” deleted.`);
    } catch (cause) {
      toastError(apiError(cause, "The category could not be deleted."));
    } finally {
      setBusyId(null);
    }
  };

  // Every category is loaded at once, so the table sorts and pages in the browser.
  const columns: DataTableColumn<MenuCategory>[] = [
    {
      key: "name",
      label: "Category",
      cardTitle: true,
      cellClassName: "font-semibold",
      sortValue: (cat) => cat.name,
      sortType: "text",
      render: (cat) => cat.name,
    },
    {
      key: "description",
      label: "Description",
      sortValue: (cat) => cat.description,
      sortType: "text",
      render: (cat) => <span className="text-[var(--color-text-secondary)]">{cat.description || "—"}</span>,
    },
    {
      key: "items",
      label: "Items",
      align: "right",
      sortValue: (cat) => cat.items_count ?? 0,
      sortType: "number",
      render: (cat) => <span className="tabular-nums text-[var(--color-text-secondary)]">{cat.items_count ?? 0}</span>,
    },
    {
      key: "status",
      label: "Status",
      sortValue: (cat) => (cat.is_active ? "Active" : "Hidden"),
      sortType: "status",
      render: (cat) => <StatusPill label={cat.is_active ? "Active" : "Hidden"} tone={cat.is_active ? "success" : "neutral"} />,
    },
    {
      key: "actions",
      label: "Actions",
      align: "right",
      cardActions: true,
      render: (cat) => (
        <div className="flex flex-wrap items-center justify-end gap-2">
          <Tooltip label="Edit category">
            <button
              type="button"
              aria-label={`Edit ${cat.name}`}
              onClick={() => openEdit(cat)}
              disabled={busyId === cat.id}
              className={`${buttonSecondary} !min-h-[38px] !px-3 !text-xs`}
            >
              <Pencil className="h-3.5 w-3.5" /> Edit
            </button>
          </Tooltip>
          <Tooltip label={cat.is_active ? "Hide category from the menu" : "Show category on the menu"}>
            <button
              type="button"
              aria-label={`${cat.is_active ? "Hide" : "Activate"} ${cat.name}`}
              onClick={() => void toggleStatus(cat)}
              disabled={busyId === cat.id}
              className={`${buttonSecondary} !min-h-[38px] !px-3 !text-xs`}
            >
              {cat.is_active ? "Hide" : "Activate"}
            </button>
          </Tooltip>
          <Tooltip label="Delete category">
            <button
              type="button"
              aria-label={`Delete ${cat.name}`}
              onClick={() => void remove(cat)}
              disabled={busyId === cat.id}
              className={`${buttonDanger} !min-h-[38px] !px-3 !text-xs`}
            >
              <Trash2 className="h-3.5 w-3.5" /> Delete
            </button>
          </Tooltip>
        </div>
      ),
    },
  ];

  return (
    <div className="space-y-6">
      <PageHeader
        title="Menu Categories"
        subtitle="Organise dishes across starters, mains, grills, drinks, and desserts."
        actions={
          <button type="button" onClick={openCreate} className={buttonPrimary}>
            <Plus className="h-4 w-4" /> Add Category
          </button>
        }
      />

      <ErrorBanner message={error} />

      <Panel>
        <DataTable
          columns={columns}
          rows={categories}
          rowKey={(cat) => cat.id}
          caption="Menu categories"
          loading={loading}
          emptyLabel="No menu categories yet. Add the first one to start organising your menu."
        />
      </Panel>

      {showForm && (
        <Modal
          title={editing ? `Edit “${editing.name}”` : "New menu category"}
          onClose={() => {
            setShowForm(false);
            setEditing(null);
          }}
          footer={
            <>
              <button
                type="button"
                onClick={() => {
                  setShowForm(false);
                  setEditing(null);
                }}
                className={buttonSecondary}
              >
                Cancel
              </button>
              <button type="submit" form="category-form" disabled={saving} className={buttonPrimary}>
                {saving ? "Saving…" : editing ? "Save changes" : "Create category"}
              </button>
            </>
          }
        >
          <form id="category-form" onSubmit={save} className="space-y-4">
            <ErrorBanner message={formError} />
            <label className="block">
              <span className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                Category name
              </span>
              <input
                required
                value={form.name}
                onChange={(e) => setForm((current) => ({ ...current, name: e.target.value }))}
                placeholder="e.g. Grills"
                className={inputClass}
              />
            </label>
            <label className="block">
              <span className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                Description
              </span>
              <textarea
                rows={3}
                value={form.description}
                onChange={(e) => setForm((current) => ({ ...current, description: e.target.value }))}
                placeholder="Short description shown on the public menu"
                className={inputClass}
              />
            </label>
            <label className="flex items-center gap-2.5 text-sm font-semibold text-[var(--color-text)]">
              <input
                type="checkbox"
                checked={form.is_active}
                onChange={(e) => setForm((current) => ({ ...current, is_active: e.target.checked }))}
                className="h-4 w-4 rounded border-[var(--color-border)]"
              />
              Visible on the menu
            </label>
          </form>
        </Modal>
      )}
    </div>
  );
}
