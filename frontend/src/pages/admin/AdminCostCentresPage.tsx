import { useCallback, useEffect, useState } from "react";
import { Loader2, Pencil, Plus, Power, RefreshCw } from "lucide-react";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useToast } from "@/components/ui/useToast";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import {
  EmptyState,
  ErrorBanner,
  Field,
  LoadingState,
  Modal,
  PageHeader,
  Pager,
  Panel,
  PolicyBanner,
  StatusPill,
  TableShell,
  Td,
  Th,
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
      const response = await financeApi.costCentres.list({ page, search: search || undefined, active: activeFilter || undefined, per_page: 25 });
      setRows(response.data.data ?? []);
      setMeta(response.data.meta ?? null);
    } catch (caught) {
      setError(apiMessage(caught, "Cost centres could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [page, search, activeFilter]);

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
        <div className="mb-3 flex flex-col gap-2 sm:flex-row">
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

        {error && <ErrorBanner message={error} />}

        {loading && rows.length === 0 ? (
          <LoadingState label="Loading cost centres…" />
        ) : rows.length === 0 ? (
          <EmptyState message="No cost centres defined yet." />
        ) : (
          <TableShell>
            <thead>
              <tr>
                <Th>Code</Th>
                <Th>Name</Th>
                <Th className="hidden md:table-cell">Description</Th>
                <Th>Status</Th>
                <Th className="hidden sm:table-cell">Updated</Th>
                <Th />
              </tr>
            </thead>
            <tbody>
              {rows.map((centre) => (
                <tr key={centre.id}>
                  <Td><span className="font-mono text-xs">{centre.code}</span></Td>
                  <Td>{centre.name}</Td>
                  <Td className="hidden md:table-cell">{centre.description ?? "—"}</Td>
                  <Td><StatusPill label={centre.is_active ? "Active" : "Inactive"} tone={centre.is_active ? "success" : "neutral"} /></Td>
                  <Td className="hidden sm:table-cell">{formatDate(centre.updated_at)}</Td>
                  <Td>
                    {canManage && (
                      <div className="flex justify-end gap-2">
                        <button type="button" className={buttonSecondary} onClick={() => { setEditing(centre); setForm({ code: centre.code, name: centre.name, description: centre.description ?? "" }); setFormError(""); setShowForm(true); }} aria-label={`Edit ${centre.name}`}>
                          <Pencil className="h-4 w-4" />
                        </button>
                        <button type="button" className={buttonSecondary} onClick={() => void toggleActive(centre)} aria-label={`${centre.is_active ? "Deactivate" : "Activate"} ${centre.name}`}>
                          <Power className="h-4 w-4" />
                        </button>
                      </div>
                    )}
                  </Td>
                </tr>
              ))}
            </tbody>
          </TableShell>
        )}

        <Pager meta={meta} onPage={setPage} />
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
