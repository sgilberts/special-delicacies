import { useCallback, useEffect, useMemo, useState } from "react";
import { Link } from "react-router-dom";
import { AlertOctagon, ClipboardCheck, Package, RefreshCw, Search, Truck } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useConfirm, usePrompt } from "@/components/ui/ConfirmDialog";
import { useToast } from "@/components/ui/useToast";
import { DietaryWarningList, HistoryList, JobCard, SafetyFlags, StatusPill, warningHeadline } from "@/components/production/ProductionUi";
import {
  SOURCE_OPTIONS,
  STATUS_LABELS,
  borderStyle,
  buttonClass,
  cardClass,
  fieldClass,
  formatDateOnly,
  formatDateTime,
  primaryButtonClass,
  type ProductionJob,
  type ProductionJobDetail,
  type ProductionStaff,
  type ProductionSummary,
} from "@/components/production/productionTypes";

type Filters = {
  source_type: string;
  status: string;
  date: string;
  fulfilment_method: string;
  safety: boolean;
  overdue: boolean;
  station: string;
  search: string;
};

const emptyFilters: Filters = {
  source_type: "",
  status: "",
  date: "",
  fulfilment_method: "",
  safety: false,
  overdue: false,
  station: "",
  search: "",
};

function apiMessage(error: unknown, fallback: string): string {
  const response = (error as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response;
  const errors = response?.data?.errors;
  if (errors) {
    const first = Object.values(errors)[0];
    if (first?.length) return first[0];
  }
  return response?.data?.message ?? fallback;
}

export default function AdminProductionPage() {
  const { user } = useAuth();
  const confirm = useConfirm();
  const prompt = usePrompt();
  const { success, error: toastError } = useToast();

  const permissions = user?.permissions ?? [];
  const canManage = hasAnyPermission(permissions, ["production.manage"], user?.roles);
  const canUpdateStatus = hasAnyPermission(permissions, ["production.update_status"], user?.roles);
  const canAcknowledge = hasAnyPermission(permissions, ["production.acknowledge_safety_warnings"], user?.roles);
  const canAssign = hasAnyPermission(permissions, ["production.assign_station", "production.manage"], user?.roles);

  const [filters, setFilters] = useState<Filters>(emptyFilters);
  const [jobs, setJobs] = useState<ProductionJob[]>([]);
  const [total, setTotal] = useState(0);
  const [summary, setSummary] = useState<ProductionSummary | null>(null);
  const [staff, setStaff] = useState<ProductionStaff[]>([]);
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [detail, setDetail] = useState<ProductionJobDetail | null>(null);
  const [loading, setLoading] = useState(true);
  const [detailLoading, setDetailLoading] = useState(false);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const [stationDraft, setStationDraft] = useState("");
  const [staffDraft, setStaffDraft] = useState("");

  const loadQueue = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const params: Record<string, string | number | boolean> = { per_page: 50 };
      if (filters.source_type) params.source_type = filters.source_type;
      if (filters.status) params.status = filters.status;
      if (filters.date) params.date = filters.date;
      if (filters.fulfilment_method) params.fulfilment_method = filters.fulfilment_method;
      if (filters.station) params.station = filters.station;
      if (filters.search) params.search = filters.search;
      if (filters.safety) params.safety = true;
      if (filters.overdue) params.overdue = true;

      const response = await api.get<{ data: ProductionJob[]; meta: { total: number } }>("/admin/production", { params });
      setJobs(response.data.data);
      setTotal(response.data.meta.total);
    } catch (requestError) {
      setError(apiMessage(requestError, "The production queue could not be loaded. Check your permissions."));
    } finally {
      setLoading(false);
    }
  }, [filters]);

  const loadSummary = useCallback(async () => {
    try {
      const response = await api.get<{ data: ProductionSummary }>("/admin/production/summary");
      setSummary(response.data.data);
    } catch {
      setSummary(null);
    }
  }, []);

  const loadDetail = useCallback(async (id: number) => {
    setDetailLoading(true);
    try {
      const response = await api.get<{ data: ProductionJobDetail }>(`/admin/production/${id}`);
      setDetail(response.data.data);
      setStationDraft(response.data.data.kitchen_station ?? "");
      setStaffDraft(response.data.data.assigned_staff_id ? String(response.data.data.assigned_staff_id) : "");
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
    void loadSummary();
  }, [loadSummary]);

  useEffect(() => {
    if (canAssign) {
      api
        .get<{ data: ProductionStaff[] }>("/admin/production/staff")
        .then((response) => setStaff(response.data.data))
        .catch(() => setStaff([]));
    }
  }, [canAssign]);

  useEffect(() => {
    if (selectedId) void loadDetail(selectedId);
  }, [selectedId, loadDetail]);

  const refresh = useCallback(async () => {
    await Promise.all([loadQueue(), loadSummary()]);
    if (selectedId) await loadDetail(selectedId);
  }, [loadQueue, loadSummary, loadDetail, selectedId]);

  const statusCounts = summary?.counts ?? {};

  const statusOptions = useMemo(
    () => Object.entries(STATUS_LABELS).map(([value, label]) => ({ value, label })),
    [],
  );

  const act = async (action: () => Promise<unknown>, successMessage: string, fallback: string) => {
    setBusy(true);
    try {
      await action();
      success(successMessage);
      await refresh();
    } catch (requestError) {
      toastError(apiMessage(requestError, fallback));
    } finally {
      setBusy(false);
    }
  };

  const changeStatus = async (status: string) => {
    if (!detail) return;
    const consequential = status === "cancelled" || status === "completed";
    if (consequential) {
      const ok = await confirm({
        title: status === "cancelled" ? "Cancel this production job?" : "Mark this job completed?",
        message:
          status === "cancelled"
            ? `Cancelling ${detail.reference} stops kitchen work. The source order keeps its own commercial record.`
            : `Completing ${detail.reference} records the operational handover. It does not mark any invoice paid.`,
        confirmLabel: status === "cancelled" ? "Cancel job" : "Mark completed",
        tone: status === "cancelled" ? "danger" : "primary",
      });
      if (!ok) return;
    }
    await act(
      () => api.patch(`/admin/production/${detail.id}/status`, { status }),
      `${detail.reference} moved to ${STATUS_LABELS[status] ?? status}.`,
      "The production status could not be changed.",
    );
  };

  const acknowledge = async () => {
    if (!detail) return;
    const note = await prompt({
      title: "Acknowledge safety warnings",
      message: "Confirm you have read every safety-critical instruction on this job.",
      label: "Note (optional)",
      confirmLabel: "Acknowledge",
    });
    if (note === null) return;
    await act(
      () => api.post(`/admin/production/${detail.id}/acknowledge`, { note: note || undefined }),
      "Safety acknowledgement recorded.",
      "The acknowledgement could not be recorded.",
    );
  };

  const recordCollection = async () => {
    if (!detail) return;
    const note = await prompt({
      title: "Record collection handover",
      message: `Confirm the customer or representative collected ${detail.reference}. This records the handover; it does not change any payment.`,
      label: "Handover note (optional)",
      confirmLabel: "Record handover",
    });
    if (note === null) return;
    await act(
      () => api.post(`/admin/production/${detail.id}/collect`, { note: note || undefined }),
      "Collection handover recorded.",
      "The handover could not be recorded.",
    );
  };

  const recordQualityCheck = async (passed: boolean) => {
    if (!detail) return;
    await act(
      () => api.post(`/admin/production/${detail.id}/quality-check`, { passed }),
      passed ? "Quality check passed." : "Quality check recorded as failed.",
      "The quality check could not be recorded.",
    );
  };

  const saveAssignment = async () => {
    if (!detail) return;
    await act(
      () =>
        api.patch(`/admin/production/${detail.id}/assign`, {
          kitchen_station: stationDraft || null,
          assigned_staff_id: staffDraft ? Number(staffDraft) : null,
        }),
      "Assignment saved.",
      "The assignment could not be saved.",
    );
  };

  const generate = async () => {
    await act(
      () => api.post("/admin/production/generate", filters.date ? { date: filters.date } : {}),
      "Eligible orders were checked for production work.",
      "Production jobs could not be generated.",
    );
  };

  return (
    <main className="mx-auto max-w-7xl space-y-5 px-4 py-6 sm:px-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-[var(--color-text)]">Kitchen production queue</h1>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
            Every accepted restaurant, catering, corporate and school order in one operational queue. Financial records stay in their own modules.
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          {canManage && (
            <button type="button" className={buttonClass} style={borderStyle} onClick={() => void generate()} disabled={busy}>
              <RefreshCw aria-hidden className="h-4 w-4" />
              Generate jobs
            </button>
          )}
          <Link to="/admin/production/packaging" className={`${buttonClass} no-underline`} style={borderStyle}>
            <Package aria-hidden className="h-4 w-4" />
            Packaging
          </Link>
          <Link to="/admin/production/dispatch" className={`${buttonClass} no-underline`} style={borderStyle}>
            <Truck aria-hidden className="h-4 w-4" />
            Dispatch
          </Link>
        </div>
      </div>

      {summary && (
        <section className={`${cardClass} space-y-3`} style={borderStyle}>
          <div className="flex flex-wrap gap-2 text-xs font-semibold">
            {[
              ["Queued", statusCounts.queued ?? 0],
              ["Accepted", statusCounts.accepted ?? 0],
              ["Preparing", statusCounts.preparing ?? 0],
              ["Quality check", statusCounts.quality_check ?? 0],
              ["Ready for packaging", statusCounts.ready_for_packaging ?? 0],
              ["Packaged", statusCounts.packaged ?? 0],
              ["Ready", (statusCounts.ready_for_collection ?? 0) + (statusCounts.ready_for_dispatch ?? 0)],
              ["Completed", statusCounts.completed ?? 0],
            ].map(([label, value]) => (
              <span key={String(label)} className="rounded-full bg-[var(--color-surface-muted,rgba(0,0,0,0.05))] px-3 py-1 text-[var(--color-text-secondary)]">
                {label}: <strong className="text-[var(--color-text)]">{value}</strong>
              </span>
            ))}
            <span className="rounded-full border px-3 py-1 text-[var(--color-text)]" style={borderStyle}>
              Due today: <strong>{summary.today.due}</strong>
            </span>
            <span className="rounded-full bg-[var(--color-danger)]/10 px-3 py-1 text-[var(--color-danger)]">
              Overdue: <strong>{summary.overdue}</strong>
            </span>
            <span className="rounded-full bg-[var(--color-danger)]/10 px-3 py-1 text-[var(--color-danger)]">
              Open safety warnings: <strong>{summary.safety_critical_open}</strong>
            </span>
          </div>
          <div className="flex flex-wrap gap-2 text-xs text-[var(--color-text-secondary)]">
            <span>Awaiting packaging: {summary.awaiting_packaging}</span>
            <span>· Awaiting dispatch assignment: {summary.awaiting_dispatch_assignment}</span>
            <span>· In transit: {summary.in_transit}</span>
            <span>· Needs review: {summary.exceptions.requires_review}</span>
            <span>· Failed deliveries: {summary.exceptions.failed_deliveries}</span>
          </div>
          <p className="text-xs text-[var(--color-text-secondary)]">{summary.notice}</p>
        </section>
      )}

      <section className={`${cardClass} grid gap-3 sm:grid-cols-2 lg:grid-cols-4`} style={borderStyle}>
        <label className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
          Source
          <select
            aria-label="Filter by source"
            className={`${fieldClass} mt-1 w-full`}
            style={borderStyle}
            value={filters.source_type}
            onChange={(event) => setFilters({ ...filters, source_type: event.target.value })}
          >
            <option value="">All sources</option>
            {SOURCE_OPTIONS.map((option) => (
              <option key={option.value} value={option.value}>{option.label}</option>
            ))}
          </select>
        </label>

        <label className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
          Status
          <select
            aria-label="Filter by status"
            className={`${fieldClass} mt-1 w-full`}
            style={borderStyle}
            value={filters.status}
            onChange={(event) => setFilters({ ...filters, status: event.target.value })}
          >
            <option value="">All statuses</option>
            {statusOptions.map((option) => (
              <option key={option.value} value={option.value}>{option.label}</option>
            ))}
          </select>
        </label>

        <label className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
          Production date
          <input
            type="date"
            aria-label="Filter by production date"
            className={`${fieldClass} mt-1 w-full`}
            style={borderStyle}
            value={filters.date}
            onChange={(event) => setFilters({ ...filters, date: event.target.value })}
          />
        </label>

        <label className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
          Fulfilment
          <select
            aria-label="Filter by fulfilment method"
            className={`${fieldClass} mt-1 w-full`}
            style={borderStyle}
            value={filters.fulfilment_method}
            onChange={(event) => setFilters({ ...filters, fulfilment_method: event.target.value })}
          >
            <option value="">Any method</option>
            <option value="pickup">Customer pickup</option>
            <option value="collection">Collection</option>
            <option value="delivery">Delivery</option>
            <option value="service">On-site service</option>
          </select>
        </label>

        <label className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)] sm:col-span-2">
          Search
          <span className="mt-1 flex items-center gap-2">
            <Search aria-hidden className="h-4 w-4 text-[var(--color-text-secondary)]" />
            <input
              type="search"
              aria-label="Search production work"
              placeholder="Production reference, source reference or subject"
              className={`${fieldClass} w-full`}
              style={borderStyle}
              value={filters.search}
              onChange={(event) => setFilters({ ...filters, search: event.target.value })}
            />
          </span>
        </label>

        <label className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
          Kitchen station
          <input
            type="text"
            aria-label="Filter by kitchen station"
            placeholder="Any station"
            className={`${fieldClass} mt-1 w-full`}
            style={borderStyle}
            value={filters.station}
            onChange={(event) => setFilters({ ...filters, station: event.target.value })}
          />
        </label>

        <div className="flex flex-wrap items-end gap-3 text-sm">
          <label className="inline-flex items-center gap-2 font-semibold text-[var(--color-text)]">
            <input type="checkbox" aria-label="Only jobs with safety warnings" checked={filters.safety} onChange={(event) => setFilters({ ...filters, safety: event.target.checked })} />
            Safety warnings
          </label>
          <label className="inline-flex items-center gap-2 font-semibold text-[var(--color-text)]">
            <input type="checkbox" aria-label="Only overdue jobs" checked={filters.overdue} onChange={(event) => setFilters({ ...filters, overdue: event.target.checked })} />
            Overdue only
          </label>
          <button type="button" className={buttonClass} style={borderStyle} onClick={() => setFilters(emptyFilters)}>
            Clear
          </button>
        </div>
      </section>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}

      <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.15fr)]">
        <section className="space-y-3">
          <p className="text-sm text-[var(--color-text-secondary)]">
            {loading ? "Loading production work…" : `${total} production job${total === 1 ? "" : "s"} match this view.`}
          </p>
          {!loading && jobs.length === 0 && (
            <p className={`${cardClass} text-sm text-[var(--color-text-secondary)]`} style={borderStyle}>
              No production work matches these filters. Eligible orders are added when they reach their approved state.
            </p>
          )}
          <div className="space-y-3">
            {jobs.map((job) => (
              <JobCard key={job.id} job={job} selected={job.id === selectedId} onSelect={(selected) => setSelectedId(selected.id)} />
            ))}
          </div>
        </section>

        <section className={`${cardClass} space-y-4`} style={borderStyle}>
          {!selectedId && <p className="text-sm text-[var(--color-text-secondary)]">Select a production job to see its instructions and controls.</p>}
          {selectedId && detailLoading && <p className="text-sm text-[var(--color-text-secondary)]">Loading the production job…</p>}

          {detail && !detailLoading && (
            <>
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                  <h2 className="text-lg font-bold text-[var(--color-text)]">{detail.reference}</h2>
                  <p className="text-xs text-[var(--color-text-secondary)]">
                    {detail.source_type_label} · {detail.source_reference}
                    {detail.order_number ? ` · order ${detail.order_number}` : ""}
                  </p>
                </div>
                <StatusPill status={detail.status} label={detail.status_label} />
              </div>

              <div className="grid gap-2 text-sm sm:grid-cols-2">
                <p><span className="text-[var(--color-text-secondary)]">Subject:</span> {detail.organisation?.name ?? detail.subject_label ?? detail.customer_label ?? "—"}</p>
                <p><span className="text-[var(--color-text-secondary)]">Fulfilment:</span> {detail.fulfilment_method.replaceAll("_", " ")}</p>
                <p><span className="text-[var(--color-text-secondary)]">Required:</span> {detail.required_ready_at ? formatDateTime(detail.required_ready_at) : formatDateOnly(detail.fulfilment_date)}</p>
                <p><span className="text-[var(--color-text-secondary)]">Location:</span> {detail.location_label ?? detail.delivery_zone ?? "—"}</p>
                <p><span className="text-[var(--color-text-secondary)]">Station:</span> {detail.kitchen_station ?? "Unassigned"}</p>
                <p><span className="text-[var(--color-text-secondary)]">Assigned:</span> {detail.assigned_staff ?? "Unassigned"}</p>
              </div>

              <SafetyFlags job={detail} />

              {detail.requires_review && detail.review_reason && (
                <p className="rounded-xl border border-[var(--color-danger)] p-3 text-sm text-[var(--color-danger)]">
                  Review required: {detail.review_reason}
                </p>
              )}

              {detail.preparation_notes && (
                <div>
                  <h3 className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Preparation instructions</h3>
                  <p className="mt-1 whitespace-pre-line text-sm text-[var(--color-text)]">{detail.preparation_notes}</p>
                </div>
              )}

              <div>
                <h3 className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Items</h3>
                <ul className="mt-1 space-y-2">
                  {detail.items.map((item) => (
                    <li key={item.id} className="rounded-xl border p-3 text-sm" style={borderStyle}>
                      <div className="flex flex-wrap items-baseline justify-between gap-2">
                        <span className="font-semibold text-[var(--color-text)]">
                          {item.quantity} × {item.item_name}
                          {item.meal_type && <span className="ml-2 text-xs font-normal text-[var(--color-text-secondary)]">{item.meal_type}</span>}
                        </span>
                        <span className="text-xs text-[var(--color-text-secondary)]">
                          {item.label_code ? `Label ${item.label_code}` : "No label"}
                        </span>
                      </div>
                      {(item.student_label || item.meal_group_label) && (
                        <p className="text-xs text-[var(--color-text-secondary)]">
                          {[item.student_label, item.meal_group_label].filter(Boolean).join(" · ")}
                        </p>
                      )}
                      {item.dietary_profile && <p className="text-xs text-[var(--color-text-secondary)]">Dietary: {item.dietary_profile}</p>}
                      {item.notes && <p className="text-xs text-[var(--color-text-secondary)]">Notes: {item.notes}</p>}
                    </li>
                  ))}
                  {detail.items.length === 0 && <li className="text-sm text-[var(--color-danger)]">No items were captured for this job. Review the source order.</li>}
                </ul>
              </div>

              <div>
                <h3 className="flex items-center gap-2 text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">
                  <AlertOctagon aria-hidden className="h-3.5 w-3.5" />
                  Dietary and allergen safety
                </h3>
                <div className="mt-1 space-y-2">
                  {detail.dietary === null ? (
                    <p className="rounded-xl border p-3 text-sm text-[var(--color-text-secondary)]" style={borderStyle}>
                      Dietary detail is restricted. Ask a supervisor if you need it.
                    </p>
                  ) : detail.dietary.length === 0 ? (
                    <p className="rounded-xl border border-[var(--color-danger)] p-3 text-sm text-[var(--color-text)]">
                      {detail.dietary_notice}
                    </p>
                  ) : (
                    <>
                      <DietaryWarningList warnings={detail.dietary} />
                      <p className="text-xs text-[var(--color-text-secondary)]">{detail.dietary_notice}</p>
                    </>
                  )}
                </div>
                {canAcknowledge && detail.dietary && detail.dietary.length > 0 && (
                  <button type="button" className={`${buttonClass} mt-2`} style={borderStyle} onClick={() => void acknowledge()} disabled={busy}>
                    <ClipboardCheck aria-hidden className="h-4 w-4" />
                    Acknowledge safety warnings
                  </button>
                )}
              </div>

              {canUpdateStatus && detail.next_statuses.length > 0 && (
                <div>
                  <h3 className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Next operational step</h3>
                  <div className="mt-1 flex flex-wrap gap-2">
                    {/* Completion is never a plain status button: a collection job
                        completes through the recorded handover, a delivery through
                        the dispatch lane. */}
                    {detail.next_statuses
                      .filter((status) => status !== "completed")
                      .map((status) => (
                        <button
                          key={status}
                          type="button"
                          className={status === "cancelled" ? buttonClass : primaryButtonClass}
                          style={status === "cancelled" ? borderStyle : undefined}
                          onClick={() => void changeStatus(status)}
                          disabled={busy}
                        >
                          {STATUS_LABELS[status] ?? status}
                        </button>
                      ))}
                    {detail.status === "ready_for_collection" && (
                      <button type="button" className={primaryButtonClass} onClick={() => void recordCollection()} disabled={busy}>
                        <ClipboardCheck aria-hidden className="h-4 w-4" />
                        Record collection handover
                      </button>
                    )}
                  </div>
                  {detail.status === "quality_check" && (
                    <div className="mt-2 flex flex-wrap gap-2">
                      <button type="button" className={primaryButtonClass} onClick={() => void recordQualityCheck(true)} disabled={busy}>
                        Record quality check passed
                      </button>
                      <button type="button" className={buttonClass} style={borderStyle} onClick={() => void recordQualityCheck(false)} disabled={busy}>
                        Record quality check failed
                      </button>
                    </div>
                  )}
                </div>
              )}

              {canAssign && (
                <div className="rounded-xl border p-3" style={borderStyle}>
                  <h3 className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Assignment</h3>
                  <div className="mt-2 grid gap-2 sm:grid-cols-2">
                    <label className="text-xs font-semibold text-[var(--color-text-secondary)]">
                      Kitchen station
                      <input
                        type="text"
                        className={`${fieldClass} mt-1 w-full`}
                        style={borderStyle}
                        value={stationDraft}
                        onChange={(event) => setStationDraft(event.target.value)}
                        placeholder="e.g. Hot line"
                      />
                    </label>
                    <label className="text-xs font-semibold text-[var(--color-text-secondary)]">
                      Assigned staff
                      <select className={`${fieldClass} mt-1 w-full`} style={borderStyle} value={staffDraft} onChange={(event) => setStaffDraft(event.target.value)}>
                        <option value="">Unassigned</option>
                        {staff.map((member) => (
                          <option key={member.id} value={member.id}>{member.name}</option>
                        ))}
                      </select>
                    </label>
                  </div>
                  <button type="button" className={`${buttonClass} mt-2`} style={borderStyle} onClick={() => void saveAssignment()} disabled={busy}>
                    Save assignment
                  </button>
                </div>
              )}

              {detail.dietary && detail.dietary.length > 0 && (
                <p className="text-xs text-[var(--color-text-secondary)]">
                  Safety-critical warnings: {detail.dietary.filter((warning) => warning.severity === "safety_critical").map(warningHeadline).join(", ") || "none"}
                </p>
              )}

              <div>
                <h3 className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Production history</h3>
                <div className="mt-1">
                  <HistoryList events={detail.history} />
                </div>
              </div>
            </>
          )}
        </section>
      </div>
    </main>
  );
}
