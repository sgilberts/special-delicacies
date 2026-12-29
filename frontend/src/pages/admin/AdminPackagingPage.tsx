import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { CheckCircle2, Package, Printer, RefreshCw, Tag, X } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useToast } from "@/components/ui/useToast";
import Tooltip from "@/components/ui/Tooltip";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import { HistoryList, JobCard, SafetyFlags, StatusPill } from "@/components/production/ProductionUi";
import {
  SOURCE_OPTIONS,
  borderStyle,
  buttonClass,
  cardClass,
  fieldClass,
  formatDateOnly,
  primaryButtonClass,
  type ProductionJob,
  type ProductionJobDetail,
  type ProductionLabel,
} from "@/components/production/productionTypes";

const CHECK_LABELS: { value: string; label: string }[] = [
  { value: "meal", label: "Correct meal" },
  { value: "subject", label: "Correct student or group" },
  { value: "quantity", label: "Correct quantity" },
  { value: "label", label: "Correct label" },
  { value: "dietary", label: "Dietary warning matches" },
  { value: "batch", label: "Correct delivery batch" },
];

function apiMessage(error: unknown, fallback: string): string {
  const response = (error as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response;
  const errors = response?.data?.errors;
  if (errors) {
    const first = Object.values(errors)[0];
    if (first?.length) return first[0];
  }
  return response?.data?.message ?? fallback;
}

export default function AdminPackagingPage() {
  const { user } = useAuth();
  const { success, error: toastError } = useToast();
  const restaurantName = useRestaurantName();

  const permissions = user?.permissions ?? [];
  const canManage = hasAnyPermission(permissions, ["production.packaging.manage"], user?.roles);
  const canVerify = hasAnyPermission(permissions, ["production.packaging.verify"], user?.roles);
  const canGenerate = hasAnyPermission(permissions, ["production.labels.generate"], user?.roles);
  const canReprint = hasAnyPermission(permissions, ["production.labels.reprint"], user?.roles);
  const canReady = hasAnyPermission(permissions, ["production.update_status", "production.packaging.manage"], user?.roles);

  const [date, setDate] = useState("");
  const [sourceType, setSourceType] = useState("");
  const [jobs, setJobs] = useState<ProductionJob[]>([]);
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [detail, setDetail] = useState<ProductionJobDetail | null>(null);
  const [loading, setLoading] = useState(true);
  const [detailLoading, setDetailLoading] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [checks, setChecks] = useState<Record<number, string[]>>({});
  const [labelSheet, setLabelSheet] = useState<ProductionLabel[]>([]);

  const loadQueue = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const params: Record<string, string | number> = { per_page: 50 };
      if (date) params.date = date;
      if (sourceType) params.source_type = sourceType;
      const response = await api.get<{ data: ProductionJob[] }>("/admin/production/packaging", { params });
      setJobs(response.data.data);
    } catch (requestError) {
      setError(apiMessage(requestError, "The packaging queue could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [date, sourceType]);

  const loadDetail = useCallback(async (id: number) => {
    setDetailLoading(true);
    try {
      const response = await api.get<{ data: ProductionJobDetail }>(`/admin/production/${id}`);
      setDetail(response.data.data);
      setChecks({});
    } catch (requestError) {
      setDetail(null);
      setError(apiMessage(requestError, "This production job could not be opened."));
    } finally {
      setDetailLoading(false);
    }
  }, []);

  useEffect(() => {
    void loadQueue();
  }, [loadQueue]);

  useEffect(() => {
    if (selectedId) void loadDetail(selectedId);
  }, [selectedId, loadDetail]);

  const refresh = async () => {
    await loadQueue();
    if (selectedId) await loadDetail(selectedId);
  };

  const act = async (action: () => Promise<unknown>, message: string, fallback: string) => {
    setBusy(true);
    try {
      await action();
      success(message);
      await refresh();
    } catch (requestError) {
      toastError(apiMessage(requestError, fallback));
    } finally {
      setBusy(false);
    }
  };

  const startPackaging = async () => {
    if (!detail) return;
    await act(() => api.post(`/admin/production/${detail.id}/packaging/start`), "Packaging started.", "Packaging could not be started.");
  };

  const generateLabels = async () => {
    if (!detail) return;
    setBusy(true);
    try {
      const response = await api.post<{ data: { id: number; label_code: string | null }[] }>(`/admin/production/${detail.id}/labels`, {});
      success(`${response.data.data.length} label${response.data.data.length === 1 ? "" : "s"} issued.`);
      await refresh();
      await previewLabels(response.data.data.map((item) => item.id));
    } catch (requestError) {
      toastError(apiMessage(requestError, "Labels could not be generated."));
    } finally {
      setBusy(false);
    }
  };

  const previewLabels = async (itemIds?: number[]) => {
    if (!detail) return;
    const ids = itemIds ?? detail.items.filter((item) => item.label_code).map((item) => item.id);
    if (ids.length === 0) {
      toastError("Generate a label for at least one package line first.");
      return;
    }
    try {
      const responses = await Promise.all(
        ids.map((id) => api.get<{ data: ProductionLabel }>(`/admin/production/${detail.id}/labels/${id}`)),
      );
      setLabelSheet(responses.map((response) => response.data.data));
    } catch (requestError) {
      toastError(apiMessage(requestError, "The labels could not be prepared."));
    }
  };

  const reprint = async (itemId: number) => {
    if (!detail) return;
    setBusy(true);
    try {
      await api.post(`/admin/production/${detail.id}/labels/reprint`, { item_ids: [itemId] });
      success("Label reprinted. No new order or charge was created.");
      await refresh();
      await previewLabels([itemId]);
    } catch (requestError) {
      toastError(apiMessage(requestError, "The label could not be reprinted."));
    } finally {
      setBusy(false);
    }
  };

  const verifyItem = async (itemId: number) => {
    if (!detail) return;
    const selected = checks[itemId] ?? [];
    await act(
      () => api.post(`/admin/production/${detail.id}/packaging/items/${itemId}/verify`, selected.length ? { checks: selected } : {}),
      "Package verified.",
      "The package could not be verified.",
    );
  };

  const markPackaged = async () => {
    if (!detail) return;
    await act(
      () => api.patch(`/admin/production/${detail.id}/status`, { status: "packaged" }),
      "Packaging completed for this job.",
      "Packaging cannot be completed yet.",
    );
  };

  const markReady = async (status: "ready_for_collection" | "ready_for_dispatch") => {
    if (!detail) return;
    await act(
      () => api.patch(`/admin/production/${detail.id}/status`, { status }),
      status === "ready_for_collection" ? "Order marked ready for collection." : "Order marked ready for dispatch.",
      "The readiness status could not be set.",
    );
  };

  return (
    <main className="mx-auto max-w-7xl space-y-5 px-4 py-6 sm:px-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <Link to="/admin/production" className="text-sm font-semibold text-[var(--color-accent)]">← Production queue</Link>
          <h1 className="mt-2 text-2xl font-bold text-[var(--color-text)]">Packaging and meal labels</h1>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
            Package checks and school meal labels are generated from the accepted production snapshot. Reprinting never creates an order or a charge.
          </p>
        </div>
        <Link to="/admin/production/dispatch" className={`${buttonClass} no-underline`} style={borderStyle}>Dispatch queue</Link>
      </div>

      <section className={`${cardClass} grid gap-3 sm:grid-cols-3`} style={borderStyle}>
        <label className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
          Packaging date
          <input type="date" className={`${fieldClass} mt-1 w-full`} style={borderStyle} value={date} onChange={(event) => setDate(event.target.value)} />
        </label>
        <label className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
          Source
          <select className={`${fieldClass} mt-1 w-full`} style={borderStyle} value={sourceType} onChange={(event) => setSourceType(event.target.value)}>
            <option value="">All sources</option>
            {SOURCE_OPTIONS.map((option) => (
              <option key={option.value} value={option.value}>{option.label}</option>
            ))}
          </select>
        </label>
        <div className="flex items-end">
          <Tooltip label="Reload the packaging queue">
            <button type="button" className={buttonClass} style={borderStyle} onClick={() => void loadQueue()}>
              <RefreshCw aria-hidden className="h-4 w-4" />
              Refresh
            </button>
          </Tooltip>
        </div>
      </section>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}

      <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.15fr)]">
        <section className="space-y-3">
          <p className="text-sm text-[var(--color-text-secondary)]">
            {loading ? "Loading packaging work…" : `${jobs.length} job${jobs.length === 1 ? "" : "s"} awaiting packaging or dispatch readiness.`}
          </p>
          {!loading && jobs.length === 0 && (
            <p className={`${cardClass} text-sm text-[var(--color-text-secondary)]`} style={borderStyle}>
              Nothing is waiting for packaging. Jobs appear here once preparation and the quality check are complete.
            </p>
          )}
          {jobs.map((job) => (
            <JobCard key={job.id} job={job} selected={job.id === selectedId} onSelect={(selected) => setSelectedId(selected.id)} />
          ))}
        </section>

        <section className={`${cardClass} space-y-4`} style={borderStyle}>
          {!selectedId && <p className="text-sm text-[var(--color-text-secondary)]">Select a job to package it and issue its labels.</p>}
          {selectedId && detailLoading && <p className="text-sm text-[var(--color-text-secondary)]">Loading the packaging detail…</p>}

          {detail && !detailLoading && (
            <>
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                  <h2 className="text-lg font-bold text-[var(--color-text)]">{detail.reference}</h2>
                  <p className="text-xs text-[var(--color-text-secondary)]">
                    {detail.source_type_label} · {detail.source_reference} · {formatDateOnly(detail.fulfilment_date)}
                  </p>
                </div>
                <StatusPill status={detail.status} label={detail.status_label} />
              </div>

              <SafetyFlags job={detail} />

              <div className="flex flex-wrap gap-2">
                {canManage && !detail.timestamps.packaging_started_at && (
                  <button type="button" className={primaryButtonClass} onClick={() => void startPackaging()} disabled={busy}>
                    <Package aria-hidden className="h-4 w-4" />
                    Start packaging
                  </button>
                )}
                {canGenerate && (
                  <button type="button" className={buttonClass} style={borderStyle} onClick={() => void generateLabels()} disabled={busy}>
                    <Tag aria-hidden className="h-4 w-4" />
                    Generate labels
                  </button>
                )}
                <button type="button" className={buttonClass} style={borderStyle} onClick={() => void previewLabels()} disabled={busy}>
                  <Printer aria-hidden className="h-4 w-4" />
                  Preview labels
                </button>
              </div>

              <ul className="space-y-3">
                {detail.items.map((item) => {
                  const verified = Boolean(item.package_verified_at);
                  const selected = checks[item.id] ?? [];
                  return (
                    <li key={item.id} className="space-y-2 rounded-xl border p-3" style={borderStyle}>
                      <div className="flex flex-wrap items-baseline justify-between gap-2">
                        <span className="font-semibold text-[var(--color-text)]">
                          {item.quantity} × {item.item_name}
                          {item.meal_type && <span className="ml-2 text-xs font-normal text-[var(--color-text-secondary)]">{item.meal_type}</span>}
                        </span>
                        <span className={`text-xs font-bold ${verified ? "text-[var(--color-text)]" : "text-[var(--color-text-secondary)]"}`}>
                          {verified ? `Verified ${new Date(item.package_verified_at as string).toLocaleString()}` : "Not verified"}
                        </span>
                      </div>
                      <p className="text-xs text-[var(--color-text-secondary)]">
                        {[item.student_label, item.meal_group_label].filter(Boolean).join(" · ") || "No student or group identifier"}
                      </p>
                      <p className="text-xs text-[var(--color-text-secondary)]">
                        {item.label_code ? `Label ${item.label_code} · issued ${item.label_issue_count}×` : "No label issued"}
                      </p>

                      {canVerify && (
                        <div className="space-y-2">
                          <fieldset className="flex flex-wrap gap-2">
                            <legend className="text-xs font-semibold text-[var(--color-text-secondary)]">Checks recorded on verification</legend>
                            {CHECK_LABELS.map((check) => (
                              <label key={check.value} className="inline-flex items-center gap-1 text-xs text-[var(--color-text)]">
                                <input
                                  type="checkbox"
                                  checked={selected.includes(check.value)}
                                  onChange={(event) =>
                                    setChecks((current) => ({
                                      ...current,
                                      [item.id]: event.target.checked
                                        ? [...selected, check.value]
                                        : selected.filter((value) => value !== check.value),
                                    }))
                                  }
                                />
                                {check.label}
                              </label>
                            ))}
                          </fieldset>
                          <button type="button" className={buttonClass} style={borderStyle} onClick={() => void verifyItem(item.id)} disabled={busy}>
                            <CheckCircle2 aria-hidden className="h-4 w-4" />
                            {selected.length ? "Verify selected checks" : "Verify all required checks"}
                          </button>
                        </div>
                      )}

                      {canReprint && item.label_code && (
                        <button type="button" className={buttonClass} style={borderStyle} onClick={() => void reprint(item.id)} disabled={busy}>
                          <Printer aria-hidden className="h-4 w-4" />
                          Reprint label
                        </button>
                      )}
                    </li>
                  );
                })}
              </ul>

              {canReady && (
                <div className="flex flex-wrap gap-2">
                  <button type="button" className={primaryButtonClass} onClick={() => void markPackaged()} disabled={busy}>
                    Confirm packaging complete
                  </button>
                  {detail.status === "packaged" && detail.fulfilment_method === "delivery" && (
                    <button type="button" className={buttonClass} style={borderStyle} onClick={() => void markReady("ready_for_dispatch")} disabled={busy}>
                      Ready for dispatch
                    </button>
                  )}
                  {detail.status === "packaged" && detail.fulfilment_method !== "delivery" && (
                    <button type="button" className={buttonClass} style={borderStyle} onClick={() => void markReady("ready_for_collection")} disabled={busy}>
                      Ready for collection
                    </button>
                  )}
                </div>
              )}

              <div>
                <h3 className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Packaging history</h3>
                <div className="mt-1">
                  <HistoryList events={detail.history} />
                </div>
              </div>
            </>
          )}
        </section>
      </div>

      {labelSheet.length > 0 && (
        <div className="fixed inset-0 z-50 overflow-y-auto bg-black/60 p-4">
          <style>{`@media print { body * { visibility: hidden; } #phase17-label-sheet, #phase17-label-sheet * { visibility: visible; } #phase17-label-sheet { position: absolute; inset: 0; background: #fff; } }`}</style>
          <div id="phase17-label-sheet" className="mx-auto max-w-4xl space-y-4 rounded-2xl bg-white p-5 text-black">
            <div className="flex flex-wrap items-center justify-between gap-2 print:hidden">
              <h2 className="text-lg font-bold">Meal labels</h2>
              <div className="flex gap-2">
                <button type="button" className={`${buttonClass} border-black/20 text-black`} onClick={() => window.print()}>
                  <Printer aria-hidden className="h-4 w-4" />
                  Print
                </button>
                <Tooltip label="Close the label sheet">
                  <button type="button" className={`${buttonClass} border-black/20 text-black`} onClick={() => setLabelSheet([])}>
                    <X aria-hidden className="h-4 w-4" />
                    Close
                  </button>
                </Tooltip>
              </div>
            </div>

            <div className="grid gap-3 sm:grid-cols-2">
              {labelSheet.map((label) => (
                <article key={label.label_code} className="break-inside-avoid rounded-xl border-2 border-black p-4">
                  <div className="flex items-start justify-between gap-2">
                    <div>
                      <p className="text-xs font-bold uppercase tracking-widest">{label.school_or_organisation ?? restaurantName}</p>
                      <p className="text-[11px]">{formatDateOnly(label.delivery_date)}</p>
                    </div>
                    <p className="text-[11px] font-mono">{label.label_code}</p>
                  </div>
                  <p className="mt-2 text-base font-bold">
                    {label.quantity} × {label.meal_description}
                  </p>
                  <p className="text-xs">
                    {[label.student_identifier, label.class_or_group].filter(Boolean).join(" · ") || "Batch package"}
                  </p>
                  {(label.allergens.length > 0 || label.dietary_requirements.length > 0) && (
                    <p className="mt-1 text-xs font-bold">
                      Dietary: {[...label.allergens, ...label.dietary_requirements].join(", ")}
                      {label.safety_critical ? " — SAFETY CRITICAL" : ""}
                    </p>
                  )}
                  {label.handling_instructions.length > 0 && <p className="text-xs">Handling: {label.handling_instructions.join(" · ")}</p>}
                  {label.cross_contact_instructions.length > 0 && <p className="text-xs">Cross-contact: {label.cross_contact_instructions.join(" · ")}</p>}
                  <p className="mt-2 text-[10px] leading-tight">{label.notice}</p>
                  <p className="mt-1 text-[10px] font-mono">{label.production_reference} · {label.batch_reference}</p>
                </article>
              ))}
            </div>
          </div>
        </div>
      )}
    </main>
  );
}
