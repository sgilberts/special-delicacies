import { useCallback, useEffect, useState } from "react";
import { Loader2, Play, RefreshCw, Search } from "lucide-react";
import {
  EmptyState,
  ErrorBanner,
  Field,
  LoadingState,
  Modal,
  Panel,
  StatusPill,
  apiMessage,
  buttonPrimary,
  buttonSecondary,
  formatDate,
  formatMoney,
  humanize,
  inputClass,
  statusTone,
} from "@/components/finance/FinanceUi";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { contractsApi, occurrencesApi, plansApi, type ContractDetail, type ContractOccurrence, type ContractPlan } from "@/lib/contracts";
import { DEFAULT_PAGE_SIZE, serverSortParams, type PageSizeOption, type SortState } from "@/lib/tableModel";
import type { PaginationMeta } from "@/types/api";

const WEEKDAYS = [
  { value: 1, label: "Mon" },
  { value: 2, label: "Tue" },
  { value: 3, label: "Wed" },
  { value: 4, label: "Thu" },
  { value: 5, label: "Fri" },
  { value: 6, label: "Sat" },
  { value: 7, label: "Sun" },
];

// The occurrence register is paged by the API, so a contract with a long
// schedule keeps every occurrence reachable. Each sort key is one the endpoint
// whitelists; the columns without one stay unsortable.
const occurrenceColumns: DataTableColumn<ContractOccurrence>[] = [
  { key: "service_date", label: "Date", cardTitle: true, sortValue: (occurrence) => occurrence.service_date, sortType: "date", render: (occurrence) => formatDate(occurrence.service_date) },
  {
    key: "meal",
    label: "Meal",
    sortValue: (occurrence) => humanize(occurrence.meal_type),
    sortType: "text",
    render: (occurrence) => <>{humanize(occurrence.meal_type)}<div className="text-xs text-[var(--color-text-secondary)]">{occurrence.menu_name}</div></>,
  },
  { key: "location", label: "Location", hideBelow: "md", render: (occurrence) => occurrence.location ?? "—" },
  { key: "planned", label: "Planned", align: "right", sortValue: (occurrence) => occurrence.planned_quantity, sortType: "number", render: (occurrence) => occurrence.planned_quantity },
  { key: "confirmed", label: "Confirmed", align: "right", sortValue: (occurrence) => occurrence.confirmed_quantity, sortType: "number", render: (occurrence) => occurrence.confirmed_quantity ?? "—" },
  {
    key: "generation",
    label: "Generation",
    sortValue: (occurrence) => humanize(occurrence.operational_status),
    sortType: "status",
    render: (occurrence) => <StatusPill label={humanize(occurrence.operational_status)} tone={statusTone(occurrence.operational_status)} />,
  },
  { key: "order", label: "Order", hideBelow: "md", render: (occurrence) => occurrence.order?.order_number ?? "—" },
];

const MEAL_TYPES = ["breakfast", "lunch", "dinner", "snack", "other"];
const FREQUENCIES = ["daily", "weekdays", "weekly", "monthly", "explicit_dates"];

function isoDate(offsetDays = 0): string {
  const date = new Date();
  date.setDate(date.getDate() + offsetDays);
  return date.toISOString().slice(0, 10);
}

interface PlanFormState {
  name: string;
  meal_type: string;
  menu_name: string;
  unit_price: string;
  default_quantity: string;
  min_quantity: string;
  max_quantity: string;
  frequency: string;
  service_days: number[];
  start_date: string;
  end_date: string;
  confirmation_cutoff_hours: string;
  service_contract_location_id: string;
}

const emptyPlan: PlanFormState = {
  name: "",
  meal_type: "lunch",
  menu_name: "",
  unit_price: "",
  default_quantity: "",
  min_quantity: "",
  max_quantity: "",
  frequency: "weekly",
  service_days: [1, 2, 3, 4, 5],
  start_date: isoDate(1),
  end_date: "",
  confirmation_cutoff_hours: "48",
  service_contract_location_id: "",
};

export default function ContractDetailModal({
  contractId,
  canManage,
  canApprove,
  canAmend,
  canGenerate,
  onClose,
  onChanged,
}: {
  contractId: number;
  canManage: boolean;
  canApprove: boolean;
  canAmend: boolean;
  canGenerate: boolean;
  onClose: () => void;
  onChanged: () => void;
}) {
  const [detail, setDetail] = useState<ContractDetail | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState("");
  const [reasonPrompt, setReasonPrompt] = useState<{ action: "suspend" | "terminate"; value: string } | null>(null);
  const [renewOpen, setRenewOpen] = useState(false);
  const [renewDates, setRenewDates] = useState({ start_date: isoDate(1), end_date: "" });
  const [planForm, setPlanForm] = useState<PlanFormState | null>(null);
  const [planError, setPlanError] = useState("");
  const [window_, setWindow] = useState({ from: isoDate(0), to: isoDate(13) });
  // The occurrence register is read page by page from the API.
  const [occurrences, setOccurrences] = useState<ContractOccurrence[]>([]);
  const [occurrenceMeta, setOccurrenceMeta] = useState<PaginationMeta | null>(null);
  const [occurrencePage, setOccurrencePage] = useState(1);
  const [occurrencePageSize, setOccurrencePageSize] = useState<PageSizeOption>(DEFAULT_PAGE_SIZE);
  const [occurrenceSort, setOccurrenceSort] = useState<SortState>(null);
  const [occurrenceSearch, setOccurrenceSearch] = useState("");
  const [occurrenceLoading, setOccurrenceLoading] = useState(true);
  const [occurrenceError, setOccurrenceError] = useState("");
  const [occurrenceReloadKey, setOccurrenceReloadKey] = useState(0);

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await contractsApi.show(contractId);
      setDetail(response.data.data);
    } catch (caught) {
      setError(apiMessage(caught, "The contract could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [contractId]);

  useEffect(() => {
    void load();
  }, [load]);

  // Every generated, confirmed or cancelled occurrence must show up here, so the
  // register reloads whenever the contract changes.
  const reloadOccurrences = useCallback(() => setOccurrenceReloadKey((key) => key + 1), []);

  useEffect(() => {
    let active = true;
    setOccurrenceLoading(true);
    setOccurrenceError("");
    occurrencesApi
      .list({
        contract_id: contractId,
        page: occurrencePage,
        per_page: occurrencePageSize,
        ...(occurrenceSearch.trim() ? { search: occurrenceSearch.trim() } : {}),
        ...serverSortParams(occurrenceSort),
      })
      .then((response) => {
        if (!active) return;
        const payload = response.data as { data?: ContractOccurrence[]; meta?: PaginationMeta };
        setOccurrences(payload.data ?? []);
        setOccurrenceMeta(payload.meta ?? null);
      })
      .catch(() => {
        if (active) setOccurrenceError("The service occurrences could not be loaded.");
      })
      .finally(() => {
        if (active) setOccurrenceLoading(false);
      });
    return () => {
      active = false;
    };
  }, [contractId, occurrencePage, occurrencePageSize, occurrenceSort, occurrenceSearch, occurrenceReloadKey]);

  async function run(action: string, call: () => Promise<unknown>) {
    setBusy(action);
    setError("");
    try {
      await call();
      await load();
      reloadOccurrences();
      onChanged();
    } catch (caught) {
      setError(apiMessage(caught, "That action could not be completed."));
    } finally {
      setBusy("");
    }
  }

  async function submitPlan() {
    if (!planForm || !detail) return;
    setPlanError("");
    setBusy("plan");
    try {
      await plansApi.create(detail.contract.id, {
        name: planForm.name,
        meal_type: planForm.meal_type,
        menu_name: planForm.menu_name,
        unit_price: planForm.unit_price,
        default_quantity: Number(planForm.default_quantity),
        min_quantity: planForm.min_quantity ? Number(planForm.min_quantity) : null,
        max_quantity: planForm.max_quantity ? Number(planForm.max_quantity) : null,
        frequency: planForm.frequency,
        service_days: planForm.frequency === "weekly" || planForm.frequency === "weekdays" ? planForm.service_days : [],
        start_date: planForm.start_date,
        end_date: planForm.end_date || null,
        confirmation_cutoff_hours: Number(planForm.confirmation_cutoff_hours || 48),
        service_contract_location_id: planForm.service_contract_location_id ? Number(planForm.service_contract_location_id) : null,
      });
      setPlanForm(null);
      await load();
      onChanged();
    } catch (caught) {
      setPlanError(apiMessage(caught, "The recurring plan could not be saved."));
    } finally {
      setBusy("");
    }
  }

  async function generate(plan: ContractPlan) {
    setBusy(`generate-${plan.id}`);
    setError("");
    try {
      await plansApi.generate(plan.id, { from: window_.from, to: window_.to });
      await load();
      reloadOccurrences();
      onChanged();
    } catch (caught) {
      setError(apiMessage(caught, "Occurrences could not be generated."));
    } finally {
      setBusy("");
    }
  }

  const contract = detail?.contract;

  const planColumns = (currency: string | undefined): DataTableColumn<ContractPlan>[] => [
    {
      key: "plan",
      label: "Plan",
      cardTitle: true,
      sortValue: (plan) => plan.name,
      sortType: "text",
      render: (plan) => (
        <>
          <div className="font-semibold text-[var(--color-text)]">{plan.name}</div>
          <div className="text-xs text-[var(--color-text-secondary)]">{plan.reference} · v{plan.version}</div>
        </>
      ),
    },
    {
      key: "meal",
      label: "Meal",
      sortValue: (plan) => humanize(plan.meal_type),
      sortType: "text",
      render: (plan) => <>{humanize(plan.meal_type)}<div className="text-xs text-[var(--color-text-secondary)]">{plan.menu_name}</div></>,
    },
    { key: "price", label: "Price", align: "right", sortValue: (plan) => plan.unit_price, sortType: "currency", render: (plan) => formatMoney(plan.unit_price, currency) },
    {
      key: "quantity",
      label: "Quantity",
      align: "right",
      sortValue: (plan) => plan.default_quantity,
      sortType: "number",
      render: (plan) => <>{plan.default_quantity}{plan.min_quantity || plan.max_quantity ? <span className="block text-xs text-[var(--color-text-secondary)]">{plan.min_quantity ?? "—"}–{plan.max_quantity ?? "—"}</span> : null}</>,
    },
    {
      key: "schedule",
      label: "Schedule",
      hideBelow: "lg",
      sortValue: (plan) => humanize(plan.frequency),
      sortType: "text",
      render: (plan) => (
        <>
          {humanize(plan.frequency)}
          {plan.service_days?.length ? <span className="block text-xs text-[var(--color-text-secondary)]">{plan.service_days.map((day) => WEEKDAYS.find((weekday) => weekday.value === day)?.label ?? day).join(", ")}</span> : null}
        </>
      ),
    },
    {
      key: "status",
      label: "Status",
      sortValue: (plan) => humanize(plan.status),
      sortType: "status",
      render: (plan) => <StatusPill label={humanize(plan.status)} tone={statusTone(plan.status)} />,
    },
    {
      key: "actions",
      label: "Actions",
      align: "right",
      cardActions: true,
      render: (plan) => (
        <>
          {canManage && plan.status === "draft" && (
            <Tooltip label="Activate plan">
              <button type="button" className={buttonSecondary} aria-label={`Activate ${plan.name}`} onClick={() => void run(`activate-${plan.id}`, () => plansApi.activate(plan.id))}>
                Activate
              </button>
            </Tooltip>
          )}
          {canGenerate && plan.status === "active" && (
            <Tooltip label="Generate service occurrences">
              <button type="button" className={buttonSecondary} aria-label={`Generate occurrences for ${plan.name}`} disabled={busy === `generate-${plan.id}`} onClick={() => void generate(plan)}>
                {busy === `generate-${plan.id}` ? <Loader2 className="mr-1 h-4 w-4 animate-spin" /> : <Play className="mr-1 h-4 w-4" />}
                Generate
              </button>
            </Tooltip>
          )}
        </>
      ),
    },
  ];

  return (
    <Modal title={contract ? `${contract.reference} · ${contract.title}` : "Service contract"} onClose={onClose} wide>
      {loading && <LoadingState label="Loading contract…" />}
      {error && <ErrorBanner message={error} />}

      {detail && contract && (
        <div className="space-y-5">
          <div className="flex flex-wrap items-center gap-2">
            <StatusPill label={humanize(contract.status)} tone={statusTone(contract.status)} />
            <StatusPill label={humanize(contract.contract_type)} tone="info" />
            <StatusPill label={humanize(contract.billing_frequency)} tone="neutral" />
            <span className="text-xs text-[var(--color-text-secondary)]">
              {formatDate(contract.start_date)} → {contract.end_date ? formatDate(contract.end_date) : "open-ended"}
            </span>
          </div>

          <div className="flex flex-wrap gap-2">
            {canManage && contract.status === "draft" && (
              <button type="button" className={buttonPrimary} disabled={busy !== ""} onClick={() => void run("submit", () => contractsApi.submit(contract.id))}>
                {busy === "submit" && <Loader2 className="mr-1 h-4 w-4 animate-spin" />} Submit for approval
              </button>
            )}
            {canApprove && contract.status === "submitted" && (
              <button type="button" className={buttonPrimary} disabled={busy !== ""} onClick={() => void run("approve", () => contractsApi.approve(contract.id))}>
                Approve
              </button>
            )}
            {canApprove && contract.status === "approved" && (
              <button type="button" className={buttonPrimary} disabled={busy !== ""} onClick={() => void run("activate", () => contractsApi.activate(contract.id))}>
                Activate
              </button>
            )}
            {canApprove && contract.status === "active" && (
              <>
                <button type="button" className={buttonSecondary} disabled={busy !== ""} onClick={() => setReasonPrompt({ action: "suspend", value: "" })}>
                  Suspend
                </button>
                <button type="button" className={buttonSecondary} disabled={busy !== ""} onClick={() => void run("expire", () => contractsApi.expire(contract.id))}>
                  Mark expired
                </button>
              </>
            )}
            {canApprove && contract.status === "suspended" && (
              <button type="button" className={buttonPrimary} disabled={busy !== ""} onClick={() => void run("resume", () => contractsApi.resume(contract.id))}>
                Resume
              </button>
            )}
            {canApprove && ["active", "suspended"].includes(contract.status) && (
              <button type="button" className={buttonSecondary} disabled={busy !== ""} onClick={() => setReasonPrompt({ action: "terminate", value: "" })}>
                Terminate
              </button>
            )}
            {canManage && ["active", "expired"].includes(contract.status) && (
              <button type="button" className={buttonSecondary} onClick={() => setRenewOpen(true)}>
                Renew
              </button>
            )}
            <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={busy !== ""}>
              <RefreshCw className="mr-1 h-4 w-4" /> Refresh
            </button>
          </div>

          <div className="grid gap-4 md:grid-cols-2">
            <Panel>
              <h3 className="text-sm font-bold text-[var(--color-text)]">Organisation & contacts</h3>
              <dl className="mt-2 space-y-1 text-sm text-[var(--color-text-secondary)]">
                <div>{detail.organisation.name} · {detail.organisation.reference}</div>
                <div>{detail.organisation.type ? humanize(detail.organisation.type) : "—"}</div>
                <div>{detail.contacts.name} · {detail.contacts.phone}</div>
                <div>{detail.contacts.email ?? "—"}</div>
              </dl>
            </Panel>
            <Panel>
              <h3 className="text-sm font-bold text-[var(--color-text)]">Billing</h3>
              <dl className="mt-2 space-y-1 text-sm text-[var(--color-text-secondary)]">
                <div>Frequency: {humanize(detail.billing.frequency)}</div>
                <div>Price basis: {humanize(detail.billing.price_basis)}</div>
                <div>Contract value: {detail.billing.contract_value ? formatMoney(detail.billing.contract_value, detail.billing.currency) : "Not stated"}</div>
                <div>Payment terms: {detail.billing.payment_terms_days != null ? `${detail.billing.payment_terms_days} days` : detail.billing.payment_terms ?? "—"}</div>
                <div>Outstanding: {detail.billing.outstanding_balance ?? "No linked invoice"}</div>
              </dl>
            </Panel>
          </div>

          <Panel>
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h3 className="text-sm font-bold text-[var(--color-text)]">Service locations</h3>
            </div>
            {detail.locations.length === 0 ? (
              <p className="mt-2 text-sm text-[var(--color-text-secondary)]">No service location recorded.</p>
            ) : (
              <ul className="mt-2 space-y-1 text-sm text-[var(--color-text-secondary)]">
                {detail.locations.map((location) => (
                  <li key={location.id}>
                    <span className="font-semibold text-[var(--color-text)]">{location.label}</span>
                    {location.is_primary ? " · primary" : ""} — {location.address ?? "no address"}
                    {location.delivery_zone ? ` · ${location.delivery_zone}` : ""}
                  </li>
                ))}
              </ul>
            )}
          </Panel>

          <Panel>
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h3 className="text-sm font-bold text-[var(--color-text)]">Recurring meal plans</h3>
              {canManage && !planForm && (
                <button type="button" className={buttonSecondary} onClick={() => setPlanForm({ ...emptyPlan })}>
                  Add plan
                </button>
              )}
            </div>

            {planForm && (
              <div className="mt-3 space-y-3 rounded-xl border border-[var(--color-border)] p-3">
                <div className="grid gap-3 sm:grid-cols-2">
                  <Field label="Plan name">
                    <input className={inputClass} value={planForm.name} onChange={(event) => setPlanForm({ ...planForm, name: event.target.value })} />
                  </Field>
                  <Field label="Meal type">
                    <select className={inputClass} value={planForm.meal_type} onChange={(event) => setPlanForm({ ...planForm, meal_type: event.target.value })}>
                      {MEAL_TYPES.map((type) => <option key={type} value={type}>{humanize(type)}</option>)}
                    </select>
                  </Field>
                  <Field label="Menu name">
                    <input className={inputClass} value={planForm.menu_name} onChange={(event) => setPlanForm({ ...planForm, menu_name: event.target.value })} />
                  </Field>
                  <Field label="Agreed unit price (GHS)">
                    <input className={inputClass} type="number" min="0" step="0.01" value={planForm.unit_price} onChange={(event) => setPlanForm({ ...planForm, unit_price: event.target.value })} />
                  </Field>
                  <Field label="Default quantity">
                    <input className={inputClass} type="number" min="1" value={planForm.default_quantity} onChange={(event) => setPlanForm({ ...planForm, default_quantity: event.target.value })} />
                  </Field>
                  <Field label="Minimum / maximum" hint="Optional agreed range for daily confirmation.">
                    <div className="flex gap-2">
                      <input className={inputClass} type="number" min="1" placeholder="Min" value={planForm.min_quantity} onChange={(event) => setPlanForm({ ...planForm, min_quantity: event.target.value })} />
                      <input className={inputClass} type="number" min="1" placeholder="Max" value={planForm.max_quantity} onChange={(event) => setPlanForm({ ...planForm, max_quantity: event.target.value })} />
                    </div>
                  </Field>
                  <Field label="Frequency">
                    <select className={inputClass} value={planForm.frequency} onChange={(event) => setPlanForm({ ...planForm, frequency: event.target.value })}>
                      {FREQUENCIES.map((frequency) => <option key={frequency} value={frequency}>{humanize(frequency)}</option>)}
                    </select>
                  </Field>
                  <Field label="Service location">
                    <select className={inputClass} value={planForm.service_contract_location_id} onChange={(event) => setPlanForm({ ...planForm, service_contract_location_id: event.target.value })}>
                      <option value="">Whole organisation</option>
                      {detail.locations.map((location) => <option key={location.id} value={location.id}>{location.label}</option>)}
                    </select>
                  </Field>
                  <Field label="Start date">
                    <input className={inputClass} type="date" value={planForm.start_date} onChange={(event) => setPlanForm({ ...planForm, start_date: event.target.value })} />
                  </Field>
                  <Field label="End date">
                    <input className={inputClass} type="date" value={planForm.end_date} onChange={(event) => setPlanForm({ ...planForm, end_date: event.target.value })} />
                  </Field>
                  <Field label="Confirmation cut-off (hours)">
                    <input className={inputClass} type="number" min="0" max="720" value={planForm.confirmation_cutoff_hours} onChange={(event) => setPlanForm({ ...planForm, confirmation_cutoff_hours: event.target.value })} />
                  </Field>
                </div>

                {["weekly", "weekdays"].includes(planForm.frequency) && (
                  <div>
                    <p className="mb-1 text-xs font-semibold text-[var(--color-text-secondary)]">Service days</p>
                    <div className="flex flex-wrap gap-2">
                      {WEEKDAYS.map((day) => (
                        <label key={day.value} className="inline-flex items-center gap-1 rounded-lg border border-[var(--color-border)] px-2 py-1 text-xs">
                          <input
                            type="checkbox"
                            checked={planForm.service_days.includes(day.value)}
                            onChange={(event) => setPlanForm({
                              ...planForm,
                              service_days: event.target.checked
                                ? [...planForm.service_days, day.value].sort()
                                : planForm.service_days.filter((value) => value !== day.value),
                            })}
                          />
                          {day.label}
                        </label>
                      ))}
                    </div>
                  </div>
                )}

                {planError && <ErrorBanner message={planError} />}

                <div className="flex justify-end gap-2">
                  <button type="button" className={buttonSecondary} onClick={() => { setPlanForm(null); setPlanError(""); }}>Cancel</button>
                  <button type="button" className={buttonPrimary} disabled={busy === "plan"} onClick={() => void submitPlan()}>
                    {busy === "plan" && <Loader2 className="mr-1 h-4 w-4 animate-spin" />} Save plan
                  </button>
                </div>
              </div>
            )}

            {detail.plans.length === 0 && !planForm ? (
              <EmptyState message="No recurring plan yet. A contract needs at least one plan before it can be submitted." />
            ) : (
              <div className="mt-3">
                <DataTable
                  columns={planColumns(detail.billing.currency)}
                  rows={detail.plans}
                  rowKey={(plan) => plan.id}
                  caption="Recurring service plans"
                  emptyLabel="No recurring plan yet."
                />
              </div>
            )}

            {canGenerate && detail.plans.some((plan) => plan.status === "active") && (
              <div className="mt-3 flex flex-wrap items-end gap-2">
                <Field label="Generate from">
                  <input className={inputClass} type="date" value={window_.from} onChange={(event) => setWindow({ ...window_, from: event.target.value })} />
                </Field>
                <Field label="to">
                  <input className={inputClass} type="date" value={window_.to} onChange={(event) => setWindow({ ...window_, to: event.target.value })} />
                </Field>
                <p className="pb-2 text-xs text-[var(--color-text-secondary)]">Generation is idempotent — running it again never duplicates an occurrence.</p>
              </div>
            )}
          </Panel>

          <Panel>
            <h3 className="text-sm font-bold text-[var(--color-text)]">Recurring service occurrences</h3>
            <div className="mt-2">
              <DataTable
                columns={occurrenceColumns}
                rows={occurrences}
                rowKey={(occurrence) => occurrence.id}
                caption="Recurring service occurrences"
                emptyLabel={occurrenceSearch.trim() ? "No occurrence matches this search." : "No occurrence has been generated yet."}
                error={occurrenceError}
                loading={occurrenceLoading}
                toolbar={
                  <label className="relative block">
                    <span className="sr-only">Search service occurrences</span>
                    <Search size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]" />
                    <input
                      value={occurrenceSearch}
                      onChange={(event) => { setOccurrenceSearch(event.target.value); setOccurrencePage(1); }}
                      placeholder="Reference, meal or menu"
                      className="min-h-[38px] w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-input-background)] py-1.5 pl-8 pr-3 text-xs font-semibold text-[var(--color-text)] sm:w-56"
                    />
                  </label>
                }
                server={{
                  page: occurrencePage,
                  pageCount: Math.max(1, occurrenceMeta?.last_page ?? 1),
                  total: occurrenceMeta?.total ?? occurrences.length,
                  pageSize: occurrencePageSize,
                  sort: occurrenceSort,
                  onPage: setOccurrencePage,
                  onPageSizeChange: (size) => { setOccurrencePageSize(size); setOccurrencePage(1); },
                  onSort: (next) => { setOccurrenceSort(next); setOccurrencePage(1); },
                  busy: occurrenceLoading,
                }}
              />
            </div>
          </Panel>

          <Panel>
            <h3 className="text-sm font-bold text-[var(--color-text)]">Dietary requirements & service levels</h3>
            <p className="mt-2 whitespace-pre-line text-sm text-[var(--color-text-secondary)]">{detail.dietary.contract_requirements ?? "No contract-level dietary requirement recorded."}</p>
            <p className="mt-2 whitespace-pre-line text-sm text-[var(--color-text-secondary)]">{detail.service_levels ?? "No service-level commitment recorded."}</p>
            {detail.documents.length === 0 && (
              <p className="mt-2 text-xs text-[var(--color-text-secondary)]">{detail.definitions.documents}</p>
            )}
          </Panel>

          <Panel>
            <div className="flex items-center justify-between gap-2">
              <h3 className="text-sm font-bold text-[var(--color-text)]">Amendments</h3>
              {canAmend && !["terminated", "expired"].includes(contract.status) && (
                <button type="button" className={buttonSecondary} onClick={() => void proposeAmendment()}>Propose amendment</button>
              )}
            </div>
            {detail.amendments.length === 0 ? (
              <EmptyState message="No amendment has been proposed." />
            ) : (
              <ul className="mt-2 space-y-2 text-sm">
                {detail.amendments.map((amendment) => (
                  <li key={amendment.id} className="rounded-xl border border-[var(--color-border)] p-2">
                    <div className="flex flex-wrap items-center gap-2">
                      <StatusPill label={`v${amendment.version} · ${humanize(amendment.status)}`} tone={statusTone(amendment.status)} />
                      <span className="text-xs text-[var(--color-text-secondary)]">effective {formatDate(amendment.effective_date)}</span>
                    </div>
                    <p className="mt-1 text-[var(--color-text)]">{amendment.summary}</p>
                    {amendment.status === "proposed" && canApprove && (
                      <div className="mt-2 flex gap-2">
                        <button type="button" className={buttonPrimary} onClick={() => void run(`amend-ok-${amendment.id}`, () => contractsApi.approveAmendment(contract.id, amendment.id))}>Approve</button>
                        <button type="button" className={buttonSecondary} onClick={() => void run(`amend-no-${amendment.id}`, () => contractsApi.rejectAmendment(contract.id, amendment.id, "Rejected by reviewer"))}>Reject</button>
                      </div>
                    )}
                  </li>
                ))}
              </ul>
            )}
          </Panel>

          <Panel>
            <h3 className="text-sm font-bold text-[var(--color-text)]">Activity</h3>
            <ul className="mt-2 space-y-1 text-sm text-[var(--color-text-secondary)]">
              {detail.activity.map((event) => (
                <li key={event.id}>
                  <span className="font-semibold text-[var(--color-text)]">{humanize(event.action)}</span>
                  {" · "}{formatDate(event.created_at)}{" · "}{event.actor}
                  {event.reason ? ` — ${event.reason}` : ""}
                </li>
              ))}
            </ul>
          </Panel>
        </div>
      )}

      {reasonPrompt && (
        <Modal title={reasonPrompt.action === "suspend" ? "Suspend contract" : "Terminate contract"} onClose={() => setReasonPrompt(null)}>
          <Field label="Reason (required)">
            <textarea className={inputClass} rows={3} value={reasonPrompt.value} onChange={(event) => setReasonPrompt({ ...reasonPrompt, value: event.target.value })} />
          </Field>
          <div className="mt-3 flex justify-end gap-2">
            <button type="button" className={buttonSecondary} onClick={() => setReasonPrompt(null)}>Cancel</button>
            <button
              type="button"
              className={buttonPrimary}
              disabled={!reasonPrompt.value.trim() || busy !== ""}
              onClick={() => {
                const action = reasonPrompt.action;
                const value = reasonPrompt.value;
                setReasonPrompt(null);
                void run(action, () => (action === "suspend" ? contractsApi.suspend(contractId, value) : contractsApi.terminate(contractId, value)));
              }}
            >
              Confirm
            </button>
          </div>
        </Modal>
      )}

      {renewOpen && (
        <Modal title="Renew contract" onClose={() => setRenewOpen(false)}>
          <p className="mb-3 text-sm text-[var(--color-text-secondary)]">A renewal creates a new draft contract. The current contract and its history stay unchanged.</p>
          <Field label="New start date">
            <input className={inputClass} type="date" value={renewDates.start_date} onChange={(event) => setRenewDates({ ...renewDates, start_date: event.target.value })} />
          </Field>
          <Field label="New end date">
            <input className={inputClass} type="date" value={renewDates.end_date} onChange={(event) => setRenewDates({ ...renewDates, end_date: event.target.value })} />
          </Field>
          <div className="mt-3 flex justify-end gap-2">
            <button type="button" className={buttonSecondary} onClick={() => setRenewOpen(false)}>Cancel</button>
            <button
              type="button"
              className={buttonPrimary}
              disabled={busy !== ""}
              onClick={() => {
                setRenewOpen(false);
                void run("renew", () => contractsApi.renew(contractId, { start_date: renewDates.start_date, end_date: renewDates.end_date || null }));
              }}
            >
              Create renewal
            </button>
          </div>
        </Modal>
      )}
    </Modal>
  );

  async function proposeAmendment() {
    if (!detail) return;
    const summary = window.prompt("Amendment summary (for example: agreed price revision)");
    if (!summary) return;
    const effective = window.prompt("Effective date (YYYY-MM-DD)", isoDate(1));
    if (!effective) return;
    const price = window.prompt("New agreed unit price for the first plan (leave blank to keep)", "");
    const plan = detail.plans[0];
    const changes: Record<string, unknown> = {};
    if (price && plan) {
      changes.plans = [{ plan_id: plan.id, unit_price: Number(price) }];
    }
    if (Object.keys(changes).length === 0) {
      setError("An amendment must change at least one supported term. Enter a new unit price.");
      return;
    }
    await run("amend", () => contractsApi.proposeAmendment(detail.contract.id, {
      summary,
      effective_date: effective,
      changes,
    }));
  }
}
