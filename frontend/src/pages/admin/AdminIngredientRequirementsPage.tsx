import { useCallback, useEffect, useState } from "react";
import { Calculator, Loader2, RefreshCw } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useToast } from "@/components/ui/useToast";
import { apiMessage, formatDateTime, formatQuantity, type PageMeta } from "@/lib/inventory";
import {
  EmptyState,
  ErrorBanner,
  Field,
  LoadingState,
  PageHeader,
  Pager,
  Panel,
  StatCard,
  StatusPill,
  TableShell,
  Td,
  Th,
  buttonPrimary,
  buttonSecondary,
  inputClass,
} from "@/components/inventory/InventoryUi";
import type { CatalogueLocation, RequirementRun } from "@/lib/recipes";

export default function AdminIngredientRequirementsPage() {
  const { user } = useAuth();
  const { success, error: toastError } = useToast();
  const canCalculate = hasAnyPermission(user?.permissions ?? [], ["ingredient_requirements.calculate"], user?.roles);

  const [runs, setRuns] = useState<RequirementRun[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const [locations, setLocations] = useState<CatalogueLocation[]>([]);
  const [catalogueError, setCatalogueError] = useState("");
  const [form, setForm] = useState({ from: "", to: "", location_id: "" });
  const [calculating, setCalculating] = useState(false);

  const [selected, setSelected] = useState<RequirementRun | null>(null);
  const [selectedLoading, setSelectedLoading] = useState(false);

  const loadRuns = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get("/admin/ingredient-requirements", { params: { page } });
      setRuns(response.data.data ?? []);
      setMeta(response.data.meta ?? null);
    } catch (cause) {
      setError(apiMessage(cause, "Requirement runs could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [page]);

  useEffect(() => {
    void loadRuns();
  }, [loadRuns]);

  useEffect(() => {
    api
      .get("/admin/ingredient-requirements/catalogue")
      .then((response) => {
        setLocations(response.data.data.locations ?? []);
        setCatalogueError("");
      })
      .catch((cause) => {
        setLocations([]);
        setCatalogueError(apiMessage(cause, "Stock locations could not be loaded, so the location filter is unavailable."));
      });
  }, []);

  const loadRun = async (id: number) => {
    setSelectedLoading(true);
    try {
      const response = await api.get(`/admin/ingredient-requirements/${id}`);
      setSelected(response.data.data);
    } catch (cause) {
      toastError(apiMessage(cause, "The requirement run could not be loaded."));
    } finally {
      setSelectedLoading(false);
    }
  };

  const calculate = async () => {
    setCalculating(true);
    try {
      const response = await api.post("/admin/ingredient-requirements/calculate", {
        from: form.from || null,
        to: form.to || null,
        location_id: form.location_id ? Number(form.location_id) : null,
      });
      success("Ingredient requirements calculated.");
      setPage(1);
      await loadRuns();
      setSelected(response.data.data);
    } catch (cause) {
      toastError(apiMessage(cause, "The requirement calculation failed."));
    } finally {
      setCalculating(false);
    }
  };

  const summary = selected?.summary ?? {};

  return (
    <div>
      <PageHeader
        title="Ingredient requirements"
        subtitle="Read-only projection over confirmed orders and accepted production jobs. Nothing is reserved or deducted."
        actions={
          <button type="button" className={buttonSecondary} onClick={() => void loadRuns()} disabled={loading}>
            <RefreshCw className={`h-4 w-4 ${loading ? "animate-spin" : ""}`} /> Refresh
          </button>
        }
      />

      <ErrorBanner message={error} />
      <ErrorBanner message={catalogueError} />

      {canCalculate && (
        <Panel className="mb-4">
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <Field label="From (optional)">
              <input type="date" className={inputClass} value={form.from} onChange={(event) => setForm((current) => ({ ...current, from: event.target.value }))} />
            </Field>
            <Field label="To (optional)">
              <input type="date" className={inputClass} value={form.to} onChange={(event) => setForm((current) => ({ ...current, to: event.target.value }))} />
            </Field>
            <Field label="Location" hint="Leave empty to report every location holding the item.">
              <select className={inputClass} value={form.location_id} onChange={(event) => setForm((current) => ({ ...current, location_id: event.target.value }))}>
                <option value="">All locations</option>
                {locations.map((location) => <option key={location.id} value={location.id}>{location.name}</option>)}
              </select>
            </Field>
            <div className="flex items-end">
              <button type="button" className={`${buttonPrimary} w-full`} disabled={calculating} onClick={() => void calculate()}>
                {calculating ? <Loader2 className="h-4 w-4 animate-spin" /> : <Calculator className="h-4 w-4" />} Calculate requirements
              </button>
            </div>
          </div>
        </Panel>
      )}

      <Panel className="mb-4">
        <h2 className="mb-3 text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Recent runs</h2>
        {loading ? (
          <LoadingState label="Loading runs…" />
        ) : runs.length === 0 ? (
          <EmptyState message="No requirement run yet. Calculate one from confirmed work." />
        ) : (
          <>
            <TableShell>
              <thead>
                <tr>
                  <Th>Run</Th>
                  <Th>Window</Th>
                  <Th>Confirmed orders</Th>
                  <Th>Production jobs</Th>
                  <Th>Items</Th>
                  <Th>Shortages</Th>
                  <Th>Unresolved</Th>
                  <Th />
                </tr>
              </thead>
              <tbody className="divide-y divide-[var(--color-border)]">
                {runs.map((run) => (
                  <tr key={run.id}>
                    <Td>
                      <p className="font-semibold text-[var(--color-text)]">{run.reference}</p>
                      <p className="text-xs text-[var(--color-text-secondary)]">{formatDateTime(run.created_at)}</p>
                    </Td>
                    <Td className="text-xs">
                      {run.window_from || run.window_to
                        ? `${formatDateTime(run.window_from)} → ${formatDateTime(run.window_to)}`
                        : "All open work"}
                    </Td>
                    <Td>{run.summary.confirmed_orders ?? 0}</Td>
                    <Td>{run.summary.approved_production_jobs ?? 0}</Td>
                    <Td>{run.summary.items ?? 0}</Td>
                    <Td>
                      {(run.summary.shortages ?? 0) > 0
                        ? <StatusPill label={`${run.summary.shortages} short`} tone="warning" />
                        : <StatusPill label="Covered" tone="success" />}
                    </Td>
                    <Td>{run.summary.unresolved ?? 0}</Td>
                    <Td>
                      <button type="button" className={buttonSecondary} onClick={() => void loadRun(run.id)}>Open</button>
                    </Td>
                  </tr>
                ))}
              </tbody>
            </TableShell>
            <Pager meta={meta} onPage={setPage} />
          </>
        )}
      </Panel>

      {selectedLoading ? (
        <LoadingState label="Loading requirement run…" />
      ) : selected ? (
        <div className="space-y-4">
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
            <StatCard label="Confirmed orders" value={summary.confirmed_orders ?? 0} />
            <StatCard label="Production jobs" value={summary.approved_production_jobs ?? 0} />
            <StatCard label="Ingredients" value={summary.items ?? 0} />
            <StatCard label="Shortages" value={summary.shortages ?? 0} tone={(summary.shortages ?? 0) > 0 ? "warning" : "success"} />
            <StatCard label="Unresolved lines" value={summary.unresolved ?? 0} tone={(summary.unresolved ?? 0) > 0 ? "warning" : "neutral"} />
          </div>

          <Panel>
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
              <div>
                <h2 className="text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">{selected.reference}</h2>
                <p className="text-xs text-[var(--color-text-secondary)]">Calculated {formatDateTime(selected.created_at)} by {selected.requested_by?.name ?? "—"}</p>
              </div>
              <StatusPill label="Read-only projection" tone="info" />
            </div>

            {(selected.lines ?? []).length === 0 ? (
              <EmptyState message="This run produced no ingredient requirement." />
            ) : (
              <TableShell>
                <thead>
                  <tr>
                    <Th>Ingredient</Th>
                    <Th>Location</Th>
                    <Th>Required</Th>
                    <Th>Available</Th>
                    <Th>Shortage at location</Th>
                    <Th>Minimum</Th>
                    <Th>Sources</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {(selected.lines ?? []).map((line) => (
                    <tr key={line.id}>
                      <Td>
                        <p className="font-semibold text-[var(--color-text)]">{line.item?.name ?? "—"}</p>
                        <p className="text-xs text-[var(--color-text-secondary)]">{line.item?.sku}</p>
                      </Td>
                      <Td>{line.location ?? "—"}</Td>
                      <Td>{formatQuantity(line.required_base_quantity, line.base_unit)}</Td>
                      <Td>{formatQuantity(line.available_quantity, line.base_unit)}</Td>
                      <Td>
                        {Number(line.shortage_quantity) > 0
                          ? <span className="font-semibold text-amber-700 dark:text-amber-300">{formatQuantity(line.shortage_quantity, line.base_unit)}</span>
                          : "—"}
                      </Td>
                      <Td>{line.minimum_quantity ? formatQuantity(line.minimum_quantity, line.base_unit) : "—"}</Td>
                      <Td className="text-xs">
                        {line.sources.map((source, index) => (
                          <p key={index}>
                            {source.source_type === "order" ? "Order" : "Production"} {source.reference ?? ""} · {source.menu_item} × {source.portions} · recipe v{source.recipe_version_number}
                          </p>
                        ))}
                      </Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            )}
          </Panel>

          {selected.unresolved.length > 0 && (
            <Panel>
              <h2 className="mb-2 text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Unresolved demand</h2>
              <p className="mb-3 text-xs text-[var(--color-text-secondary)]">
                These lines were never guessed: link a menu item to an approved recipe, or add the recipe&apos;s portion count.
              </p>
              <TableShell>
                <thead>
                  <tr><Th>Source</Th><Th>Item</Th><Th>Quantity</Th><Th>Reason</Th></tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {selected.unresolved.map((entry, index) => (
                    <tr key={index}>
                      <Td>{entry.source === "order" ? "Order" : "Production"} {entry.reference ?? ""}</Td>
                      <Td>{entry.item_name}</Td>
                      <Td>{entry.quantity}</Td>
                      <Td className="text-xs">{entry.reason}</Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            </Panel>
          )}

          <Panel>
            <h2 className="mb-2 text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Excluded from this calculation</h2>
            <ul className="grid gap-1 text-sm text-[var(--color-text-secondary)] sm:grid-cols-2">
              {selected.excluded.map((entry) => <li key={entry}>• {entry}</li>)}
            </ul>
          </Panel>
        </div>
      ) : null}
    </div>
  );
}
