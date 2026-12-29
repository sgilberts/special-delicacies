import { useCallback, useEffect, useState } from "react";
import { Loader2, Pencil, Plus, Power, RefreshCw } from "lucide-react";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useToast } from "@/components/ui/useToast";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { DEFAULT_PAGE_SIZE, serverSortParams, type PageSizeOption, type SortState } from "@/lib/tableModel";
import {
  ErrorBanner,
  Field,
  Modal,
  PageHeader,
  Panel,
  PolicyBanner,
  StatusPill,
  apiMessage,
  buttonPrimary,
  buttonSecondary,
  formatDate,
  inputClass,
} from "@/components/finance/FinanceUi";
import { financeApi, type CostCentre, type FinanceMeta } from "@/lib/finance";

interface FormState {
  code: string;
  name: string;
  description: string;
}

const emptyForm: FormState = { code: "", name: "", description: "" };

export default function AdminCostCentresPage() {
  const { user } = useAuth();
  const { success, error: toastError } = useToast();
  const confirm = useConfirm();
  const canManage = hasAnyPermission(user?.permissions ?? [], ["financials.cost_centres.manage"], user?.roles);

  const [rows, setRows] = useState<CostCentre[]>([]);
  const [meta, setMeta] = useState<FinanceMeta | null>(null);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState<PageSizeOption>(DEFAULT_PAGE_SIZE);
  const [sort, setSort] = useState<SortState>(null);
  const [search, setSearch] = useState("");
  const [activeFilter, setActiveFilter] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [saving, setSaving] = useState(false);

  const [editing, setEditing] = useState<CostCentre | null>(null);
  const [showForm, setShowForm] = useState(false);
  const [form, setForm] = useState<FormState>(emptyForm);
  const [formError, setFormError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await financeApi.costCentres.list({ page, search: search || undefined, active: activeFilter || undefined, per_page: pageSize, ...serverSortParams(sort) });
      setRows(response.data.data ?? []);
      setMeta(response.data.meta ?? null);
    } catch (caught) {
      setError(apiMessage(caught, "Cost centres could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [page, search, activeFilter, pageSize, sort]);

  useEffect(() => {
    void load();
  }, [load]);

  async function submitForm() {
    setSaving(true);
    setFormError("");
    try {
      const payload = { code: form.code, name: form.name, description: form.description || null };
      if (editing) {
        await financeApi.costCentres.update(editing.id, payload);
        success("Cost centre updated.");
      } else {
        await financeApi.costCentres.create(payload);
        success("Cost centre created.");
      }
      setShowForm(false);
      await load();
    } catch (caught) {
      setFormError(apiMessage(caught, "The cost centre could not be saved."));
    } finally {
      setSaving(false);
    }
  }

  async function toggleActive(centre: CostCentre) {
    const next = !centre.is_active;
    const confirmed = await confirm({
      title: next ? "Activate cost centre?" : "Deactivate cost centre?",
      message: next ? `${centre.name} becomes available again.` : `${centre.name} is deactivated. It is not deleted and its history is preserved.`,
      confirmLabel: next ? "Activate" : "Deactivate",
      tone: next ? "primary" : "danger",
    });
    if (!confirmed) return;

    try {
      await financeApi.costCentres.setActive(centre.id, { is_active: next, reason: next ? "Reactivated" : "No longer used" });
      success(next ? "Cost centre activated." : "Cost centre deactivated.");
      await load();
    } catch (caught) {
      toastError(apiMessage(caught, "The cost centre could not be updated."));
    }
  }

  // Each sortable key is one the API whitelists, so a header orders the whole
  // register and not just this page.
  const columns: DataTableColumn<CostCentre>[] = [
    {
      key: "code",
      label: "Code",
      sortValue: (centre) => centre.code,
      sortType: "reference",
      render: (centre) => <span className="font-mono text-xs">{centre.code}</span>,
    },
    {
      key: "name",
      label: "Name",
      cardTitle: true,
      sortValue: (centre) => centre.name,
      sortType: "text",
      render: (centre) => centre.name,
    },
    {
      key: "description",
      label: "Description",
      hideBelow: "md",
      sortValue: (centre) => centre.description,
      sortType: "text",
      render: (centre) => centre.description ?? "—",
    },
    {
      key: "status",
      label: "Status",
      sortValue: (centre) => (centre.is_active ? "Active" : "Inactive"),
      sortType: "status",
      render: (centre) => (
        <StatusPill label={centre.is_active ? "Active" : "Inactive"} tone={centre.is_active ? "success" : "neutral"} />
      ),
    },
    {
      key: "updated_at",
      label: "Updated",
      hideBelow: "sm",
      sortValue: (centre) => centre.updated_at,
      sortType: "date",
      render: (centre) => formatDate(centre.updated_at),
    },
    {
      key: "actions",
      label: "Actions",
      align: "right",
      cardActions: true,
      render: (centre) =>
        canManage ? (
          <div className="flex justify-end gap-2">
            <Tooltip label={`Edit ${centre.name}`}>
              <button
                type="button"
                className={buttonSecondary}
                onClick={() => { setEditing(centre); setForm({ code: centre.code, name: centre.name, description: centre.description ?? "" }); setFormError(""); setShowForm(true); }}
                aria-label={`Edit ${centre.name}`}
              >
                <Pencil className="h-4 w-4" />
              </button>
            </Tooltip>
            <Tooltip label={`${centre.is_active ? "Deactivate" : "Activate"} ${centre.name}`}>
              <button
                type="button"
                className={buttonSecondary}
                onClick={() => void toggleActive(centre)}
                aria-label={`${centre.is_active ? "Deactivate" : "Activate"} ${centre.name}`}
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
        title="Cost Centres"
        subtitle="The business's cost-centre structure. Phase 25 records the structure only."
        actions={
          <>
            <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading}>
              {loading ? <Loader2 className="h-4 w-4 animate-spin" /> : <RefreshCw className="h-4 w-4" />} Refresh
            </button>
            {canManage && (
              <button type="button" className={buttonPrimary} onClick={() => { setEditing(null); setForm(emptyForm); setFormError(""); setShowForm(true); }}>
                <Plus className="h-4 w-4" /> New cost centre
              </button>
            )}
          </>
        }
      />

      <PolicyBanner
        tone="info"
        title="No cost centre is created automatically and nothing is attributed yet"
        lines={[
          "The application seeds no cost centres: the list below is the owner's own structure.",
          "No income or expense is attributed to a cost centre, because that needs an approved attribution rule (decision D25-12).",
          "Historical transactions are never reallocated.",
        ]}
      />

      <Panel>
        <DataTable
          columns={columns}
          rows={rows}
          rowKey={(centre) => centre.id}
          caption="Cost centres"
          loading={loading}
          error={error}
          emptyLabel="No cost centres defined yet."
          defaultPageSize={DEFAULT_PAGE_SIZE}
          toolbar={
            <div className="flex flex-col gap-2 sm:flex-row">
              <input
                className={inputClass}
                placeholder="Search code, name or description"
                value={search}
                onChange={(event) => { setSearch(event.target.value); setPage(1); }}
                aria-label="Search cost centres"
              />
              <select
                className={inputClass}
                value={activeFilter}
                onChange={(event) => { setActiveFilter(event.target.value); setPage(1); }}
                aria-label="Filter by status"
              >
                <option value="">All statuses</option>
                <option value="true">Active</option>
                <option value="false">Inactive</option>
              </select>
            </div>
          }
          server={{
            page,
            pageCount: meta?.last_page ?? 1,
            total: meta?.total ?? rows.length,
            pageSize,
            sort,
            onPage: setPage,
            onPageSizeChange: (size) => { setPageSize(size); setPage(1); },
            onSort: (next) => { setSort(next); setPage(1); },
            busy: loading,
          }}
        />
      </Panel>

      {showForm && (
        <Modal
          title={editing ? `Edit ${editing.name}` : "New cost centre"}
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
            <Field label="Code" hint="Upper-cased and unique.">
              <input className={inputClass} value={form.code} onChange={(event) => setForm({ ...form, code: event.target.value })} placeholder="KITCHEN" />
            </Field>
            <Field label="Name">
              <input className={inputClass} value={form.name} onChange={(event) => setForm({ ...form, name: event.target.value })} placeholder="Kitchen" />
            </Field>
            <Field label="Description" hint="Optional.">
              <input className={inputClass} value={form.description} onChange={(event) => setForm({ ...form, description: event.target.value })} />
            </Field>
          </div>
        </Modal>
      )}
    </div>
  );
}
