import { useCallback, useEffect, useState } from "react";
import { CheckCircle2, Loader2, RefreshCw, Search, Zap } from "lucide-react";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useToast } from "@/components/ui/useToast";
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
  Tabs,
  Td,
  Th,
  apiMessage,
  buttonPrimary,
  buttonSecondary,
  formatDate,
  humanize,
  inputClass,
  statusTone,
} from "@/components/finance/FinanceUi";
import {
  occurrencesApi,
  plansApi,
  type ContractPlan,
  type OccurrenceRow,
  type PageMeta,
} from "@/lib/contracts";

type TabKey = "occurrences" | "plans";

function isoDate(offsetDays = 0): string {
  const date = new Date();
  date.setDate(date.getDate() + offsetDays);
  return date.toISOString().slice(0, 10);
}

export default function AdminRecurringMealsPage() {
  const { user } = useAuth();
  const { success, error: toastError } = useToast();
  const canManage = hasAnyPermission(user?.permissions ?? [], ["recurring_meals.manage"], user?.roles);
  const canConfirm = hasAnyPermission(user?.permissions ?? [], ["recurring_meals.confirm"], user?.roles);
  const canGenerate = hasAnyPermission(user?.permissions ?? [], ["recurring_meals.generate"], user?.roles);

  const [tab, setTab] = useState<TabKey>("occurrences");

  // Occurrences workspace
  const [occurrences, setOccurrences] = useState<OccurrenceRow[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [page, setPage] = useState(1);
  const [search, setSearch] = useState("");
  const [from, setFrom] = useState(isoDate(0));
  const [to, setTo] = useState(isoDate(13));
  const [confirmation, setConfirmation] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState("");
  const [confirmTarget, setConfirmTarget] = useState<{ occurrence: OccurrenceRow; quantity: string; reason: string; allowLate: boolean } | null>(null);
  const [bulkDate, setBulkDate] = useState(isoDate(0));

  // Plans register
  const [plans, setPlans] = useState<ContractPlan[]>([]);
  const [planMeta, setPlanMeta] = useState<PageMeta | null>(null);
  const [planPage, setPlanPage] = useState(1);
  const [planStatus, setPlanStatus] = useState("");
  const [generateTarget, setGenerateTarget] = useState<{ plan: ContractPlan; from: string; to: string } | null>(null);

  const loadOccurrences = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await occurrencesApi.list({
        page,
        from: from || undefined,
        to: to || undefined,
        confirmation_status: confirmation || undefined,
        search: search || undefined,
        per_page: 25,
      });
      setOccurrences(response.data.data ?? []);
      setMeta(response.data.meta ?? null);
    } catch (caught) {
      setError(apiMessage(caught, "Scheduled occurrences could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [page, from, to, confirmation, search]);

  const loadPlans = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await plansApi.list({ page: planPage, status: planStatus || undefined, search: search || undefined, per_page: 25 });
      setPlans(response.data.data ?? []);
      setPlanMeta(response.data.meta ?? null);
    } catch (caught) {
      setError(apiMessage(caught, "Recurring plans could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [planPage, planStatus, search]);

  useEffect(() => {
    if (tab === "occurrences") void loadOccurrences();
    else void loadPlans();
  }, [tab, loadOccurrences, loadPlans]);

  async function act(action: string, call: () => Promise<unknown>, message: string) {
    setBusy(action);
    setError("");
    try {
      await call();
      success(message);
      if (tab === "occurrences") await loadOccurrences();
      else await loadPlans();
    } catch (caught) {
      toastError(apiMessage(caught, "That action could not be completed."));
    } finally {
      setBusy("");
    }
  }

  return (
    <div className="space-y-4">
      <PageHeader
        title="Recurring Meals"
        subtitle="Scheduled service occurrences, quantity confirmation and fulfilment order generation."
        actions={
          <button type="button" className={buttonSecondary} onClick={() => (tab === "occurrences" ? void loadOccurrences() : void loadPlans())} disabled={loading}>
            <RefreshCw className="mr-1 h-4 w-4" /> Refresh
          </button>
        }
      />

      <PolicyBanner
        title="How recurring service works"
        lines={[
          "An occurrence is one planned service event under an active contract plan. Generating the same window twice never duplicates an occurrence.",
          "A quantity must be confirmed before an order can be generated. The generated order then follows the existing kitchen and delivery workflow.",
        ]}
        tone="info"
      />

      <Tabs
        tabs={[{ key: "occurrences", label: "Service occurrences" }, { key: "plans", label: "Recurring plans" }]}
        active={tab}
        onChange={(key) => { setTab(key); setPage(1); setPlanPage(1); }}
      />

      {tab === "occurrences" && (
        <>
          <Panel>
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
              <Field label="Search">
                <div className="relative">
                  <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--color-text-secondary)]" />
                  <input className={`${inputClass} pl-9`} placeholder="Reference, meal or menu" value={search} onChange={(event) => { setSearch(event.target.value); setPage(1); }} />
                </div>
              </Field>
              <Field label="From">
                <input className={inputClass} type="date" value={from} onChange={(event) => { setFrom(event.target.value); setPage(1); }} />
              </Field>
              <Field label="To">
                <input className={inputClass} type="date" value={to} onChange={(event) => { setTo(event.target.value); setPage(1); }} />
              </Field>
              <Field label="Confirmation">
                <select className={inputClass} value={confirmation} onChange={(event) => { setConfirmation(event.target.value); setPage(1); }}>
                  <option value="">All</option>
                  <option value="pending">Pending</option>
                  <option value="confirmed">Confirmed</option>
                </select>
              </Field>
            </div>
            {canGenerate && (
              <div className="mt-3 flex flex-wrap items-end gap-2">
                <Field label="Generate orders for date">
                  <input className={inputClass} type="date" value={bulkDate} onChange={(event) => setBulkDate(event.target.value)} />
                </Field>
                <button
                  type="button"
                  className={buttonPrimary}
                  disabled={busy === "bulk"}
                  onClick={() => void act("bulk", () => occurrencesApi.generateForDate({ service_date: bulkDate }), "Order generation requested for that date.")}
                >
                  {busy === "bulk" ? <Loader2 className="mr-1 h-4 w-4 animate-spin" /> : <Zap className="mr-1 h-4 w-4" />}
                  Generate confirmed orders
                </button>
                <p className="pb-2 text-xs text-[var(--color-text-secondary)]">Only confirmed occurrences without an order are processed. Re-running is safe.</p>
              </div>
            )}
          </Panel>

          {error && <ErrorBanner message={error} />}
          {loading && <LoadingState label="Loading occurrences…" />}

          {!loading && !error && (
            <Panel>
              {occurrences.length === 0 ? (
                <EmptyState message="No service occurrence in this window. Generate occurrences from an active plan." />
              ) : (
                <div className="overflow-x-auto">
                  <TableShell>
                    <thead>
                      <tr>
                        <Th>Date</Th><Th>Contract / plan</Th><Th>Meal</Th><Th>Location</Th>
                        <Th>Planned</Th><Th>Confirmed</Th><Th>Status</Th><Th>Order</Th><Th>Actions</Th>
                      </tr>
                    </thead>
                    <tbody>
                      {occurrences.map((occurrence) => (
                        <tr key={occurrence.id}>
                          <Td>
                            <div className="font-semibold text-[var(--color-text)]">{formatDate(occurrence.service_date)}</div>
                            <div className="text-xs text-[var(--color-text-secondary)]">{occurrence.reference}</div>
                          </Td>
                          <Td>
                            <div>{occurrence.contract?.reference ?? "—"}</div>
                            <div className="text-xs text-[var(--color-text-secondary)]">{occurrence.plan?.name ?? "—"}</div>
                          </Td>
                          <Td>{humanize(occurrence.meal_type)}<div className="text-xs text-[var(--color-text-secondary)]">{occurrence.menu_name}</div></Td>
                          <Td>{occurrence.location ?? "—"}</Td>
                          <Td>{occurrence.planned_quantity}</Td>
                          <Td>{occurrence.confirmed_quantity ?? "—"}</Td>
                          <Td>
                            <StatusPill label={humanize(occurrence.confirmation_status)} tone={occurrence.confirmation_status === "confirmed" ? "success" : "warning"} />
                            <div className="mt-1"><StatusPill label={humanize(occurrence.operational_status)} tone={statusTone(occurrence.operational_status)} /></div>
                          </Td>
                          <Td>{occurrence.order?.order_number ?? "—"}</Td>
                          <Td>
                            <div className="flex flex-wrap gap-1">
                              {canConfirm && occurrence.order === null && !["cancelled", "missed"].includes(occurrence.operational_status) && (
                                <button
                                  type="button"
                                  className={buttonSecondary}
                                  onClick={() => setConfirmTarget({
                                    occurrence,
                                    quantity: String(occurrence.confirmed_quantity ?? occurrence.planned_quantity),
                                    reason: "",
                                    allowLate: false,
                                  })}
                                >
                                  <CheckCircle2 className="mr-1 h-4 w-4" /> Confirm
                                </button>
                              )}
                              {canGenerate && occurrence.confirmation_status === "confirmed" && occurrence.order === null && (
                                <button
                                  type="button"
                                  className={buttonSecondary}
                                  disabled={busy === `order-${occurrence.id}`}
                                  onClick={() => void act(`order-${occurrence.id}`, () => occurrencesApi.generateOrder(occurrence.id), "Order generated.")}
                                >
                                  {busy === `order-${occurrence.id}` ? <Loader2 className="mr-1 h-4 w-4 animate-spin" /> : <Zap className="mr-1 h-4 w-4" />}
                                  Order
                                </button>
                              )}
                            </div>
                          </Td>
                        </tr>
                      ))}
                    </tbody>
                  </TableShell>
                </div>
              )}
              <Pager meta={meta} onPage={setPage} />
            </Panel>
          )}
        </>
      )}

      {tab === "plans" && (
        <>
          <Panel>
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
              <Field label="Search">
                <input className={inputClass} placeholder="Reference, name or menu" value={search} onChange={(event) => { setSearch(event.target.value); setPlanPage(1); }} />
              </Field>
              <Field label="Status">
                <select className={inputClass} value={planStatus} onChange={(event) => { setPlanStatus(event.target.value); setPlanPage(1); }}>
                  <option value="">All statuses</option>
                  {["draft", "active", "paused", "completed", "suspended", "terminated"].map((value) => (
                    <option key={value} value={value}>{humanize(value)}</option>
                  ))}
                </select>
              </Field>
            </div>
          </Panel>

          {error && <ErrorBanner message={error} />}
          {loading && <LoadingState label="Loading plans…" />}

          {!loading && !error && (
            <Panel>
              {plans.length === 0 ? (
                <EmptyState message="No recurring plan matches these filters. Plans are created inside a contract." />
              ) : (
                <div className="overflow-x-auto">
                  <TableShell>
                    <thead>
                      <tr><Th>Plan</Th><Th>Contract</Th><Th>Meal</Th><Th>Price</Th><Th>Quantity</Th><Th>Schedule</Th><Th>Status</Th><Th>Actions</Th></tr>
                    </thead>
                    <tbody>
                      {plans.map((plan) => (
                        <tr key={plan.id}>
                          <Td>
                            <div className="font-semibold text-[var(--color-text)]">{plan.name}</div>
                            <div className="text-xs text-[var(--color-text-secondary)]">{plan.reference} · v{plan.version}</div>
                          </Td>
                          <Td>{plan.contract?.reference ?? "—"}</Td>
                          <Td>{humanize(plan.meal_type)}<div className="text-xs text-[var(--color-text-secondary)]">{plan.menu_name}</div></Td>
                          <Td>{Number(plan.unit_price).toFixed(2)}</Td>
                          <Td>{plan.default_quantity}</Td>
                          <Td>{humanize(plan.frequency)}</Td>
                          <Td><StatusPill label={humanize(plan.status)} tone={statusTone(plan.status)} /></Td>
                          <Td>
                            <div className="flex flex-wrap gap-1">
                              {canManage && plan.status === "draft" && (
                                <button type="button" className={buttonSecondary} onClick={() => void act(`activate-${plan.id}`, () => plansApi.activate(plan.id), "Plan activated.")}>Activate</button>
                              )}
                              {canManage && plan.status === "active" && (
                                <>
                                  <button type="button" className={buttonSecondary} onClick={() => void act(`pause-${plan.id}`, () => plansApi.pause(plan.id), "Plan paused.")}>Pause</button>
                                  {canGenerate && (
                                    <button type="button" className={buttonSecondary} onClick={() => setGenerateTarget({ plan, from: isoDate(0), to: isoDate(13) })}>Generate</button>
                                  )}
                                </>
                              )}
                              {canManage && plan.status === "paused" && (
                                <button type="button" className={buttonSecondary} onClick={() => void act(`resume-${plan.id}`, () => plansApi.resume(plan.id), "Plan resumed.")}>Resume</button>
                              )}
                            </div>
                          </Td>
                        </tr>
                      ))}
                    </tbody>
                  </TableShell>
                </div>
              )}
              <Pager meta={planMeta} onPage={setPlanPage} />
            </Panel>
          )}
        </>
      )}

      {confirmTarget && (
        <Modal title={`Confirm quantity · ${confirmTarget.occurrence.reference}`} onClose={() => setConfirmTarget(null)}>
          <p className="mb-3 text-sm text-[var(--color-text-secondary)]">
            {formatDate(confirmTarget.occurrence.service_date)} · {humanize(confirmTarget.occurrence.meal_type)} · planned {confirmTarget.occurrence.planned_quantity}
            {confirmTarget.occurrence.plan?.min_quantity != null || confirmTarget.occurrence.plan?.max_quantity != null
              ? ` · agreed ${confirmTarget.occurrence.plan?.min_quantity ?? "—"}–${confirmTarget.occurrence.plan?.max_quantity ?? "—"}`
              : ""}
          </p>
          <Field label="Confirmed quantity">
            <input className={inputClass} type="number" min="1" value={confirmTarget.quantity} onChange={(event) => setConfirmTarget({ ...confirmTarget, quantity: event.target.value })} />
          </Field>
          <Field label="Reason" hint="Recorded in the occurrence history when the quantity changes.">
            <input className={inputClass} value={confirmTarget.reason} onChange={(event) => setConfirmTarget({ ...confirmTarget, reason: event.target.value })} />
          </Field>
          {canManage && (
            <label className="mt-2 flex items-center gap-2 text-sm text-[var(--color-text-secondary)]">
              <input type="checkbox" checked={confirmTarget.allowLate} onChange={(event) => setConfirmTarget({ ...confirmTarget, allowLate: event.target.checked })} />
              Approve a late change after the cut-off
            </label>
          )}
          <div className="mt-3 flex justify-end gap-2">
            <button type="button" className={buttonSecondary} onClick={() => setConfirmTarget(null)}>Cancel</button>
            <button
              type="button"
              className={buttonPrimary}
              disabled={busy === "confirm"}
              onClick={() => {
                const target = confirmTarget;
                setConfirmTarget(null);
                void act("confirm", () => occurrencesApi.confirm(target.occurrence.id, {
                  confirmed_quantity: Number(target.quantity),
                  reason: target.reason || null,
                  allow_late: target.allowLate,
                }), "Quantity confirmed.");
              }}
            >
              {busy === "confirm" && <Loader2 className="mr-1 h-4 w-4 animate-spin" />} Confirm quantity
            </button>
          </div>
        </Modal>
      )}

      {generateTarget && (
        <Modal title={`Generate occurrences · ${generateTarget.plan.reference}`} onClose={() => setGenerateTarget(null)}>
          <p className="mb-3 text-sm text-[var(--color-text-secondary)]">Generation is idempotent: an existing occurrence for the same plan, date, location and meal is never duplicated.</p>
          <div className="grid gap-3 sm:grid-cols-2">
            <Field label="From">
              <input className={inputClass} type="date" value={generateTarget.from} onChange={(event) => setGenerateTarget({ ...generateTarget, from: event.target.value })} />
            </Field>
            <Field label="To">
              <input className={inputClass} type="date" value={generateTarget.to} onChange={(event) => setGenerateTarget({ ...generateTarget, to: event.target.value })} />
            </Field>
          </div>
          <div className="mt-3 flex justify-end gap-2">
            <button type="button" className={buttonSecondary} onClick={() => setGenerateTarget(null)}>Cancel</button>
            <button
              type="button"
              className={buttonPrimary}
              disabled={busy === "generate"}
              onClick={() => {
                const target = generateTarget;
                setGenerateTarget(null);
                void act("generate", () => plansApi.generate(target.plan.id, { from: target.from, to: target.to }), "Occurrences generated.");
              }}
            >
              {busy === "generate" && <Loader2 className="mr-1 h-4 w-4 animate-spin" />} Generate
            </button>
          </div>
        </Modal>
      )}
    </div>
  );
}
