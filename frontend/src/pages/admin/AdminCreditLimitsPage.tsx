import { useCallback, useEffect, useState } from "react";
import { Loader2, Plus, RefreshCw } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useToast } from "@/components/ui/useToast";
import { usePrompt } from "@/components/ui/ConfirmDialog";
import {
  Definitions,
  EmptyState,
  ErrorBanner,
  Field,
  Figure,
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
  buttonDanger,
  buttonPrimary,
  buttonSecondary,
  formatDate,
  formatMoney,
  humanize,
  inputClass,
  statusTone,
} from "@/components/finance/FinanceUi";
import { financeApi, type CreditLimit, type CreditLimitEvent, type FinanceMeta } from "@/lib/finance";

interface PayerOption {
  id: number;
  name: string;
}

interface LimitForm {
  payer_type: "customer" | "organisation";
  payer_id: string;
  currency: string;
  limit_amount: string;
  effective_date: string;
  expiry_date: string;
  reason: string;
}

const emptyForm: LimitForm = {
  payer_type: "customer",
  payer_id: "",
  currency: "GHS",
  limit_amount: "",
  effective_date: "",
  expiry_date: "",
  reason: "",
};

export default function AdminCreditLimitsPage() {
  const { user } = useAuth();
  const { success, error: toastError } = useToast();
  const prompt = usePrompt();
  const permissions = user?.permissions ?? [];

  const canSet = hasAnyPermission(permissions, ["financials.credit_limits.set"], user?.roles);
  const canApprove = hasAnyPermission(permissions, ["financials.credit_limits.approve"], user?.roles);

  const [rows, setRows] = useState<CreditLimit[]>([]);
  const [meta, setMeta] = useState<FinanceMeta | null>(null);
  const [page, setPage] = useState(1);
  const [statusFilter, setStatusFilter] = useState("");
  const [search, setSearch] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [enforcement, setEnforcement] = useState<{ enabled: boolean; policy: string } | null>(null);

  const [showForm, setShowForm] = useState(false);
  const [form, setForm] = useState<LimitForm>(emptyForm);
  const [formError, setFormError] = useState("");
  const [saving, setSaving] = useState(false);

  const [customers, setCustomers] = useState<PayerOption[]>([]);
  const [organisations, setOrganisations] = useState<PayerOption[]>([]);

  const [detail, setDetail] = useState<{ limit: CreditLimit; events: CreditLimitEvent[]; prepaid_credit: { amount: string; currency: string } | null; definitions: Record<string, string> } | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await financeApi.creditLimits.list({ page, per_page: 20, status: statusFilter || undefined, search: search || undefined });
      setRows(response.data.data ?? []);
      setMeta(response.data.meta ?? null);
      setEnforcement(response.data.enforcement ?? null);
    } catch (caught) {
      setError(apiMessage(caught, "Credit limits could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [page, statusFilter, search]);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    if (!showForm) return;
    void (async () => {
      try {
        const [customerResponse, organisationResponse] = await Promise.all([
          api.get("/admin/customers", { params: { per_page: 100 } }),
          api.get("/admin/organisations", { params: { per_page: 100 } }),
        ]);
        setCustomers((customerResponse.data.data ?? []).map((row: { id: number; name: string }) => ({ id: row.id, name: row.name })));
        setOrganisations((organisationResponse.data.data ?? []).map((row: { id: number; name: string }) => ({ id: row.id, name: row.name })));
      } catch {
        setCustomers([]);
        setOrganisations([]);
      }
    })();
  }, [showForm]);

  async function submitForm() {
    setSaving(true);
    setFormError("");
    try {
      const payload = {
        customer_id: form.payer_type === "customer" ? Number(form.payer_id) : null,
        organisation_id: form.payer_type === "organisation" ? Number(form.payer_id) : null,
        currency: form.currency || "GHS",
        limit_amount: form.limit_amount,
        effective_date: form.effective_date || null,
        expiry_date: form.expiry_date || null,
        reason: form.reason || null,
      };
      await financeApi.creditLimits.create(payload);
      success("Credit limit proposed. It needs independent approval before it applies.");
      setShowForm(false);
      setForm(emptyForm);
      await load();
    } catch (caught) {
      setFormError(apiMessage(caught, "The credit limit could not be proposed."));
    } finally {
      setSaving(false);
    }
  }

  async function act(limit: CreditLimit, action: "approve" | "reject" | "suspend" | "remove") {
    const reason = await prompt({
      title: `${humanize(action)} credit limit`,
      message: `${limit.payer ?? "This payer"} · ${formatMoney(limit.limit_amount, limit.currency)}. The reason is recorded in the audit history.`,
      label: "Reason",
      confirmLabel: humanize(action),
      tone: action === "approve" ? "primary" : "danger",
    });
    if (reason === null) return;

    try {
      if (action === "approve") await financeApi.creditLimits.approve(limit.id, { reason });
      if (action === "reject") await financeApi.creditLimits.reject(limit.id, { reason });
      if (action === "suspend") await financeApi.creditLimits.suspend(limit.id, { reason });
      if (action === "remove") await financeApi.creditLimits.remove(limit.id, { reason });
      success(`Credit limit ${humanize(action).toLowerCase()}d.`);
      await load();
    } catch (caught) {
      toastError(apiMessage(caught, "The credit limit could not be updated."));
    }
  }

  async function openDetail(id: number) {
    try {
      const response = await financeApi.creditLimits.show(id);
      setDetail(response.data.data);
    } catch (caught) {
      toastError(apiMessage(caught, "The credit limit detail could not be loaded."));
    }
  }

  const payerOptions = form.payer_type === "customer" ? customers : organisations;

  return (
    <div className="space-y-4">
      <PageHeader
        title="Customer Credit Limits"
        subtitle="An approved ceiling on outstanding exposure. It is not prepaid credit and it never reduces an invoice balance."
        actions={
          <>
            <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading}>
              {loading ? <Loader2 className="h-4 w-4 animate-spin" /> : <RefreshCw className="h-4 w-4" />} Refresh
            </button>
            {canSet && (
              <button type="button" className={buttonPrimary} onClick={() => { setForm(emptyForm); setFormError(""); setShowForm(true); }}>
                <Plus className="h-4 w-4" /> Propose limit
              </button>
            )}
          </>
        }
      />

      {enforcement && (
        <PolicyBanner
          tone={enforcement.enabled ? "info" : "warning"}
          title={enforcement.enabled ? "Credit limits are enforced" : "Credit limits are recorded and reported only"}
          lines={[
            enforcement.policy,
            "Prepaid credit (money the customer already holds) is reported separately and is never netted against a limit or an invoice balance.",
            "The person who proposes a limit cannot approve it.",
          ]}
        />
      )}

      {error && <ErrorBanner message={error} />}

      <Panel>
        <div className="mb-3 grid gap-2 sm:grid-cols-2">
          <input
            className={inputClass}
            placeholder="Search customer or organisation"
            value={search}
            onChange={(event) => { setSearch(event.target.value); setPage(1); }}
            aria-label="Search credit limits"
          />
          <select
            className={inputClass}
            value={statusFilter}
            onChange={(event) => { setStatusFilter(event.target.value); setPage(1); }}
            aria-label="Filter by status"
          >
            <option value="">All statuses</option>
            <option value="pending">Pending decision</option>
            <option value="approved">Approved</option>
            <option value="suspended">Suspended</option>
            <option value="rejected">Rejected</option>
            <option value="removed">Removed</option>
          </select>
        </div>

        {loading && rows.length === 0 ? (
          <LoadingState label="Loading credit limits…" />
        ) : rows.length === 0 ? (
          <EmptyState message="No credit limits recorded yet." />
        ) : (
          <TableShell>
            <thead>
              <tr>
                <Th>Payer</Th>
                <Th>Type</Th>
                <Th className="text-right">Limit</Th>
                <Th className="text-right">Exposure</Th>
                <Th className="hidden md:table-cell text-right">Available</Th>
                <Th>Status</Th>
                <Th className="hidden lg:table-cell">Proposed by</Th>
                <Th />
              </tr>
            </thead>
            <tbody>
              {rows.map((limit) => (
                <tr key={limit.id}>
                  <Td>
                    <button type="button" className="text-left font-semibold text-[var(--color-text)] underline-offset-2 hover:underline" onClick={() => void openDetail(limit.id)}>
                      {limit.payer ?? `#${limit.customer_id ?? limit.organisation_id}`}
                    </button>
                  </Td>
                  <Td>{humanize(limit.payer_type)}</Td>
                  <Td className="text-right">{formatMoney(limit.limit_amount, limit.currency)}</Td>
                  <Td className="text-right">{formatMoney(limit.exposure, limit.currency)}</Td>
                  <Td className="hidden md:table-cell text-right">{formatMoney(limit.available_credit, limit.currency)}</Td>
                  <Td><StatusPill label={humanize(limit.status)} tone={statusTone(limit.status)} /></Td>
                  <Td className="hidden lg:table-cell">{limit.proposed_by ?? "—"}</Td>
                  <Td>
                    <div className="flex justify-end gap-2">
                      {canApprove && limit.status === "pending" && (
                        <>
                          <button type="button" className={buttonPrimary} onClick={() => void act(limit, "approve")}>Approve</button>
                          <button type="button" className={buttonDanger} onClick={() => void act(limit, "reject")}>Reject</button>
                        </>
                      )}
                      {canApprove && limit.status === "approved" && (
                        <>
                          <button type="button" className={buttonSecondary} onClick={() => void act(limit, "suspend")}>Suspend</button>
                          <button type="button" className={buttonDanger} onClick={() => void act(limit, "remove")}>Remove</button>
                        </>
                      )}
                      {canApprove && limit.status === "suspended" && (
                        <button type="button" className={buttonDanger} onClick={() => void act(limit, "remove")}>Remove</button>
                      )}
                    </div>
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
          title="Propose a credit limit"
          onClose={() => setShowForm(false)}
          footer={
            <div className="flex justify-end gap-2">
              <button type="button" className={buttonSecondary} onClick={() => setShowForm(false)} disabled={saving}>Cancel</button>
              <button type="button" className={buttonPrimary} onClick={() => void submitForm()} disabled={saving || !form.payer_id || !form.limit_amount}>
                {saving && <Loader2 className="h-4 w-4 animate-spin" />} Propose
              </button>
            </div>
          }
        >
          <div className="space-y-3">
            {formError && <ErrorBanner message={formError} />}
            <Field label="Payer type">
              <select className={inputClass} value={form.payer_type} onChange={(event) => setForm({ ...form, payer_type: event.target.value as "customer" | "organisation", payer_id: "" })}>
                <option value="customer">Customer</option>
                <option value="organisation">Organisation</option>
              </select>
            </Field>
            <Field label={form.payer_type === "customer" ? "Customer" : "Organisation"}>
              <select className={inputClass} value={form.payer_id} onChange={(event) => setForm({ ...form, payer_id: event.target.value })}>
                <option value="">Select…</option>
                {payerOptions.map((option) => (
                  <option key={option.id} value={option.id}>{option.name}</option>
                ))}
              </select>
            </Field>
            <div className="grid gap-3 sm:grid-cols-2">
              <Field label="Limit amount">
                <input className={inputClass} inputMode="decimal" value={form.limit_amount} onChange={(event) => setForm({ ...form, limit_amount: event.target.value })} placeholder="0.00" />
              </Field>
              <Field label="Currency">
                <input className={inputClass} value={form.currency} maxLength={3} onChange={(event) => setForm({ ...form, currency: event.target.value.toUpperCase() })} />
              </Field>
              <Field label="Effective date" hint="Defaults to today.">
                <input type="date" className={inputClass} value={form.effective_date} onChange={(event) => setForm({ ...form, effective_date: event.target.value })} />
              </Field>
              <Field label="Expiry date" hint="Optional.">
                <input type="date" className={inputClass} value={form.expiry_date} onChange={(event) => setForm({ ...form, expiry_date: event.target.value })} />
              </Field>
            </div>
            <Field label="Reason">
              <input className={inputClass} value={form.reason} onChange={(event) => setForm({ ...form, reason: event.target.value })} placeholder="Trading terms approved by the owner" />
            </Field>
            <p className="text-xs text-[var(--color-text-secondary)]">
              The proposal stays pending until a different user with approval permission decides it.
            </p>
          </div>
        </Modal>
      )}

      {detail && (
        <Modal title={`Credit limit · ${detail.limit.payer ?? ""}`} onClose={() => setDetail(null)} wide>
          <div className="space-y-4">
            <div className="grid gap-2 sm:grid-cols-4">
              <Figure label="Approved limit" value={formatMoney(detail.limit.limit_amount, detail.limit.currency)} hint={humanize(detail.limit.status)} />
              <Figure label="Exposure" value={formatMoney(detail.limit.exposure, detail.limit.currency)} />
              <Figure label="Available" value={formatMoney(detail.limit.available_credit, detail.limit.currency)} />
              <Figure label="Prepaid credit" value={detail.prepaid_credit ? formatMoney(detail.prepaid_credit.amount, detail.prepaid_credit.currency) : "—"} hint="Reported separately" />
            </div>

            <div className="grid gap-2 sm:grid-cols-3 text-sm">
              <Field label="Effective"><p>{formatDate(detail.limit.effective_date)}</p></Field>
              <Field label="Expires"><p>{formatDate(detail.limit.expiry_date)}</p></Field>
              <Field label="Decision"><p>{detail.limit.decided_by ?? "Awaiting decision"}</p></Field>
            </div>

            <div>
              <h3 className="text-sm font-semibold text-[var(--color-text)]">History</h3>
              <TableShell>
                <thead>
                  <tr>
                    <Th>Action</Th>
                    <Th>From → to</Th>
                    <Th className="text-right">Amount</Th>
                    <Th className="hidden sm:table-cell">By</Th>
                    <Th>When</Th>
                  </tr>
                </thead>
                <tbody>
                  {detail.events.map((event) => (
                    <tr key={event.id}>
                      <Td>{humanize(event.action)}</Td>
                      <Td>{humanize(event.from_status ?? "—")} → {humanize(event.to_status ?? "—")}</Td>
                      <Td className="text-right">{event.limit_amount ? formatMoney(event.limit_amount, detail.limit.currency) : "—"}</Td>
                      <Td className="hidden sm:table-cell">{event.user ?? "—"}</Td>
                      <Td>{formatDate(event.created_at)}</Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
              {detail.events.some((event) => event.reason) && (
                <ul className="mt-2 space-y-1 text-xs text-[var(--color-text-secondary)]">
                  {detail.events.filter((event) => event.reason).map((event) => (
                    <li key={`reason-${event.id}`}>{humanize(event.action)}: {event.reason}</li>
                  ))}
                </ul>
              )}
            </div>

            <Definitions definitions={detail.definitions} />
          </div>
        </Modal>
      )}
    </div>
  );
}
