import { useEffect, useMemo, useState } from "react";
import { Loader2, Plus, RefreshCw, Search } from "lucide-react";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useToast } from "@/components/ui/useToast";
import { useCollection } from "@/hooks/useCollection";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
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
  humanize,
  inputClass,
  statusTone,
} from "@/components/finance/FinanceUi";
import ContractDetailModal from "@/components/contracts/ContractDetailModal";
import {
  contractsApi,
  type ContractRow,
  type ContractType,
  type OrganisationOption,
} from "@/lib/contracts";

const STATUSES = ["draft", "submitted", "approved", "active", "suspended", "expired", "terminated"];
const TYPES: ContractType[] = ["corporate", "school", "catering", "other"];

function isoDate(offsetDays = 0): string {
  const date = new Date();
  date.setDate(date.getDate() + offsetDays);
  return date.toISOString().slice(0, 10);
}

interface FormState {
  title: string;
  contract_type: ContractType;
  organisation_id: string;
  start_date: string;
  end_date: string;
  billing_frequency: string;
  price_basis: string;
  contract_value: string;
  payment_terms_days: string;
  payment_terms: string;
  description: string;
  service_scope: string;
  dietary_requirements: string;
  service_level_commitments: string;
  primary_contact_name: string;
  primary_contact_phone: string;
  primary_contact_email: string;
  location_label: string;
  location_address: string;
}

const emptyForm: FormState = {
  title: "",
  contract_type: "corporate",
  organisation_id: "",
  start_date: isoDate(0),
  end_date: "",
  billing_frequency: "monthly",
  price_basis: "per_meal",
  contract_value: "",
  payment_terms_days: "",
  payment_terms: "",
  description: "",
  service_scope: "",
  dietary_requirements: "",
  service_level_commitments: "",
  primary_contact_name: "",
  primary_contact_phone: "",
  primary_contact_email: "",
  location_label: "",
  location_address: "",
};

export default function AdminContractsPage() {
  const { user } = useAuth();
  const { success } = useToast();
  const canManage = hasAnyPermission(user?.permissions ?? [], ["contracts.manage"], user?.roles);
  const canApprove = hasAnyPermission(user?.permissions ?? [], ["contracts.approve"], user?.roles);
  const canAmend = hasAnyPermission(user?.permissions ?? [], ["contracts.amend"], user?.roles);
  const canGenerate = hasAnyPermission(user?.permissions ?? [], ["recurring_meals.generate"], user?.roles);

  // The whole contract register is read once into the browser cache; paging,
  // sorting, searching and filtering then happen in the browser, so the table
  // never reloads and never re-reads the database.
  const { rows: contracts, loading, error, merge, add, refresh } = useCollection<ContractRow>("/admin/contracts");
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState("");
  const [type, setType] = useState("");

  const [organisations, setOrganisations] = useState<OrganisationOption[]>([]);
  const [showForm, setShowForm] = useState(false);
  const [form, setForm] = useState<FormState>(emptyForm);
  const [formError, setFormError] = useState("");
  const [saving, setSaving] = useState(false);
  const [detailId, setDetailId] = useState<number | null>(null);

  useEffect(() => {
    if (!canManage) return;
    contractsApi.organisations()
      .then((response) => setOrganisations(response.data.data ?? []))
      .catch(() => setOrganisations([]));
  }, [canManage]);

  // The same fields the endpoint searched, matched against the cached rows.
  const visibleContracts = useMemo(() => {
    const term = search.trim().toLowerCase();
    return contracts.filter((contract) => {
      if (status && contract.status !== status) return false;
      if (type && contract.contract_type !== type) return false;
      if (!term) return true;
      return [
        contract.reference,
        contract.title,
        contract.contract_type,
        contract.status,
        contract.organisation.name,
        contract.organisation.reference,
      ].some((value) => (value ?? "").toLowerCase().includes(term));
    });
  }, [contracts, search, status, type]);

  /** Re-read one contract after the detail modal changed it, and patch that row. */
  const syncContractRow = async (id: number) => {
    try {
      const response = await contractsApi.show(id);
      const updated = response.data.data?.contract;
      if (updated) merge(updated.id, updated);
    } catch {
      // The modal reports its own failure; the row keeps its last known values.
    }
  };

  async function submitForm() {
    setSaving(true);
    setFormError("");
    try {
      const response = await contractsApi.create({
        title: form.title,
        contract_type: form.contract_type,
        organisation_id: Number(form.organisation_id),
        start_date: form.start_date,
        end_date: form.end_date || null,
        billing_frequency: form.billing_frequency,
        price_basis: form.price_basis,
        contract_value: form.contract_value ? Number(form.contract_value) : null,
        payment_terms_days: form.payment_terms_days ? Number(form.payment_terms_days) : null,
        payment_terms: form.payment_terms || null,
        description: form.description || null,
        service_scope: form.service_scope || null,
        dietary_requirements: form.dietary_requirements || null,
        service_level_commitments: form.service_level_commitments || null,
        primary_contact_name: form.primary_contact_name,
        primary_contact_phone: form.primary_contact_phone,
        primary_contact_email: form.primary_contact_email || null,
        locations: form.location_label
          ? [{ label: form.location_label, address: form.location_address || null, is_primary: true }]
          : [],
      });
      const created = response.data?.data as ContractRow | undefined;
      if (created) add(created);
      else void refresh();
      success("Contract created as a draft.");
      setShowForm(false);
      setForm(emptyForm);
    } catch (caught) {
      setFormError(apiMessage(caught, "The contract could not be created."));
    } finally {
      setSaving(false);
    }
  }

  // Every row is already cached, so each column sorts locally from the row
  // itself. The contract value stays visible and right aligned on every screen.
  const columns: DataTableColumn<ContractRow>[] = [
    {
      key: "contract",
      label: "Contract",
      cardTitle: true,
      sortValue: (row) => row.reference,
      sortType: "reference",
      render: (row) => (
        <>
          <div className="font-semibold text-[var(--color-text)]">{row.title}</div>
          <div className="text-xs text-[var(--color-text-secondary)]">
            {row.reference} · {row.plan_count} plan(s)
          </div>
        </>
      ),
    },
    {
      key: "organisation",
      label: "Organisation",
      sortValue: (row) => row.organisation.name,
      sortType: "text",
      render: (row) => row.organisation.name ?? "—",
    },
    {
      key: "type",
      label: "Type",
      hideBelow: "md",
      sortValue: (row) => humanize(row.contract_type),
      sortType: "text",
      render: (row) => humanize(row.contract_type),
    },
    {
      key: "duration",
      label: "Duration",
      hideBelow: "md",
      sortValue: (row) => row.start_date,
      sortType: "date",
      render: (row) => (
        <>
          <div>{formatDate(row.start_date)}</div>
          <div className="text-xs text-[var(--color-text-secondary)]">
            {row.end_date ? formatDate(row.end_date) : "open-ended"}
          </div>
        </>
      ),
    },
    {
      key: "status",
      label: "Status",
      sortValue: (row) => row.status,
      sortType: "status",
      render: (row) => <StatusPill label={humanize(row.status)} tone={statusTone(row.status)} />,
    },
    {
      key: "billing",
      label: "Billing",
      hideBelow: "lg",
      sortValue: (row) => humanize(row.billing_frequency),
      sortType: "text",
      render: (row) => humanize(row.billing_frequency),
    },
    {
      key: "next_service",
      label: "Next service",
      hideBelow: "lg",
      sortValue: (row) => row.next_scheduled_service,
      sortType: "date",
      render: (row) => (row.next_scheduled_service ? formatDate(row.next_scheduled_service) : "—"),
    },
    {
      key: "value",
      label: "Value",
      align: "right",
      sortValue: (row) => row.contract_value,
      sortType: "currency",
      render: (row) => (
        <span className="tabular-nums">
          {row.contract_value ? `${row.currency} ${Number(row.contract_value).toLocaleString()}` : "—"}
        </span>
      ),
    },
    {
      key: "actions",
      label: "Actions",
      cardActions: true,
      render: (row) => (
        <Tooltip label={`View contract ${row.reference}`}>
          <button type="button" className={buttonSecondary} onClick={() => setDetailId(row.id)}>
            View
          </button>
        </Tooltip>
      ),
    },
  ];

  return (
    <div className="space-y-4">
      <PageHeader
        title="Service Contracts"
        subtitle="Formal meal-service agreements with corporate organisations and schools."
        actions={
          <>
            <Tooltip label="Reload the contract register">
              <button type="button" className={buttonSecondary} onClick={() => void refresh()} disabled={loading}>
                <RefreshCw className="mr-1 h-4 w-4" /> Refresh
              </button>
            </Tooltip>
            {canManage && (
              <button type="button" className={buttonPrimary} onClick={() => { setForm(emptyForm); setFormError(""); setShowForm(true); }}>
                <Plus className="mr-1 h-4 w-4" /> New contract
              </button>
            )}
          </>
        }
      />

      <PolicyBanner
        title="How contracts behave in Phase 26"
        lines={[
          "A contract is a draft until it is submitted, approved and activated. The approver must not be the person who submitted it.",
          "Billing frequency and payment terms are recorded on the contract. Invoices are still raised through the existing commercial-document workflow; Phase 26 never charges a customer automatically.",
        ]}
        tone="info"
      />

      <Panel>
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <Field label="Search">
            <div className="relative">
              <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--color-text-secondary)]" />
              <input
                className={`${inputClass} pl-9`}
                placeholder="Reference, title or organisation"
                value={search}
                onChange={(event) => setSearch(event.target.value)}
              />
            </div>
          </Field>
          <Field label="Status">
            <select className={inputClass} value={status} onChange={(event) => setStatus(event.target.value)}>
              <option value="">All statuses</option>
              {STATUSES.map((value) => <option key={value} value={value}>{humanize(value)}</option>)}
            </select>
          </Field>
          <Field label="Contract type">
            <select className={inputClass} value={type} onChange={(event) => setType(event.target.value)}>
              <option value="">All types</option>
              {TYPES.map((value) => <option key={value} value={value}>{humanize(value)}</option>)}
            </select>
          </Field>
        </div>
      </Panel>

      {error && <ErrorBanner message={error} />}

      {!error && (
        <Panel>
          <DataTable
            columns={columns}
            rows={visibleContracts}
            rowKey={(row) => row.id}
            caption="Service contracts"
            loading={loading}
            emptyLabel="No contract matches these filters."
          />
        </Panel>
      )}

      {showForm && (
        <Modal
          title="New service contract"
          onClose={() => setShowForm(false)}
          wide
          footer={
            <>
              <button type="button" className={buttonSecondary} onClick={() => setShowForm(false)}>Cancel</button>
              <button type="button" className={buttonPrimary} disabled={saving} onClick={() => void submitForm()}>
                {saving && <Loader2 className="mr-1 h-4 w-4 animate-spin" />} Create draft
              </button>
            </>
          }
        >
          <div className="grid gap-3 sm:grid-cols-2">
            <Field label="Contract title">
              <input className={inputClass} value={form.title} onChange={(event) => setForm({ ...form, title: event.target.value })} />
            </Field>
            <Field label="Contract type">
              <select className={inputClass} value={form.contract_type} onChange={(event) => setForm({ ...form, contract_type: event.target.value as ContractType })}>
                {TYPES.map((value) => <option key={value} value={value}>{humanize(value)}</option>)}
              </select>
            </Field>
            <Field label="Organisation">
              <select className={inputClass} value={form.organisation_id} onChange={(event) => setForm({ ...form, organisation_id: event.target.value })}>
                <option value="">Select an organisation</option>
                {organisations.map((organisation) => (
                  <option key={organisation.id} value={organisation.id}>{organisation.name} · {humanize(organisation.type)}</option>
                ))}
              </select>
            </Field>
            <Field label="Start date">
              <input className={inputClass} type="date" value={form.start_date} onChange={(event) => setForm({ ...form, start_date: event.target.value })} />
            </Field>
            <Field label="End date" hint="Leave blank for an open-ended agreement.">
              <input className={inputClass} type="date" value={form.end_date} onChange={(event) => setForm({ ...form, end_date: event.target.value })} />
            </Field>
            <Field label="Billing frequency">
              <select className={inputClass} value={form.billing_frequency} onChange={(event) => setForm({ ...form, billing_frequency: event.target.value })}>
                <option value="per_occurrence">Per service occurrence</option>
                <option value="weekly">Weekly</option>
                <option value="monthly">Monthly</option>
              </select>
            </Field>
            <Field label="Price basis">
              <select className={inputClass} value={form.price_basis} onChange={(event) => setForm({ ...form, price_basis: event.target.value })}>
                <option value="per_meal">Per meal</option>
                <option value="per_person">Per person</option>
              </select>
            </Field>
            <Field label="Contract value (GHS)" hint="Optional agreed total for the term.">
              <input className={inputClass} type="number" min="0" step="0.01" value={form.contract_value} onChange={(event) => setForm({ ...form, contract_value: event.target.value })} />
            </Field>
            <Field label="Payment terms (days)">
              <input className={inputClass} type="number" min="0" max="365" value={form.payment_terms_days} onChange={(event) => setForm({ ...form, payment_terms_days: event.target.value })} />
            </Field>
            <Field label="Primary contact name">
              <input className={inputClass} value={form.primary_contact_name} onChange={(event) => setForm({ ...form, primary_contact_name: event.target.value })} />
            </Field>
            <Field label="Primary contact phone">
              <input className={inputClass} value={form.primary_contact_phone} onChange={(event) => setForm({ ...form, primary_contact_phone: event.target.value })} />
            </Field>
            <Field label="Primary contact email">
              <input className={inputClass} type="email" value={form.primary_contact_email} onChange={(event) => setForm({ ...form, primary_contact_email: event.target.value })} />
            </Field>
            <Field label="Service location label">
              <input className={inputClass} placeholder="Head office" value={form.location_label} onChange={(event) => setForm({ ...form, location_label: event.target.value })} />
            </Field>
            <Field label="Service location address">
              <input className={inputClass} value={form.location_address} onChange={(event) => setForm({ ...form, location_address: event.target.value })} />
            </Field>
            <Field label="Service scope">
              <textarea className={inputClass} rows={2} value={form.service_scope} onChange={(event) => setForm({ ...form, service_scope: event.target.value })} />
            </Field>
            <Field label="Payment terms notes">
              <textarea className={inputClass} rows={2} value={form.payment_terms} onChange={(event) => setForm({ ...form, payment_terms: event.target.value })} />
            </Field>
            <Field label="Dietary requirements">
              <textarea className={inputClass} rows={2} value={form.dietary_requirements} onChange={(event) => setForm({ ...form, dietary_requirements: event.target.value })} />
            </Field>
            <Field label="Service-level commitments">
              <textarea className={inputClass} rows={2} value={form.service_level_commitments} onChange={(event) => setForm({ ...form, service_level_commitments: event.target.value })} />
            </Field>
            <Field label="Description">
              <textarea className={inputClass} rows={2} value={form.description} onChange={(event) => setForm({ ...form, description: event.target.value })} />
            </Field>
          </div>
          {formError && <div className="mt-3"><ErrorBanner message={formError} /></div>}
        </Modal>
      )}

      {detailId !== null && (
        <ContractDetailModal
          contractId={detailId}
          canManage={canManage}
          canApprove={canApprove}
          canAmend={canAmend}
          canGenerate={canGenerate}
          onClose={() => setDetailId(null)}
          onChanged={() => { if (detailId !== null) void syncContractRow(detailId); }}
        />
      )}
    </div>
  );
}
