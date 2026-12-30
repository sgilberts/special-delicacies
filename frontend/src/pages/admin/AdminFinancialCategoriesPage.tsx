import { useMemo, useState } from "react";
import { Loader2, Pencil, Plus, Power, RefreshCw } from "lucide-react";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useToast } from "@/components/ui/useToast";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import { useCollection } from "@/hooks/useCollection";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { DEFAULT_PAGE_SIZE } from "@/lib/tableModel";
import {
  ErrorBanner,
  Field,
  Modal,
  PageHeader,
  Panel,
  StatusPill,
  Tabs,
  apiMessage,
  buttonPrimary,
  buttonSecondary,
  formatDate,
  inputClass,
} from "@/components/finance/FinanceUi";
import { financeApi, type FinancialCategory } from "@/lib/finance";

type CategoryType = "income" | "expense";

interface FormState {
  code: string;
  name: string;
  description: string;
}

const emptyForm: FormState = { code: "", name: "", description: "" };

export default function AdminFinancialCategoriesPage() {
  const { user } = useAuth();
  const { success, error: toastError } = useToast();
  const confirm = useConfirm();
  const permissions = user?.permissions ?? [];

  const canManageIncome = hasAnyPermission(permissions, ["financials.categories.income.manage"], user?.roles);
  const canManageExpense = hasAnyPermission(permissions, ["financials.categories.expense.manage"], user?.roles);

  const [type, setType] = useState<CategoryType>("income");
  // Income and expense are two separate registers: the category type is a fixed
  // filter of the page, so it is part of the cache key. Each register is read
  // once into the browser cache and then paged, sorted, searched and filtered
  // in the browser.
  const { rows: categories, loading, error, merge, add, refresh } = useCollection<FinancialCategory>(
    "/admin/financials/categories",
    { type },
  );
  const [search, setSearch] = useState("");
  const [activeFilter, setActiveFilter] = useState("");
  const [saving, setSaving] = useState(false);

  const [editing, setEditing] = useState<FinancialCategory | null>(null);
  const [showForm, setShowForm] = useState(false);
  const [form, setForm] = useState<FormState>(emptyForm);
  const [formError, setFormError] = useState("");

  const canManage = type === "income" ? canManageIncome : canManageExpense;

  // The same fields the endpoint searched, matched against the cached rows.
  const visibleCategories = useMemo(() => {
    const term = search.trim().toLowerCase();
    return categories.filter((category) => {
      if (activeFilter === "true" && !category.is_active) return false;
      if (activeFilter === "false" && category.is_active) return false;
      if (!term) return true;
      return [category.code, category.name, category.description]
        .some((value) => (value ?? "").toLowerCase().includes(term));
    });
  }, [categories, search, activeFilter]);

  function openCreate() {
    setEditing(null);
    setForm(emptyForm);
    setFormError("");
    setShowForm(true);
  }

  function openEdit(category: FinancialCategory) {
    setEditing(category);
    setForm({ code: category.code, name: category.name, description: category.description ?? "" });
    setFormError("");
    setShowForm(true);
  }

  async function submitForm() {
    setSaving(true);
    setFormError("");
    try {
      const payload = { code: form.code, name: form.name, description: form.description || null };
      if (editing) {
        const response = await financeApi.categories.update(editing.id, payload);
        const saved = response.data?.data as FinancialCategory | undefined;
        if (saved) merge(saved.id, saved);
        else void refresh();
        success("Category updated.");
      } else {
        const response = await financeApi.categories.create({ ...payload, category_type: type });
        const created = response.data?.data as FinancialCategory | undefined;
        if (created) add(created);
        else void refresh();
        success("Category created.");
      }
      setShowForm(false);
    } catch (caught) {
      setFormError(apiMessage(caught, "The category could not be saved."));
    } finally {
      setSaving(false);
    }
  }

  async function toggleActive(category: FinancialCategory) {
    const next = !category.is_active;
    const confirmed = await confirm({
      title: next ? "Activate category?" : "Deactivate category?",
      message: next
        ? `${category.name} becomes available for new classifications.`
        : `${category.name} will no longer be offered. It is not deleted and its history is preserved.`,
      confirmLabel: next ? "Activate" : "Deactivate",
      tone: next ? "primary" : "danger",
    });
    if (!confirmed) return;

    try {
      const response = await financeApi.categories.setActive(category.id, { is_active: next, reason: next ? "Reactivated" : "No longer offered" });
      const saved = response.data?.data as FinancialCategory | undefined;
      if (saved) merge(saved.id, saved);
      else merge(category.id, { is_active: next });
      success(next ? "Category activated." : "Category deactivated.");
    } catch (caught) {
      toastError(apiMessage(caught, "The category could not be updated."));
    }
  }

  // Every row is already cached, so each column sorts locally from the row itself.
  const columns: DataTableColumn<FinancialCategory>[] = [
    {
      key: "code",
      label: "Code",
      sortValue: (category) => category.code,
      sortType: "reference",
      render: (category) => <span className="font-mono text-xs">{category.code}</span>,
    },
    {
      key: "name",
      label: "Name",
      cardTitle: true,
      sortValue: (category) => category.name,
      sortType: "text",
      render: (category) => category.name,
    },
    {
      key: "description",
      label: "Description",
      hideBelow: "md",
      sortValue: (category) => category.description,
      sortType: "text",
      render: (category) => category.description ?? "—",
    },
    {
      key: "status",
      label: "Status",
      sortValue: (category) => (category.is_active ? "Active" : "Inactive"),
      sortType: "status",
      render: (category) => (
        <StatusPill label={category.is_active ? "Active" : "Inactive"} tone={category.is_active ? "success" : "neutral"} />
      ),
    },
    {
      key: "updated",
      label: "Updated",
      hideBelow: "sm",
      sortValue: (category) => category.updated_at,
      sortType: "date",
      render: (category) => formatDate(category.updated_at),
    },
    {
      key: "actions",
      label: "Actions",
      align: "right",
      cardActions: true,
      render: (category) =>
        canManage ? (
          <div className="flex justify-end gap-2">
            <Tooltip label={`Edit ${category.name}`}>
              <button type="button" className={buttonSecondary} onClick={() => openEdit(category)} aria-label={`Edit ${category.name}`}>
                <Pencil className="h-4 w-4" />
              </button>
            </Tooltip>
            <Tooltip label={`${category.is_active ? "Deactivate" : "Activate"} ${category.name}`}>
              <button
                type="button"
                className={buttonSecondary}
                onClick={() => void toggleActive(category)}
                aria-label={`${category.is_active ? "Deactivate" : "Activate"} ${category.name}`}
              >
                <Power className="h-4 w-4" />
              </button>
            </Tooltip>
          </div>
        ) : null,
    },
  ];

  return (
    <div className="space-y-4">
      <PageHeader
        title="Income & Expense Categories"
        subtitle="Owner-defined classifications. Deactivating a category preserves every historical classification."
        actions={
          <>
            <button type="button" className={buttonSecondary} onClick={() => void refresh()} disabled={loading}>
              {loading ? <Loader2 className="h-4 w-4 animate-spin" /> : <RefreshCw className="h-4 w-4" />} Refresh
            </button>
            {canManage && (
              <button type="button" className={buttonPrimary} onClick={openCreate}>
                <Plus className="h-4 w-4" /> New {type} category
              </button>
            )}
          </>
        }
      />

      <Tabs
        tabs={[
          { key: "income", label: "Income categories" },
          { key: "expense", label: "Expense categories" },
        ]}
        active={type}
        onChange={(next) => setType(next)}
      />

      <Panel>
        <DataTable
          columns={columns}
          rows={visibleCategories}
          rowKey={(category) => category.id}
          caption={`${type === "income" ? "Income" : "Expense"} categories`}
          loading={loading}
          error={error}
          emptyLabel={`No ${type} categories yet. ${canManage ? "Create the first one to start classifying financial activity." : ""}`}
          defaultPageSize={DEFAULT_PAGE_SIZE}
          toolbar={
            <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
              <input
                className={inputClass}
                placeholder="Search code, name or description"
                value={search}
                onChange={(event) => setSearch(event.target.value)}
                aria-label="Search categories"
              />
              <select
                className={inputClass}
                value={activeFilter}
                onChange={(event) => setActiveFilter(event.target.value)}
                aria-label="Filter by status"
              >
                <option value="">All statuses</option>
                <option value="true">Active</option>
                <option value="false">Inactive</option>
              </select>
            </div>
          }
        />
      </Panel>

      <Panel>
        <p className="text-xs leading-relaxed text-[var(--color-text-secondary)]">
          A category classifies activity for reporting. It never reclassifies a historical receipt, and no category is seeded by the
          application: the list reflects the business&apos;s own structure.
        </p>
      </Panel>

      {showForm && (
        <Modal
          title={editing ? `Edit ${editing.name}` : `New ${type} category`}
          onClose={() => setShowForm(false)}
          footer={
            <div className="flex justify-end gap-2">
              <button type="button" className={buttonSecondary} onClick={() => setShowForm(false)} disabled={saving}>Cancel</button>
              <button type="button" className={buttonPrimary} onClick={() => void submitForm()} disabled={saving || !form.code.trim() || !form.name.trim()}>
                {saving && <Loader2 className="h-4 w-4 animate-spin" />} Save
              </button>
            </div>
          }
        >
          <div className="space-y-3">
            {formError && <ErrorBanner message={formError} />}
            <Field label="Code" hint="Upper-cased and unique within this category type.">
              <input className={inputClass} value={form.code} onChange={(event) => setForm({ ...form, code: event.target.value })} placeholder="RESTAURANT-SALES" />
            </Field>
            <Field label="Name">
              <input className={inputClass} value={form.name} onChange={(event) => setForm({ ...form, name: event.target.value })} placeholder="Restaurant sales" />
            </Field>
            <Field label="Description" hint="Optional. Shown in reports.">
              <input className={inputClass} value={form.description} onChange={(event) => setForm({ ...form, description: event.target.value })} />
            </Field>
            <p className="text-xs text-[var(--color-text-secondary)]">
              The category type cannot change after creation. Use a separate {type === "income" ? "expense" : "income"} category instead.
            </p>
          </div>
        </Modal>
      )}
    </div>
  );
}
