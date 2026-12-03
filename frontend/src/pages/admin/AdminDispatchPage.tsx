import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { AlertTriangle, MapPin, RefreshCw, Truck, UserCheck } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { usePrompt } from "@/components/ui/ConfirmDialog";
import { useToast } from "@/components/ui/useToast";
import { HistoryList, JobCard, SafetyFlags } from "@/components/production/ProductionUi";
import {
  DISPATCH_LABELS,
  SOURCE_OPTIONS,
  borderStyle,
  buttonClass,
  cardClass,
  fieldClass,
  formatDateOnly,
  formatDateTime,
  primaryButtonClass,
  type DispatchStatus,
  type ProductionJob,
  type ProductionJobDetail,
  type ProductionStaff,
} from "@/components/production/productionTypes";

function apiMessage(error: unknown, fallback: string): string {
  const response = (error as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response;
  const errors = response?.data?.errors;
  if (errors) {
    const first = Object.values(errors)[0];
    if (first?.length) return first[0];
  }
  return response?.data?.message ?? fallback;
}

/** Forward-only operational steps offered for each current dispatch status. */
const NEXT_DISPATCH: Record<string, DispatchStatus[]> = {
  awaiting_dispatch: ["assigned"],
  assigned: ["collected_by_driver"],
  collected_by_driver: ["in_transit"],
  in_transit: ["delivered", "failed"],
  delivered: [],
  failed: ["awaiting_dispatch"],
};

export default function AdminDispatchPage() {
  const { user } = useAuth();
  const prompt = usePrompt();
  const { success, error: toastError } = useToast();

  const permissions = user?.permissions ?? [];
  const canAssign = hasAnyPermission(permissions, ["delivery.dispatch.assign"], user?.roles);
  const canUpdate = hasAnyPermission(permissions, ["delivery.dispatch.update_status", "delivery.dispatch.complete"], user?.roles);

  const [dispatchStatus, setDispatchStatus] = useState("");
  const [date, setDate] = useState("");
  const [sourceType, setSourceType] = useState("");
  const [jobs, setJobs] = useState<ProductionJob[]>([]);
  const [counts, setCounts] = useState<Record<string, number>>({});
  const [staff, setStaff] = useState<ProductionStaff[]>([]);
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [detail, setDetail] = useState<ProductionJobDetail | null>(null);
  const [assignee, setAssignee] = useState("");
  const [loading, setLoading] = useState(true);
  const [detailLoading, setDetailLoading] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  const loadQueue = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const params: Record<string, string | number> = { per_page: 50 };
      if (dispatchStatus) params.dispatch_status = dispatchStatus;
      if (date) params.date = date;
      if (sourceType) params.source_type = sourceType;
      const response = await api.get<{ data: ProductionJob[]; counts: Record<string, number> }>("/admin/production/dispatch", { params });
      setJobs(response.data.data);
      setCounts(response.data.counts);
    } catch (requestError) {
      setError(apiMessage(requestError, "The dispatch queue could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [dispatchStatus, date, sourceType]);

  const loadDetail = useCallback(async (id: number) => {
    setDetailLoading(true);
    try {
      const response = await api.get<{ data: ProductionJobDetail }>(`/admin/production/${id}`);
      setDetail(response.data.data);
      setAssignee(response.data.data.dispatch_assigned_to_id ? String(response.data.data.dispatch_assigned_to_id) : "");
    } catch (requestError) {
      setDetail(null);
      setError(apiMessage(requestError, "This delivery could not be opened."));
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

  useEffect(() => {
    if (canAssign) {
      api
        .get<{ data: ProductionStaff[] }>("/admin/production/staff")
        .then((response) => setStaff(response.data.data))
        .catch(() => setStaff([]));
    }
  }, [canAssign]);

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

  const assign = async () => {
    if (!detail || !assignee) {
      toastError("Choose a delivery staff member first.");
      return;
    }
    await act(
      () => api.post(`/admin/production/${detail.id}/dispatch/assign`, { assigned_to: Number(assignee) }),
      "Delivery assigned.",
      "The delivery could not be assigned.",
    );
  };

  const moveDispatch = async (target: DispatchStatus) => {
    if (!detail) return;
    let reason: string | null = null;
    if (target === "failed") {
      reason = await prompt({
        title: "Record a failed delivery",
        message: "Give the reason the delivery could not be completed. This has no financial effect.",
        label: "Reason",
        confirmLabel: "Record failure",
        tone: "danger",
      });
      if (reason === null) return;
      if (reason.trim().length < 3) {
        toastError("A reason is required for a failed delivery.");
        return;
      }
    }
    await act(
      () => api.patch(`/admin/production/${detail.id}/dispatch/status`, { dispatch_status: target, ...(reason ? { reason } : {}) }),
      `Delivery marked ${DISPATCH_LABELS[target] ?? target}.`,
      "The delivery status could not be changed.",
    );
  };

  return (
    <main className="mx-auto max-w-7xl space-y-5 px-4 py-6 sm:px-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <Link to="/admin/production" className="text-sm font-semibold text-[var(--color-accent)]">← Production queue</Link>
          <h1 className="mt-2 text-2xl font-bold text-[var(--color-text)]">Delivery dispatch</h1>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
            Packaged deliveries become dispatchable here. Each corporate or school delivery occurrence keeps its own record; delivery status never changes a payment.
          </p>
        </div>
        <Link to="/admin/production/packaging" className={`${buttonClass} no-underline`} style={borderStyle}>Packaging</Link>
      </div>

      <section className={`${cardClass} flex flex-wrap gap-2 text-xs font-semibold`} style={borderStyle}>
        {Object.entries(DISPATCH_LABELS).map(([value, label]) => (
          <span key={value} className="rounded-full bg-[var(--color-surface-muted,rgba(0,0,0,0.05))] px-3 py-1 text-[var(--color-text-secondary)]">
            {label}: <strong className="text-[var(--color-text)]">{counts[value] ?? 0}</strong>
          </span>
        ))}
      </section>

      <section className={`${cardClass} grid gap-3 sm:grid-cols-4`} style={borderStyle}>
        <label className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
          Dispatch status
          <select className={`${fieldClass} mt-1 w-full`} style={borderStyle} value={dispatchStatus} onChange={(event) => setDispatchStatus(event.target.value)}>
            <option value="">All</option>
            {Object.entries(DISPATCH_LABELS).map(([value, label]) => (
              <option key={value} value={value}>{label}</option>
            ))}
          </select>
        </label>
        <label className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
          Delivery date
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
          <button type="button" className={buttonClass} style={borderStyle} onClick={() => void loadQueue()}>
            <RefreshCw aria-hidden className="h-4 w-4" />
            Refresh
          </button>
        </div>
      </section>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}

      <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.15fr)]">
        <section className="space-y-3">
          <p className="text-sm text-[var(--color-text-secondary)]">
            {loading ? "Loading deliveries…" : `${jobs.length} delivery job${jobs.length === 1 ? "" : "s"} in this view.`}
          </p>
          {!loading && jobs.length === 0 && (
            <p className={`${cardClass} text-sm text-[var(--color-text-secondary)]`} style={borderStyle}>
              No deliveries match this view. A delivery appears once its packaging is complete.
            </p>
          )}
          {jobs.map((job) => (
            <JobCard key={job.id} job={job} selected={job.id === selectedId} onSelect={(selected) => setSelectedId(selected.id)} />
          ))}
        </section>

        <section className={`${cardClass} space-y-4`} style={borderStyle}>
          {!selectedId && <p className="text-sm text-[var(--color-text-secondary)]">Select a delivery to assign and track it.</p>}
          {selectedId && detailLoading && <p className="text-sm text-[var(--color-text-secondary)]">Loading the delivery…</p>}

          {detail && !detailLoading && (
            <>
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                  <h2 className="text-lg font-bold text-[var(--color-text)]">{detail.reference}</h2>
                  <p className="text-xs text-[var(--color-text-secondary)]">
                    {detail.source_type_label} · {detail.source_reference}
                  </p>
                </div>
                <span className="rounded-full bg-[var(--color-accent)]/15 px-3 py-1 text-xs font-bold text-[var(--color-text)]">
                  {detail.dispatch_status_label ?? "Not in dispatch"}
                </span>
              </div>

              <SafetyFlags job={detail} />

              <div className="grid gap-2 text-sm sm:grid-cols-2">
                <p><span className="text-[var(--color-text-secondary)]">Subject:</span> {detail.organisation?.name ?? detail.subject_label ?? detail.customer_label ?? "—"}</p>
                <p><span className="text-[var(--color-text-secondary)]">Delivery date:</span> {formatDateOnly(detail.fulfilment_date)}</p>
                <p><span className="text-[var(--color-text-secondary)]">Required by:</span> {detail.required_ready_at ? formatDateTime(detail.required_ready_at) : "—"}</p>
                <p><span className="text-[var(--color-text-secondary)]">Zone:</span> {detail.delivery_zone ?? "—"}</p>
                <p className="sm:col-span-2 inline-flex items-start gap-1">
                  <MapPin aria-hidden className="mt-0.5 h-4 w-4 text-[var(--color-text-secondary)]" />
                  <span>{detail.location_label ?? detail.delivery_instructions ?? "No delivery address recorded"}</span>
                </p>
                <p><span className="text-[var(--color-text-secondary)]">Driver:</span> {detail.dispatch_assigned_to ?? "Unassigned"}</p>
                <p><span className="text-[var(--color-text-secondary)]">Packages:</span> {detail.item_count} line{detail.item_count === 1 ? "" : "s"} · {detail.quantity_total} portion{detail.quantity_total === 1 ? "" : "s"}</p>
              </div>

              {detail.delivery_failure_reason && (
                <p className="rounded-xl border border-[var(--color-danger)] p-3 text-sm text-[var(--color-text)]">
                  <AlertTriangle aria-hidden className="mr-1 inline h-4 w-4" />
                  Failed delivery: {detail.delivery_failure_reason}
                </p>
              )}

              {canAssign && (
                <div className="rounded-xl border p-3" style={borderStyle}>
                  <h3 className="flex items-center gap-2 text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">
                    <UserCheck aria-hidden className="h-3.5 w-3.5" />
                    Assign delivery staff
                  </h3>
                  <div className="mt-2 flex flex-wrap items-end gap-2">
                    <label className="text-xs font-semibold text-[var(--color-text-secondary)]">
                      Delivery staff
                      <select className={`${fieldClass} mt-1 block`} style={borderStyle} value={assignee} onChange={(event) => setAssignee(event.target.value)}>
                        <option value="">Choose staff</option>
                        {staff.map((member) => (
                          <option key={member.id} value={member.id}>{member.name}</option>
                        ))}
                      </select>
                    </label>
                    <button type="button" className={buttonClass} style={borderStyle} onClick={() => void assign()} disabled={busy}>
                      <Truck aria-hidden className="h-4 w-4" />
                      {detail.dispatch_assigned_to_id ? "Reassign" : "Assign"}
                    </button>
                  </div>
                </div>
              )}

              {canUpdate && (
                <div>
                  <h3 className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Dispatch steps</h3>
                  <div className="mt-1 flex flex-wrap gap-2">
                    {(NEXT_DISPATCH[detail.dispatch_status ?? "awaiting_dispatch"] ?? []).map((target) => (
                      <button
                        key={target}
                        type="button"
                        className={target === "failed" ? buttonClass : primaryButtonClass}
                        style={target === "failed" ? borderStyle : undefined}
                        onClick={() => void moveDispatch(target)}
                        disabled={busy}
                      >
                        {DISPATCH_LABELS[target]}
                      </button>
                    ))}
                    {(NEXT_DISPATCH[detail.dispatch_status ?? "awaiting_dispatch"] ?? []).length === 0 && (
                      <p className="text-sm text-[var(--color-text-secondary)]">This delivery has reached its final dispatch state.</p>
                    )}
                  </div>
                  {!detail.dispatch_assigned_to_id && detail.dispatch_status === "awaiting_dispatch" && (
                    <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Assign delivery staff before the package leaves the kitchen.</p>
                  )}
                </div>
              )}

              <div>
                <h3 className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Delivery history</h3>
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
