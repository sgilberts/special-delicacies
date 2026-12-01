import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import {
  AlertTriangle,
  ChefHat,
  CheckCircle2,
  Clock,
  Flame,
  Layers,
  Package,
  Play,
  Plus,
  Radio,
  RefreshCw,
  Search,
  ShieldAlert,
  Utensils,
  X,
} from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useConfirm, usePrompt } from "@/components/ui/ConfirmDialog";
import { useToast } from "@/components/ui/useToast";
import { useKitchenRealTime } from "@/hooks/useKitchenRealTime";

type JobRow = {
  id: number;
  reference: string;
  source_type: string;
  source_type_label: string;
  source_reference: string | null;
  organisation: { name: string; reference: string } | null;
  subject_label: string | null;
  customer_label: string | null;
  fulfilment_method: string;
  fulfilment_date: string | null;
  required_ready_at: string | null;
  service_time: string | null;
  location_label: string | null;
  priority: string;
  status: string;
  status_label: string;
  kitchen_station: string | null;
  assigned_staff: string | null;
  assigned_staff_id: number | null;
  overdue: boolean;
  requires_review: boolean;
  safety_warning_count: number;
  has_safety_warnings: boolean;
  item_count: number;
  quantity_total: number;
  next_statuses: string[];
  timestamps: Record<string, string | null>;
  preparation_notes?: string | null;
};

type JobItem = {
  id: number;
  item_name: string;
  meal_type: string | null;
  quantity: number;
  student_label: string | null;
  meal_group_label: string | null;
  dietary_profile: string | null;
  notes: string | null;
  packaging_required: boolean;
  label_code: string | null;
};

type DietaryWarning = {
  id: number;
  subject_label: string | null;
  restriction_type: string | null;
  allergen: string | null;
  severity: string;
  ingredients_to_avoid: string | null;
  preparation_instructions: string | null;
  packaging_instructions: string | null;
  cross_contact_instructions: string | null;
  acknowledged_at: string | null;
};

type JobDetail = JobRow & {
  items: JobItem[];
  dietary: DietaryWarning[] | null;
  dietary_recorded: boolean;
  dietary_notice: string | null;
  history: Array<{
    id: number;
    event_type: string;
    previous_status: string | null;
    new_status: string | null;
    actor_label: string | null;
    note: string | null;
    created_at: string | null;
  }>;
};

type Summary = {
  counts: Record<string, number>;
  by_source: Record<string, { label: string; active: number }>;
  by_station: Array<{ station_id: number | null; label: string; active_jobs: number }>;
  alerts: { outstanding: number };
  safety_critical_open: number;
  notice: string;
};

type Station = {
  id: number;
  name: string;
  code: string;
  description: string | null;
  display_order: number;
  is_active: boolean;
  menu_categories: Array<{ id: number; name: string }>;
  staff: Array<{ id: number; name: string; is_active: boolean }>;
  active_jobs: number;
};

type Batch = {
  id: number;
  reference: string;
  status: string;
  status_label: string;
  station_label: string | null;
  planned_quantity: number;
  actual_quantity: number | null;
  exception_notes: string | null;
  created_at: string | null;
  sources: Array<{
    production_job_id: number;
    reference: string | null;
    source_type_label: string | null;
    subject_label: string | null;
    item_name: string | null;
    allocated_quantity: number;
    approved_quantity: number;
  }>;
};

type Alert = {
  id: number;
  status: string;
  reference: string | null;
  production_job_id: number | null;
  station: string | null;
  assigned_staff: string | null;
  production_status_label: string | null;
  expected_ready_at: string | null;
  delay_minutes: number | null;
  first_raised_at: string | null;
  acknowledged_by: string | null;
};

type StaffOption = { id: number; name: string };

const STAGE_TABS = [
  { key: "", label: "Live queue" },
  { key: "new", label: "New" },
  { key: "waiting", label: "Waiting" },
  { key: "preparing", label: "Preparing" },
  { key: "delayed", label: "Delayed" },
  { key: "awaiting_quality", label: "Quality" },
  { key: "packaging", label: "Packaging" },
  { key: "handover", label: "Handover" },
  { key: "completed", label: "Completed" },
];

const SOURCE_TABS = [
  { key: "", label: "All sources" },
  { key: "order", label: "Restaurant" },
  { key: "catering", label: "Catering" },
  { key: "corporate", label: "Corporate" },
  { key: "school", label: "School" },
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

function formatTime(value?: string | null): string {
  if (!value) return "No deadline";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "No deadline";
  return date.toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" });
}

function formatDate(value?: string | null): string {
  if (!value) return "No date";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "No date";
  return date.toLocaleDateString([], { day: "2-digit", month: "short" });
}

function elapsed(value?: string | null): string | null {
  if (!value) return null;
  const started = new Date(value).getTime();
  if (Number.isNaN(started)) return null;
  const minutes = Math.max(0, Math.floor((Date.now() - started) / 60000));
  return minutes < 60 ? `${minutes} min` : `${Math.floor(minutes / 60)} h ${minutes % 60} min`;
}

function statusTone(status: string): { bg: string; ink: string; label: string } {
  switch (status) {
    case "queued":
      return { bg: "rgba(43,169,221,0.14)", ink: "#1d7fa8", label: "New" };
    case "accepted":
      return { bg: "rgba(169,120,50,0.16)", ink: "var(--color-warning)", label: "Accepted" };
    case "preparing":
      return { bg: "rgba(189,112,72,0.18)", ink: "var(--color-accent)", label: "Preparing" };
    case "preparation_completed":
    case "quality_check":
      return { bg: "rgba(85,123,85,0.16)", ink: "var(--color-success)", label: "Quality check" };
    case "ready_for_packaging":
    case "packaged":
      return { bg: "rgba(85,123,85,0.16)", ink: "var(--color-success)", label: "Packaging" };
    case "ready_for_collection":
    case "ready_for_dispatch":
      return { bg: "rgba(85,123,85,0.22)", ink: "var(--color-success)", label: "Ready" };
    case "completed":
      return { bg: "rgba(85,123,85,0.22)", ink: "var(--color-success)", label: "Completed" };
    case "cancelled":
      return { bg: "rgba(184,76,69,0.16)", ink: "var(--color-danger)", label: "Cancelled" };
    default:
      return { bg: "var(--color-surface-secondary)", ink: "var(--color-text-secondary)", label: status };
  }
}

const cardClass = "rounded-2xl border bg-[var(--color-surface)]";
const borderStyle = { borderColor: "var(--color-border)" } as const;

export default function AdminKitchenDisplayPage() {
  const { user } = useAuth();
  const { success, error: toastError } = useToast();
  const confirm = useConfirm();
  const prompt = usePrompt();

  const permissions = user?.permissions ?? [];
  const can = (slugs: string[]) => hasAnyPermission(permissions, slugs, user?.roles);
  const canOperate = can(["kitchen.operate"]);
  const canQuality = can(["kitchen.quality_check"]);
  const canPack = can(["kitchen.packaging"]);
  const canHandover = can(["kitchen.handover"]);
  const canAssign = can(["kitchen.assign"]);
  const canManageStations = can(["kitchen.stations.manage"]);
  const canBatch = can(["kitchen.batches.manage"]);
  const canAlerts = can(["kitchen.alerts.manage"]);

  const [tab, setTab] = useState<"board" | "stations" | "batches" | "alerts">("board");
  const [stage, setStage] = useState("");
  const [sourceType, setSourceType] = useState("");
  const [stationFilter, setStationFilter] = useState("");
  const [search, setSearch] = useState("");

  const [summary, setSummary] = useState<Summary | null>(null);
  const [jobs, setJobs] = useState<JobRow[]>([]);
  const [stations, setStations] = useState<Station[]>([]);
  const [batches, setBatches] = useState<Batch[]>([]);
  const [alerts, setAlerts] = useState<Alert[]>([]);
  const [staff, setStaff] = useState<StaffOption[]>([]);
  const [categories, setCategories] = useState<Array<{ id: number; name: string }>>([]);

  const [loading, setLoading] = useState(true);
  const [busyId, setBusyId] = useState<number | null>(null);
  const [error, setError] = useState("");

  const [selected, setSelected] = useState<JobDetail | null>(null);
  const [detailLoading, setDetailLoading] = useState(false);
  const [staffDraft, setStaffDraft] = useState("");
  const [stationDraft, setStationDraft] = useState("");

  const [newStation, setNewStation] = useState({ name: "", description: "", categoryIds: [] as number[], staffIds: [] as number[] });
  const [newBatch, setNewBatch] = useState<{ stationId: string; notes: string; allocations: Array<{ jobId: number; reference: string; quantity: number }> }>({
    stationId: "",
    notes: "",
    allocations: [],
  });

  const stationIds = useMemo(() => stations.filter((station) => station.is_active).map((station) => station.id), [stations]);

  const loadBoard = useCallback(async () => {
    setError("");
    try {
      const params: Record<string, string | number> = { per_page: 50 };
      if (stage) params.stage = stage;
      if (sourceType) params.source_type = sourceType;
      if (stationFilter) params.station_id = stationFilter;
      if (search) params.search = search;

      const [queueResponse, summaryResponse] = await Promise.all([
        api.get<{ data: JobRow[] }>("/admin/kitchen/queue", { params }),
        api.get<{ data: Summary }>("/admin/kitchen/dashboard"),
      ]);

      setJobs(queueResponse.data.data ?? []);
      setSummary(summaryResponse.data.data ?? null);
    } catch (requestError) {
      setError(apiMessage(requestError, "The kitchen queue could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [stage, sourceType, stationFilter, search]);

  const loadStations = useCallback(async () => {
    try {
      const response = await api.get<{ data: Station[] }>("/admin/kitchen/stations");
      setStations(response.data.data ?? []);
    } catch {
      setStations([]);
    }
  }, []);

  const loadBatches = useCallback(async () => {
    try {
      const response = await api.get<{ data: Batch[] }>("/admin/kitchen/batches");
      setBatches(response.data.data ?? []);
    } catch {
      setBatches([]);
    }
  }, []);

  const loadAlerts = useCallback(async () => {
    try {
      const response = await api.get<{ data: Alert[] }>("/admin/kitchen/alerts");
      setAlerts(response.data.data ?? []);
    } catch {
      setAlerts([]);
    }
  }, []);

  const refreshAll = useCallback(async () => {
    await Promise.all([loadBoard(), loadStations(), loadBatches(), loadAlerts()]);
  }, [loadBoard, loadStations, loadBatches, loadAlerts]);

  useEffect(() => {
    void loadBoard();
  }, [loadBoard]);

  useEffect(() => {
    void loadStations();
    void loadBatches();
    void loadAlerts();
  }, [loadStations, loadBatches, loadAlerts]);

  useEffect(() => {
    if (!canAssign) return;
    void api
      .get<{ data: StaffOption[] }>("/admin/kitchen/staff")
      .then((response) => setStaff(response.data.data ?? []))
      .catch(() => setStaff([]));
  }, [canAssign]);

  useEffect(() => {
    if (!canManageStations) return;
    void api
      .get<{ data: Array<{ id: number; name: string }> }>("/admin/menu/categories")
      .then((response) => setCategories(response.data.data ?? []))
      .catch(() => setCategories([]));
  }, [canManageStations]);

  const refreshTimer = useRef<number | null>(null);
  const { connected } = useKitchenRealTime(
    useCallback(() => {
      if (refreshTimer.current) window.clearTimeout(refreshTimer.current);
      refreshTimer.current = window.setTimeout(() => {
        void refreshAll();
      }, 400);
    }, [refreshAll]),
    stationIds,
  );

  const openDetail = useCallback(async (id: number) => {
    setDetailLoading(true);
    try {
      const response = await api.get<{ data: JobDetail }>(`/admin/kitchen/queue/${id}`);
      setSelected(response.data.data);
      setStaffDraft(response.data.data.assigned_staff_id ? String(response.data.data.assigned_staff_id) : "");
      setStationDraft(response.data.data.kitchen_station ?? "");
    } catch (requestError) {
      toastError(apiMessage(requestError, "This preparation detail could not be opened."));
    } finally {
      setDetailLoading(false);
    }
  }, [toastError]);

  const runAction = useCallback(
    async (jobId: number, path: string, body?: Record<string, unknown>, successMessage?: string) => {
      setBusyId(jobId);
      try {
        await api.post(`/admin/kitchen/jobs/${jobId}/${path}`, body ?? {});
        if (successMessage) success(successMessage);
        await refreshAll();
        if (selected?.id === jobId) await openDetail(jobId);
      } catch (requestError) {
        toastError(apiMessage(requestError, "That action could not be completed."));
      } finally {
        setBusyId(null);
      }
    },
    [refreshAll, openDetail, selected?.id, success, toastError],
  );

  const acknowledgeWarnings = async () => {
    if (!selected) return;
    setBusyId(selected.id);
    try {
      await api.post(`/admin/production/${selected.id}/acknowledge`, {});
      success("Dietary warnings acknowledged.");
      await openDetail(selected.id);
      await refreshAll();
    } catch (requestError) {
      toastError(apiMessage(requestError, "The warnings could not be acknowledged."));
    } finally {
      setBusyId(null);
    }
  };

  const saveAssignment = async () => {
    if (!selected) return;
    setBusyId(selected.id);
    try {
      await api.patch(`/admin/kitchen/jobs/${selected.id}/assign`, {
        assigned_staff_id: staffDraft ? Number(staffDraft) : null,
        kitchen_station_id: stationDraft ? Number(stationDraft) : null,
      });
      success("Assignment saved.");
      await refreshAll();
      await openDetail(selected.id);
    } catch (requestError) {
      toastError(apiMessage(requestError, "The assignment could not be saved."));
    } finally {
      setBusyId(null);
    }
  };

  const recordProgress = async () => {
    if (!selected) return;
    const note = await prompt({ title: "Preparation progress", message: "Record a short progress note for the kitchen.", label: "Note" });
    if (!note) return;
    await runAction(selected.id, "progress", { note }, "Progress recorded.");
  };

  const handOver = async () => {
    if (!selected) return;
    const recipient = await prompt({
      title: "Record handover",
      message: "Record the receiving person or collection reference. A and is optional.",
      label: "Recipient reference",
      placeholder: "Collector name or reference",
      confirmLabel: "Record handover",
    });
    if (recipient === null) return;
    await runAction(selected.id, "handover", { recipient_reference: recipient || undefined }, "Handover recorded.");
  };

  const recordQuality = async (passed: boolean) => {
    if (!selected) return;
    const note = await prompt({
      title: passed ? "Pass quality check" : "Fail quality check",
      message: passed
        ? "Record the checks that were completed. The job moves to packaging."
        : "Record why the work failed. The job returns to preparation.",
      label: "Quality check note",
      tone: passed ? "primary" : "danger",
      confirmLabel: passed ? "Pass" : "Return for correction",
    });
    if (note === null) return;
    await runAction(selected.id, "quality-check", { passed, note: note || undefined },
      passed ? "Quality check passed." : "Work returned for correction.");
  };

  const createStation = async () => {
    if (!newStation.name.trim()) {
      toastError("Give the station a name.");
      return;
    }
    try {
      await api.post("/admin/kitchen/stations", {
        name: newStation.name.trim(),
        description: newStation.description || null,
        menu_category_ids: newStation.categoryIds,
        staff_ids: newStation.staffIds,
      });
      success("Station created.");
      setNewStation({ name: "", description: "", categoryIds: [], staffIds: [] });
      await loadStations();
    } catch (requestError) {
      toastError(apiMessage(requestError, "The station could not be created."));
    }
  };

  const toggleStation = async (station: Station) => {
    try {
      await api.patch(`/admin/kitchen/stations/${station.id}`, { is_active: !station.is_active });
      await loadStations();
    } catch (requestError) {
      toastError(apiMessage(requestError, "The station could not be updated."));
    }
  };

  const saveStationStaff = async (station: Station, userIds: number[]) => {
    try {
      await api.put(`/admin/kitchen/stations/${station.id}/staff`, { staff_ids: userIds });
      success("Station staffing updated.");
      await loadStations();
    } catch (requestError) {
      toastError(apiMessage(requestError, "Station staffing could not be updated."));
    }
  };

  const saveStationCategories = async (station: Station, categoryIds: number[]) => {
    try {
      await api.put(`/admin/kitchen/stations/${station.id}/categories`, { menu_category_ids: categoryIds });
      success("Station categories updated.");
      await loadStations();
    } catch (requestError) {
      toastError(apiMessage(requestError, "Station categories could not be updated."));
    }
  };

  const addBatchAllocation = (job: JobRow) => {
    setNewBatch((current) => {
      if (current.allocations.some((allocation) => allocation.jobId === job.id)) return current;
      return {
        ...current,
        allocations: [...current.allocations, { jobId: job.id, reference: job.reference, quantity: job.quantity_total }],
      };
    });
    success(`${job.reference} added to the batch.`);
  };

  const createBatch = async () => {
    if (newBatch.allocations.length === 0) {
      toastError("Add at least one production job to the batch.");
      return;
    }
    try {
      await api.post("/admin/kitchen/batches", {
        kitchen_station_id: newBatch.stationId ? Number(newBatch.stationId) : null,
        notes: newBatch.notes || null,
        allocations: newBatch.allocations.map((allocation) => ({
          production_job_id: allocation.jobId,
          allocated_quantity: allocation.quantity,
        })),
      });
      success("Batch created.");
      setNewBatch({ stationId: "", notes: "", allocations: [] });
      await loadBatches();
    } catch (requestError) {
      toastError(apiMessage(requestError, "The batch could not be created."));
    }
  };

  const completeBatch = async (batch: Batch) => {
    const value = await prompt({
      title: `Complete ${batch.reference}`,
      message: `Planned quantity: ${batch.planned_quantity}. Record the quantity actually prepared.`,
      label: "Actual quantity",
      confirmLabel: "Complete batch",
    });
    if (value === null) return;
    try {
      await api.post(`/admin/kitchen/batches/${batch.id}/complete`, { actual_quantity: Number(value) });
      success("Batch completed.");
      await loadBatches();
    } catch (requestError) {
      toastError(apiMessage(requestError, "The batch could not be completed."));
    }
  };

  const cancelBatch = async (batch: Batch) => {
    const reason = await prompt({
      title: `Cancel ${batch.reference}`,
      message: "Record why this batch is being cancelled. Source production jobs are unaffected.",
      label: "Reason",
      tone: "danger",
      confirmLabel: "Cancel batch",
    });
    if (!reason) return;
    try {
      await api.post(`/admin/kitchen/batches/${batch.id}/cancel`, { reason });
      success("Batch cancelled.");
      await loadBatches();
    } catch (requestError) {
      toastError(apiMessage(requestError, "The batch could not be cancelled."));
    }
  };

  const scanDelays = async () => {
    try {
      const response = await api.post<{ message: string }>("/admin/kitchen/alerts/scan");
      success(response.data?.message ?? "Delay scan complete.");
      await refreshAll();
    } catch (requestError) {
      toastError(apiMessage(requestError, "The delay scan could not run."));
    }
  };

  const acknowledgeAlert = async (alert: Alert) => {
    const note = await prompt({
      title: "Review delay",
      message: `${alert.reference ?? "Work"} is ${alert.delay_minutes ?? 0} minutes past its expected completion.`,
      label: "Review note",
      confirmLabel: "Acknowledge",
    });
    if (note === null) return;
    try {
      await api.post(`/admin/kitchen/alerts/${alert.id}/acknowledge`, { note: note || null });
      success("Delay reviewed.");
      await loadAlerts();
    } catch (requestError) {
      toastError(apiMessage(requestError, "The alert could not be acknowledged."));
    }
  };

  const counts = summary?.counts ?? {};
  const statCards = [
    { key: "new", label: "New work", value: counts.new ?? 0, icon: Plus },
    { key: "waiting", label: "Waiting to start", value: counts.waiting ?? 0, icon: Clock },
    { key: "preparing", label: "Preparing", value: counts.preparing ?? 0, icon: Flame },
    { key: "delayed", label: "Delayed", value: counts.delayed ?? 0, icon: AlertTriangle },
    { key: "quality", label: "Awaiting quality", value: counts.awaiting_quality ?? 0, icon: ShieldAlert },
    { key: "packaging", label: "Ready for packaging", value: counts.packaging ?? 0, icon: Package },
    { key: "handover", label: "Ready for handover", value: counts.handover ?? 0, icon: CheckCircle2 },
    { key: "completed", label: "Completed today", value: counts.completed_today ?? 0, icon: Utensils },
  ];

  return (
    <div className="mx-auto w-full max-w-[1600px] px-4 py-6 sm:px-6 lg:px-8">
      <header className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
        <div>
          <p className="text-xs font-semibold uppercase tracking-[0.22em] text-[var(--color-text-secondary)]">Phase 23</p>
          <h1 className="mt-1 flex items-center gap-3 text-2xl font-semibold text-[var(--color-text)] sm:text-3xl">
            <ChefHat className="h-7 w-7 text-[var(--color-accent)]" aria-hidden="true" />
            Kitchen Command Centre
          </h1>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
            Live preparation work from every confirmed order, catering, corporate and school source.
          </p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <span
            className="inline-flex items-center gap-2 rounded-full border px-3 py-2 text-xs font-semibold"
            style={{ ...borderStyle, color: connected ? "var(--color-success)" : "var(--color-warning)" }}
          >
            <Radio className="h-4 w-4" aria-hidden="true" />
            {connected ? "Live" : "Reconnecting"}
          </span>
          <button
            type="button"
            onClick={() => void refreshAll()}
            className="inline-flex min-h-11 items-center gap-2 rounded-xl border px-4 text-sm font-semibold"
            style={borderStyle}
          >
            <RefreshCw className="h-4 w-4" aria-hidden="true" /> Refresh
          </button>
          {canAlerts && (
            <button
              type="button"
              onClick={async () => {
                try {
                  const response = await api.post<{ message?: string }>("/admin/kitchen/alerts/scan", {});
                  success(response.data.message ?? "Delay scan complete.");
                  await refreshAll();
                } catch (requestError) {
                  toastError(apiMessage(requestError, "The delay scan failed."));
                }
              }}
              className="inline-flex min-h-11 items-center gap-2 rounded-xl px-4 text-sm font-semibold text-[var(--color-on-accent)]"
              style={{ background: "var(--color-accent)" }}
            >
              <AlertTriangle className="h-4 w-4" aria-hidden="true" /> Scan delays
            </button>
          )}
        </div>
      </header>

      {error && (
        <div className="mt-4 rounded-xl border px-4 py-3 text-sm" style={{ borderColor: "var(--color-danger)", color: "var(--color-danger)" }}>
          {error}
        </div>
      )}

      <nav className="mt-5 flex gap-2 overflow-x-auto pb-1" aria-label="Kitchen sections">
        {[
          { key: "board", label: "Command centre" },
          { key: "stations", label: "Stations" },
          { key: "batches", label: "Batches" },
          { key: "alerts", label: `Alerts${summary?.alerts.outstanding ? ` (${summary.alerts.outstanding})` : ""}` },
        ].map((item) => (
          <button
            key={item.key}
            type="button"
            onClick={() => setTab(item.key as typeof tab)}
            className="min-h-11 rounded-xl px-4 text-sm font-semibold"
            style={{
              background: tab === item.key ? "var(--color-accent)" : "var(--color-surface)",
              color: tab === item.key ? "var(--color-on-accent)" : "var(--color-text)",
              border: `1px solid var(--color-border)`,
            }}
          >
            {item.label}
          </button>
        ))}
      </nav>

      {tab === "board" && (
        <>
          <section className="mt-5 grid grid-cols-2 gap-3 md:grid-cols-4 xl:grid-cols-8" aria-label="Kitchen summary">
            {statCards.map((card) => {
              const Icon = card.icon;
              const isDelayed = card.key === "delayed";
              return (
                <div key={card.key} className={`${cardClass} p-4`} style={borderStyle}>
                  <div className="flex items-center justify-between">
                    <span className="text-[11px] font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">{card.label}</span>
                    <Icon className="h-4 w-4" style={{ color: isDelayed ? "var(--color-danger)" : "var(--color-accent)" }} aria-hidden="true" />
                  </div>
                  <p className="mt-2 text-3xl font-semibold" style={{ color: isDelayed && card.value > 0 ? "var(--color-danger)" : "var(--color-text)" }}>
                    {card.value}
                  </p>
                </div>
              );
            })}
          </section>

          {summary && summary.safety_critical_open > 0 && (
            <div
              className="mt-4 flex items-center gap-3 rounded-xl border px-4 py-3 text-sm font-semibold"
              style={{ borderColor: "var(--color-danger)", color: "var(--color-danger)" }}
            >
              <ShieldAlert className="h-5 w-5" aria-hidden="true" />
              {summary.safety_critical_open} active job(s) carry safety-critical dietary instructions.
            </div>
          )}

          <div className="mt-5 flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
            <div className="flex flex-wrap gap-2">
              {STAGE_TABS.map((item) => (
                <button
                  key={item.key || "live"}
                  type="button"
                  onClick={() => setStage(item.key)}
                  className="min-h-10 rounded-full border px-3 text-xs font-semibold"
                  style={{
                    ...borderStyle,
                    background: stage === item.key ? "var(--color-surface-secondary)" : "transparent",
                    color: stage === item.key ? "var(--color-text)" : "var(--color-text-secondary)",
                  }}
                >
                  {item.label}
                </button>
              ))}
            </div>
            <div className="flex flex-wrap items-center gap-2">
              <select
                value={sourceType}
                onChange={(event) => setSourceType(event.target.value)}
                className="min-h-10 rounded-xl border bg-[var(--color-surface)] px-3 text-sm"
                style={borderStyle}
                aria-label="Filter by order category"
              >
                {SOURCE_TABS.map((item) => (
                  <option key={item.key || "all"} value={item.key}>{item.label}</option>
                ))}
              </select>
              <select
                value={stationFilter}
                onChange={(event) => setStationFilter(event.target.value)}
                className="min-h-10 rounded-xl border bg-[var(--color-surface)] px-3 text-sm"
                style={borderStyle}
                aria-label="Filter by station"
              >
                <option value="">All stations</option>
                {stations.map((station) => (
                  <option key={station.id} value={station.id}>{station.name}</option>
                ))}
              </select>
              <label className="flex min-h-10 items-center gap-2 rounded-xl border px-3" style={borderStyle}>
                <Search className="h-4 w-4 text-[var(--color-text-secondary)]" aria-hidden="true" />
                <input
                  value={search}
                  onChange={(event) => setSearch(event.target.value)}
                  placeholder="Reference or subject"
                  className="w-40 bg-transparent text-sm outline-none"
                  aria-label="Search preparation work"
                />
              </label>
            </div>
          </div>

          <section className="mt-4 grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3" aria-label="Live preparation queue">
            {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading preparation work…</p>}
            {!loading && jobs.length === 0 && (
              <div className={`${cardClass} p-8 text-center md:col-span-2 xl:col-span-3`} style={borderStyle}>
                <ChefHat className="mx-auto h-8 w-8 text-[var(--color-text-secondary)]" aria-hidden="true" />
                <p className="mt-3 text-sm font-semibold">No preparation work in this view</p>
                <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                  Work appears here once a confirmed order or production commitment is generated for the kitchen.
                </p>
              </div>
            )}
            {jobs.map((job) => {
              const tone = statusTone(job.status);
              return (
                <article
                  key={job.id}
                  className={`${cardClass} p-4`}
                  style={{ ...borderStyle, borderLeftWidth: job.overdue ? 5 : 1, borderLeftColor: job.overdue ? "var(--color-danger)" : "var(--color-border)" }}
                >
                  <div className="flex items-start justify-between gap-2">
                    <div>
                      <p className="font-mono text-xs text-[var(--color-text-secondary)]">{job.reference}</p>
                      <h3 className="mt-1 text-base font-semibold">{job.subject_label || job.customer_label || job.source_type_label}</h3>
                      <p className="text-xs text-[var(--color-text-secondary)]">
                        {job.source_type_label}
                        {job.organisation ? ` · ${job.organisation.name}` : ""}
                      </p>
                    </div>
                    <span className="rounded-full px-2.5 py-1 text-[11px] font-semibold" style={{ background: tone.bg, color: tone.ink }}>
                      {tone.label}
                    </span>
                  </div>

                  <div className="mt-3 flex flex-wrap gap-2 text-xs">
                    <span className="rounded-lg px-2 py-1" style={{ background: "var(--color-surface-secondary)" }}>
                      {job.item_count} line(s) · {job.quantity_total} portion(s)
                    </span>
                    <span className="rounded-lg px-2 py-1" style={{ background: "var(--color-surface-secondary)" }}>
                      {job.kitchen_station || "Unassigned station"}
                    </span>
                    {job.assigned_staff && (
                      <span className="rounded-lg px-2 py-1" style={{ background: "var(--color-surface-secondary)" }}>
                        {job.assigned_staff}
                      </span>
                    )}
                  </div>

                  <div className="mt-3 flex items-center justify-between text-xs">
                    <span style={{ color: job.overdue ? "var(--color-danger)" : "var(--color-text-secondary)" }}>
                      <Clock className="mr-1 inline h-3.5 w-3.5" aria-hidden="true" />
                      {formatDate(job.fulfilment_date)} · {formatTime(job.required_ready_at)}
                      {job.overdue ? " · Overdue" : ""}
                    </span>
                    {job.timestamps?.preparation_started_at && (
                      <span className="text-[var(--color-text-secondary)]">Elapsed {elapsed(job.timestamps.preparation_started_at)}</span>
                    )}
                  </div>

                  {job.safety_warning_count > 0 && (
                    <p
                      className="mt-3 flex items-center gap-2 rounded-lg px-2 py-1.5 text-xs font-semibold"
                      style={{ background: "rgba(184,76,69,0.12)", color: "var(--color-danger)" }}
                    >
                      <ShieldAlert className="h-4 w-4" aria-hidden="true" />
                      {job.safety_warning_count} safety-critical dietary instruction(s)
                    </p>
                  )}
                  {job.requires_review && (
                    <p className="mt-2 rounded-lg px-2 py-1.5 text-xs font-semibold" style={{ background: "rgba(169,120,50,0.16)", color: "var(--color-warning)" }}>
                      Held for review after a late change
                    </p>
                  )}

                  <div className="mt-3 flex flex-wrap gap-2">
                    <button
                      type="button"
                      onClick={() => void openDetail(job.id)}
                      className="min-h-10 flex-1 rounded-xl border px-3 text-sm font-semibold"
                      style={borderStyle}
                    >
                      Open
                    </button>
                    {canOperate && job.status === "queued" && (
                      <ActionButton label="Acknowledge" icon={CheckCircle2} busy={busyId === job.id} onClick={() => void runAction(job.id, "acknowledge", undefined, "Work acknowledged.")} />
                    )}
                    {canOperate && job.status === "accepted" && (
                      <ActionButton label="Start" icon={Play} busy={busyId === job.id} onClick={() => void runAction(job.id, "start", undefined, "Preparation started.")} />
                    )}
                    {canOperate && job.status === "preparing" && (
                      <ActionButton label="Complete" icon={CheckCircle2} busy={busyId === job.id} onClick={() => void runAction(job.id, "complete", undefined, "Preparation completed.")} />
                    )}
                    {canOperate && job.status === "preparation_completed" && (
                      <ActionButton label="To quality" icon={ShieldAlert} busy={busyId === job.id} onClick={() => void runAction(job.id, "quality", undefined, "Sent to quality check.")} />
                    )}
                    {canQuality && job.status === "quality_check" && (
                      <ActionButton
                        label="Check"
                        icon={ShieldAlert}
                        busy={busyId === job.id}
                        onClick={() => {
                          void openDetail(job.id);
                        }}
                      />
                    )}
                    {canPack && job.status === "ready_for_packaging" && (
                      <ActionButton label="Packaging" icon={Package} busy={busyId === job.id} onClick={() => void runAction(job.id, "packaging/start", undefined, "Packaging started.")} />
                    )}
                    {canPack && job.status === "packaged" && (
                      <ActionButton label="Packed" icon={Package} busy={busyId === job.id} onClick={() => void runAction(job.id, "packaging/complete", undefined, "Packaging completed.")} />
                    )}
                    {canHandover && (job.status === "ready_for_collection" || job.status === "ready_for_dispatch") && (
                      <ActionButton label="Handover" icon={CheckCircle2} busy={busyId === job.id} onClick={() => void openDetail(job.id)} />
                    )}
                    {canBatch && !["completed", "cancelled"].includes(job.status) && (
                      <button
                        type="button"
                        onClick={() => addBatchAllocation(job)}
                        className="inline-flex min-h-10 items-center gap-1 rounded-xl border px-3 text-xs font-semibold"
                        style={borderStyle}
                        title="Add to batch"
                      >
                        <Layers className="h-4 w-4" aria-hidden="true" /> Batch
                      </button>
                    )}
                  </div>
                </article>
              );
            })}
          </section>
        </>
      )}

      {tab === "stations" && (
        <section className="mt-5 grid grid-cols-1 gap-4 xl:grid-cols-3">
          <div className="xl:col-span-2 space-y-3">
            {stations.length === 0 && (
              <div className={`${cardClass} p-6 text-sm text-[var(--color-text-secondary)]`} style={borderStyle}>
                No stations have been configured yet. Create the stations your kitchen actually uses.
              </div>
            )}
            {stations.map((station) => (
              <article key={station.id} className={`${cardClass} p-4`} style={borderStyle}>
                <div className="flex items-start justify-between gap-3">
                  <div>
                    <h3 className="text-base font-semibold">{station.name}</h3>
                    <p className="text-xs text-[var(--color-text-secondary)]">{station.description || "No description"}</p>
                  </div>
                  <div className="flex items-center gap-2">
                    <span className="rounded-full px-2.5 py-1 text-[11px] font-semibold" style={{ background: "var(--color-surface-secondary)" }}>
                      {station.active_jobs} active
                    </span>
                    {canManageStations && (
                      <button
                        type="button"
                        onClick={() => void toggleStation(station)}
                        className="min-h-9 rounded-lg border px-3 text-xs font-semibold"
                        style={borderStyle}
                      >
                        {station.is_active ? "Deactivate" : "Activate"}
                      </button>
                    )}
                  </div>
                </div>

                <div className="mt-3 grid gap-3 md:grid-cols-2">
                  <div>
                    <p className="text-[11px] font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">Menu categories</p>
                    <div className="mt-1 flex flex-wrap gap-1.5">
                      {station.menu_categories.length === 0 && <span className="text-xs text-[var(--color-text-secondary)]">Not mapped</span>}
                      {station.menu_categories.map((category) => (
                        <span key={category.id} className="rounded-lg px-2 py-1 text-xs" style={{ background: "var(--color-surface-secondary)" }}>
                          {category.name}
                        </span>
                      ))}
                    </div>
                  </div>
                  <div>
                    <p className="text-[11px] font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">Rostered staff</p>
                    <div className="mt-1 flex flex-wrap gap-1.5">
                      {station.staff.length === 0 && <span className="text-xs text-[var(--color-text-secondary)]">No staff assigned</span>}
                      {station.staff.map((member) => (
                        <span key={member.id} className="rounded-lg px-2 py-1 text-xs" style={{ background: "var(--color-surface-secondary)" }}>
                          {member.name}
                        </span>
                      ))}
                    </div>
                  </div>
                </div>

                {canAssign && (
                  <div className="mt-3 flex flex-wrap gap-2">
                    {staff.map((member) => {
                      const assigned = station.staff.some((existing) => existing.id === member.id);
                      return (
                        <button
                          key={member.id}
                          type="button"
                          onClick={() =>
                            void saveStationStaff(
                              station,
                              assigned
                                ? station.staff.filter((existing) => existing.id !== member.id).map((existing) => existing.id)
                                : [...station.staff.map((existing) => existing.id), member.id],
                            )
                          }
                          className="min-h-9 rounded-lg border px-2.5 text-xs font-semibold"
                          style={{
                            ...borderStyle,
                            background: assigned ? "var(--color-accent)" : "transparent",
                            color: assigned ? "var(--color-on-accent)" : "var(--color-text)",
                          }}
                        >
                          {member.name}
                        </button>
                      );
                    })}
                  </div>
                )}

                {canManageStations && categories.length > 0 && (
                  <div className="mt-2 flex flex-wrap gap-2">
                    {categories.map((category) => {
                      const mapped = station.menu_categories.some((existing) => existing.id === category.id);
                      return (
                        <button
                          key={category.id}
                          type="button"
                          onClick={() =>
                            void saveStationCategories(
                              station,
                              mapped
                                ? station.menu_categories.filter((existing) => existing.id !== category.id).map((existing) => existing.id)
                                : [...station.menu_categories.map((existing) => existing.id), category.id],
                            )
                          }
                          className="min-h-9 rounded-lg border px-2.5 text-[11px] font-semibold"
                          style={{
                            ...borderStyle,
                            background: mapped ? "var(--color-surface-secondary)" : "transparent",
                            color: "var(--color-text-secondary)",
                          }}
                        >
                          {mapped ? "✓ " : "+ "}
                          {category.name}
                        </button>
                      );
                    })}
                  </div>
                )}
              </article>
            ))}
          </div>

          {canManageStations && (
            <div className={`${cardClass} h-fit p-4`} style={borderStyle}>
              <h3 className="text-base font-semibold">New station</h3>
              <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                Stations are configured by the restaurant. Nothing is created automatically.
              </p>
              <input
                value={newStation.name}
                onChange={(event) => setNewStation((current) => ({ ...current, name: event.target.value }))}
                placeholder="Station name"
                className="mt-3 min-h-11 w-full rounded-xl border bg-[var(--color-surface)] px-3 text-sm"
                style={borderStyle}
              />
              <input
                value={newStation.description}
                onChange={(event) => setNewStation((current) => ({ ...current, description: event.target.value }))}
                placeholder="Description (optional)"
                className="mt-2 min-h-11 w-full rounded-xl border bg-[var(--color-surface)] px-3 text-sm"
                style={borderStyle}
              />
              <button
                type="button"
                onClick={() => void createStation()}
                className="mt-3 min-h-11 w-full rounded-xl text-sm font-semibold"
                style={{ background: "var(--color-accent)", color: "var(--color-on-accent)" }}
              >
                Create station
              </button>
            </div>
          )}
        </section>
      )}

      {tab === "batches" && (
        <section className="mt-5 grid grid-cols-1 gap-4 xl:grid-cols-3">
          <div className="xl:col-span-2 space-y-3">
            {batches.length === 0 && (
              <div className={`${cardClass} p-6 text-sm text-[var(--color-text-secondary)]`} style={borderStyle}>
                No batch preparation runs yet. Add work from the live queue to build a batch.
              </div>
            )}
            {batches.map((batch) => (
              <article key={batch.id} className={`${cardClass} p-4`} style={borderStyle}>
                <div className="flex items-start justify-between">
                  <div>
                    <p className="font-mono text-xs text-[var(--color-text-secondary)]">{batch.reference}</p>
                    <h3 className="text-base font-semibold">{batch.status_label}</h3>
                  </div>
                  <p className="text-sm font-semibold">
                    {batch.actual_quantity ?? batch.planned_quantity}
                    {batch.actual_quantity !== null ? " prepared" : " planned"}
                  </p>
                </div>
                <ul className="mt-2 space-y-1 text-xs text-[var(--color-text-secondary)]">
                  {batch.sources.map((source, index) => (
                    <li key={`${batch.id}-${index}`}>
                      {source.reference} · {source.subject_label || source.source_type_label} · {source.item_name || "All items"} ·{" "}
                      {source.allocated_quantity} of {source.approved_quantity}
                    </li>
                  ))}
                </ul>
                {batch.exception_notes && (
                  <p className="mt-2 rounded-lg px-2 py-1 text-xs" style={{ background: "rgba(169,120,50,0.14)", color: "var(--color-warning)" }}>
                    Exception: {batch.exception_notes}
                  </p>
                )}
                {canBatch && batch.status === "planned" && (
                  <button
                    type="button"
                    onClick={async () => {
                      try {
                        await api.post(`/admin/kitchen/batches/${batch.id}/start`, {});
                        success("Batch started.");
                        await loadBatches();
                      } catch (requestError) {
                        toastError(apiMessage(requestError, "The batch could not be started."));
                      }
                    }}
                    className="mt-3 min-h-10 rounded-xl border px-3 text-sm font-semibold"
                    style={borderStyle}
                  >
                    Start batch
                  </button>
                )}
                {canBatch && batch.status === "in_progress" && (
                  <button
                    type="button"
                    onClick={() => void completeBatch(batch)}
                    className="mt-3 min-h-10 rounded-xl px-3 text-sm font-semibold"
                    style={{ background: "var(--color-accent)", color: "var(--color-on-accent)" }}
                  >
                    Complete batch
                  </button>
                )}
              </article>
            ))}
          </div>

          <div className={`${cardClass} h-fit p-4`} style={borderStyle}>
            <h3 className="text-base font-semibold">Build a batch</h3>
            <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
              Add work from the live queue. Every source keeps its own quantity and destination.
            </p>
            <select
              value={newBatch.stationId}
              onChange={(event) => setNewBatch((current) => ({ ...current, stationId: event.target.value }))}
              className="mt-3 min-h-11 w-full rounded-xl border bg-[var(--color-surface)] px-3 text-sm"
              style={borderStyle}
            >
              <option value="">No station</option>
              {stations.filter((station) => station.is_active).map((station) => (
                <option key={station.id} value={station.id}>{station.name}</option>
              ))}
            </select>
            <div className="mt-3 space-y-2">
              {newBatch.allocations.length === 0 && <p className="text-xs text-[var(--color-text-secondary)]">No work selected yet.</p>}
              {newBatch.allocations.map((allocation) => (
                <div key={allocation.jobId} className="flex items-center justify-between gap-2 rounded-lg px-2 py-1 text-xs" style={{ background: "var(--color-surface-secondary)" }}>
                  <span className="font-mono">{allocation.reference}</span>
                  <input
                    type="number"
                    min={0}
                    step="0.001"
                    value={allocation.quantity}
                    onChange={(event) =>
                      setNewBatch((current) => ({
                        ...current,
                        allocations: current.allocations.map((row) =>
                          row.jobId === allocation.jobId ? { ...row, quantity: Number(event.target.value) } : row,
                        ),
                      }))
                    }
                    className="w-20 rounded-md border bg-[var(--color-surface)] px-2 py-1 text-right"
                    style={borderStyle}
                    aria-label={`Quantity for ${allocation.reference}`}
                  />
                  <button
                    type="button"
                    onClick={() => setNewBatch((current) => ({ ...current, allocations: current.allocations.filter((row) => row.jobId !== allocation.jobId) }))}
                    aria-label={`Remove ${allocation.reference}`}
                  >
                    <X className="h-4 w-4" aria-hidden="true" />
                  </button>
                </div>
              ))}
            </div>
            <button
              type="button"
              onClick={() => void createBatch()}
              className="mt-3 min-h-11 w-full rounded-xl text-sm font-semibold"
              style={{ background: "var(--color-accent)", color: "var(--color-on-accent)" }}
            >
              Create batch
            </button>
          </div>
        </section>
      )}

      {tab === "alerts" && (
        <section className="mt-5 space-y-3">
          {alerts.length === 0 && (
            <div className={`${cardClass} p-6 text-sm text-[var(--color-text-secondary)]`} style={borderStyle}>
              No outstanding delay alerts. Delays are raised from the deadline each job already carries.
            </div>
          )}
          {alerts.map((alert) => (
            <article key={alert.id} className={`${cardClass} flex flex-col gap-2 p-4 md:flex-row md:items-center md:justify-between`} style={borderStyle}>
              <div>
                <p className="font-mono text-xs text-[var(--color-text-secondary)]">{alert.reference}</p>
                <h3 className="text-sm font-semibold">
                  {alert.station || "Unassigned station"} · {alert.production_status_label}
                  {alert.assigned_staff ? ` · ${alert.assigned_staff}` : ""}
                </h3>
                <p className="text-xs" style={{ color: "var(--color-danger)" }}>
                  {alert.delay_minutes ?? 0} minutes past expected completion
                  {alert.acknowledged_by ? ` · reviewed by ${alert.acknowledged_by}` : ""}
                </p>
              </div>
              {canAlerts && alert.status === "open" && (
                <button
                  type="button"
                  onClick={() => void completeAlert(alert)}
                  className="min-h-10 rounded-xl border px-3 text-sm font-semibold"
                  style={borderStyle}
                >
                  Review delay
                </button>
              )}
            </article>
          ))}
        </section>
      )}

      {(selected || detailLoading) && (
        <div className="fixed inset-0 z-50 flex justify-end bg-black/40" role="dialog" aria-modal="true" aria-label="Preparation detail">
          <div className="h-full w-full max-w-2xl overflow-y-auto bg-[var(--color-surface)] p-5">
            <div className="flex items-start justify-between">
              <div>
                <p className="font-mono text-xs text-[var(--color-text-secondary)]">{selected?.reference ?? "Loading…"}</p>
                <h2 className="mt-1 text-xl font-semibold">{selected?.subject_label || selected?.customer_label || "Preparation detail"}</h2>
                <p className="text-xs text-[var(--color-text-secondary)]">
                  {selected?.source_type_label}
                  {selected?.organisation ? ` · ${selected.organisation.name}` : ""}
                </p>
              </div>
              <button type="button" onClick={() => setSelected(null)} aria-label="Close detail">
                <X className="h-6 w-6" aria-hidden="true" />
              </button>
            </div>

            {detailLoading && !selected && <p className="mt-4 text-sm text-[var(--color-text-secondary)]">Loading…</p>}

            {selected && (
              <>
                <div className="mt-4 grid grid-cols-2 gap-2 text-xs sm:grid-cols-4">
                  <Fact label="Status" value={selected.status_label} />
                  <Fact label="Station" value={selected.kitchen_station || "Unassigned"} />
                  <Fact label="Staff" value={selected.assigned_staff || "Unassigned"} />
                  <Fact label="Deadline" value={`${formatDate(selected.fulfilment_date)} ${formatTime(selected.required_ready_at)}`} />
                </div>

                <section className="mt-5">
                  <h3 className="text-sm font-semibold">Preparation items</h3>
                  <ul className="mt-2 space-y-1 text-sm">
                    {selected.items.map((item) => (
                      <li key={item.id} className="flex items-center justify-between rounded-lg px-2 py-1.5" style={{ background: "var(--color-surface-secondary)" }}>
                        <span>
                          {item.item_name}
                          {item.student_label ? ` · ${item.student_label}` : ""}
                          {item.meal_group_label ? ` · ${item.meal_group_label}` : ""}
                        </span>
                        <span className="font-semibold">×{item.quantity}</span>
                      </li>
                    ))}
                  </ul>
                </section>

                <section className="mt-5">
                  <h3 className="text-sm font-semibold">Dietary and allergen instructions</h3>
                  {selected.dietary === null ? (
                    <p className="mt-2 rounded-lg px-3 py-2 text-xs" style={{ background: "var(--color-surface-secondary)" }}>
                      Dietary detail is restricted for your account.
                    </p>
                  ) : selected.dietary.length === 0 ? (
                    <p className="mt-2 rounded-lg px-3 py-2 text-xs" style={{ background: "rgba(169,120,50,0.14)", color: "var(--color-warning)" }}>
                      {selected.dietary_notice}
                    </p>
                  ) : (
                    <ul className="mt-2 space-y-2">
                      {selected.dietary.map((warning) => {
                        const critical = warning.severity === "safety_critical";
                        return (
                          <li
                            key={warning.id}
                            className="rounded-lg border px-3 py-2 text-xs"
                            style={{
                              borderColor: critical ? "var(--color-danger)" : "var(--color-border)",
                              background: critical ? "rgba(184,76,69,0.08)" : "transparent",
                            }}
                          >
                            <p className="font-semibold" style={{ color: critical ? "var(--color-danger)" : "var(--color-text)" }}>
                              {critical ? "ALLERGY / SAFETY CRITICAL" : "Dietary requirement"}
                              {warning.allergen ? ` · ${warning.allergen}` : ""}
                              {warning.restriction_type ? ` · ${warning.restriction_type}` : ""}
                            </p>
                            {warning.ingredients_to_avoid && <p className="mt-1">Avoid: {warning.ingredients_to_avoid}</p>}
                            {warning.preparation_instructions && <p className="mt-1">Prepare: {warning.preparation_instructions}</p>}
                            {warning.packaging_instructions && <p className="mt-1">Package: {warning.packaging_instructions}</p>}
                            {warning.cross_contact_instructions && <p className="mt-1">Cross-contact: {warning.cross_contact_instructions}</p>}
                            <p className="mt-1 text-[var(--color-text-secondary)]">
                              {warning.acknowledged_at ? "Acknowledged" : "Not yet acknowledged"}
                            </p>
                          </li>
                        );
                      })}
                    </ul>
                  )}
                  {selected.dietary && selected.dietary.some((warning) => warning.severity === "safety_critical" && !warning.acknowledged_at) && canOperate && (
                    <button
                      type="button"
                      onClick={() => void acknowledge(selected.id)}
                      className="mt-2 min-h-10 rounded-xl px-3 text-xs font-semibold"
                      style={{ background: "var(--color-danger)", color: "#fff" }}
                    >
                      Acknowledge safety-critical warnings
                    </button>
                  )}
                  <p className="mt-2 text-[11px] text-[var(--color-text-secondary)]">
                    {selected.dietary_notice ?? "Recorded customer requirements only."}
                  </p>
                </section>

                <section className="mt-5">
                  <h3 className="text-sm font-semibold">Actions</h3>
                  <div className="mt-2 flex flex-wrap gap-2">
                    {canOperate && selected.status === "queued" && (
                      <ActionButton label="Acknowledge" icon={CheckCircle2} busy={busyId === selected.id} onClick={() => void runAction(selected.id, "acknowledge", undefined, "Work acknowledged.")} />
                    )}
                    {canOperate && selected.status === "accepted" && (
                      <ActionButton label="Start preparation" icon={Play} busy={busyId === selected.id} onClick={() => void runAction(selected.id, "start", undefined, "Preparation started.")} />
                    )}
                    {canOperate && selected.status === "preparing" && (
                      <ActionButton
                        label="Add progress note"
                        icon={Clock}
                        busy={busyId === selected.id}
                        onClick={async () => {
                          const note = await prompt({ title: "Progress note", message: "Record a short preparation progress note.", label: "Note", confirmLabel: "Save" });
                          if (note) await runAction(selected.id, "progress", { note }, "Progress recorded.");
                        }}
                      />
                    )}
                    {canOperate && selected.status === "preparing" && (
                      <ActionButton label="Complete preparation" icon={CheckCircle2} busy={busyId === selected.id} onClick={() => void runAction(selected.id, "complete", undefined, "Preparation completed.")} />
                    )}
                    {canOperate && selected.status === "preparation_completed" && (
                      <ActionButton label="Submit to quality" icon={ShieldAlert} busy={busyId === selected.id} onClick={() => void runAction(selected.id, "quality", undefined, "Sent to quality check.")} />
                    )}
                    {canQuality && selected.status === "quality_check" && (
                      <>
                        <ActionButton label="Pass quality check" icon={CheckCircle2} busy={busyId === selected.id} onClick={() => void recordQuality(true)} />
                        <ActionButton label="Return for correction" icon={AlertTriangle} busy={busyId === selected.id} onClick={() => void recordQuality(false)} />
                      </>
                    )}
                    {canPack && selected.status === "ready_for_packaging" && (
                      <ActionButton label="Start packaging" icon={Package} busy={busyId === selected.id} onClick={() => void runAction(selected.id, "packaging/start", undefined, "Packaging started.")} />
                    )}
                    {canPack && selected.status === "packaged" && (
                      <ActionButton label="Complete packaging" icon={Package} busy={busyId === selected.id} onClick={() => void runAction(selected.id, "packaging/complete", undefined, "Packaging completed.")} />
                    )}
                    {canHandover && selected.status === "packaged" && (
                      <ActionButton label="Mark ready" icon={CheckCircle2} busy={busyId === selected.id} onClick={() => void runAction(selected.id, "ready", undefined, "Marked ready.")} />
                    )}
                    {canHandover && selected.status === "ready_for_collection" && (
                      <ActionButton label="Record handover" icon={CheckCircle2} busy={busyId === selected.id} onClick={() => void handover()} />
                    )}
                  </div>
                  {selected.status === "ready_for_dispatch" && (
                    <p className="mt-2 text-xs text-[var(--color-text-secondary)]">
                      Dispatch is handled in the delivery lane; kitchen handover is complete.
                    </p>
                  )}
                </section>

                {canAssign && (
                  <section className="mt-5">
                    <h3 className="text-sm font-semibold">Assignment</h3>
                    <div className="mt-2 grid gap-2 sm:grid-cols-3">
                      <select
                        value={staffDraft}
                        onChange={(event) => setStaffDraft(event.target.value)}
                        className="min-h-11 rounded-xl border bg-[var(--color-surface)] px-3 text-sm"
                        style={borderStyle}
                        aria-label="Assigned staff"
                      >
                        <option value="">Unassigned</option>
                        {staff.map((member) => (
                          <option key={member.id} value={member.id}>{member.name}</option>
                        ))}
                      </select>
                      <select
                        value={stationDraft}
                        onChange={(event) => setStationDraft(event.target.value)}
                        className="min-h-11 rounded-xl border bg-[var(--color-surface)] px-3 text-sm"
                        style={borderStyle}
                        aria-label="Preparation station"
                      >
                        <option value="">No station</option>
                        {stations.filter((station) => station.is_active).map((station) => (
                          <option key={station.id} value={station.name}>{station.name}</option>
                        ))}
                      </select>
                      <button
                        type="button"
                        onClick={async () => {
                          const station = stations.find((row) => row.name === stationDraft);
                          try {
                            await api.patch(`/admin/kitchen/jobs/${selected.id}/assign`, {
                              assigned_staff_id: staffDraft ? Number(staffDraft) : null,
                              kitchen_station_id: station ? station.id : null,
                            });
                            success("Assignment saved.");
                            await refreshAll();
                            await openDetail(selected.id);
                          } catch (requestError) {
                            toastError(apiMessage(requestError, "The assignment could not be saved."));
                          }
                        }}
                        className="min-h-11 rounded-xl px-3 text-sm font-semibold"
                        style={{ background: "var(--color-accent)", color: "var(--color-on-accent)" }}
                      >
                        Save assignment
                      </button>
                    </div>
                  </section>
                )}

                <section className="mt-5">
                  <h3 className="text-sm font-semibold">Activity</h3>
                  <ol className="mt-2 space-y-1 text-xs">
                    {selected.history.slice(0, 12).map((entry) => (
                      <li key={entry.id} className="rounded-lg px-2 py-1" style={{ background: "var(--color-surface-secondary)" }}>
                        <span className="font-semibold">{entry.event_type.replaceAll("_", " ")}</span>
                        {entry.new_status ? ` → ${entry.new_status}` : ""}
                        {entry.actor_label ? ` · ${entry.actor_label}` : ""}
                        {entry.note ? ` · ${entry.note}` : ""}
                      </li>
                    ))}
                  </ol>
                </section>
              </>
            )}
          </div>
        </div>
      )}
    </div>
  );

  async function handover() {
    if (!selected) return;
    const reference = await prompt({
      title: "Record handover",
      message: "Record the receiving person or reference. This completes kitchen handover for the job.",
      label: "Receiving reference",
      confirmLabel: "Record handover",
    });
    if (reference === null) return;
    await runAction(selected.id, "handover", { recipient_reference: reference || undefined }, "Handover recorded.");
  }

  async function completeAlert(alert: Alert) {
    const note = await prompt({
      title: "Review delay",
      message: `${alert.reference ?? "Work"} is ${alert.delay_minutes ?? 0} minutes past its expected completion.`,
      label: "Review note",
      confirmLabel: "Acknowledge",
    });
    if (note === null) return;
    try {
      await api.post(`/admin/kitchen/alerts/${alert.id}/acknowledge`, { note: note || null });
      success("Delay reviewed.");
      await loadAlerts();
    } catch (requestError) {
      toastError(apiMessage(requestError, "The alert could not be acknowledged."));
    }
  }
}

function Fact({ label, value }: { label: string; value: string }) {
  return (
    <div className="rounded-lg px-2 py-1.5" style={{ background: "var(--color-surface-secondary)" }}>
      <p className="text-[10px] font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">{label}</p>
      <p className="mt-0.5 font-medium">{value}</p>
    </div>
  );
}

function ActionButton({
  label,
  icon: Icon,
  busy,
  onClick,
}: {
  label: string;
  icon: typeof Play;
  busy: boolean;
  onClick: () => void;
}) {
  return (
    <button
      type="button"
      onClick={onClick}
      disabled={busy}
      className="inline-flex min-h-10 items-center gap-1.5 rounded-xl px-3 text-xs font-semibold disabled:opacity-60"
      style={{ background: "var(--color-accent)", color: "var(--color-on-accent)" }}
    >
      <Icon className="h-4 w-4" aria-hidden="true" /> {label}
    </button>
  );
}
