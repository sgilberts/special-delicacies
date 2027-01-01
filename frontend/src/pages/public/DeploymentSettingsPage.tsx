import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import {
  AlertCircle, CheckCircle2, Database, HardDrive, History, LoaderCircle, Lock,
  RefreshCw, Rocket, ServerCog, ShieldCheck, Wrench, Zap,
} from "lucide-react";
import api from "@/lib/api";
import { getApiBaseUrl } from "@/lib/apiBaseUrl";
import { useAuth } from "@/app/providers/useAuth";
import { useDeploymentAvailability } from "@/hooks/useDeploymentAvailability";
import {
  canOperateDeployment, DEPLOYMENT_AVAILABILITY_EVENT,
} from "@/lib/deploymentVisibility";
import {
  ErrorBanner, Modal, Panel, StatCard, StatusPill,
  buttonPrimary, buttonSecondary, inputClass,
} from "@/components/inventory/InventoryUi";
import SyncBuildManager from "@/components/admin/deployment/SyncBuildManager";
import NotFoundPage from "@/pages/public/NotFoundPage";

interface Seeder {
  key: string;
  label: string;
  group: "essential" | "bootstrap";
  description: string;
  last_status: string | null;
  last_run_at: string | null;
}

interface Operation {
  id: number;
  action: string;
  status: string;
  actor?: string;
  summary: string | null;
  finished_at: string | null;
}

interface HealthEntry {
  ok: boolean;
  detail: string;
}

/** The public, non-sensitive read every visitor gets. */
interface DeploymentOverview {
  initialized: boolean;
  initialized_at: string | null;
  last_install_at: string | null;
  management_enabled: boolean;
  environment: string;
  database: { connected: boolean; driver: string; database?: string; error?: string };
  migrations: { applied_count: number; pending_count: number; pending?: string[]; repository?: boolean };
  seeders: Seeder[];
  operations: Operation[];
  health: Record<string, HealthEntry>;
}

/** The Super Administrator read, which adds pending names, actors and capabilities. */
interface AdminStatus extends DeploymentOverview {
  capabilities: { migrate: boolean; seed: boolean };
}

type Action =
  | { kind: "migrate"; mode: "normal" | "force" }
  | { kind: "seed"; seeder: string; label: string }
  | { kind: "maintenance"; action: "optimize" | "optimize-clear" | "storage-link"; label: string; confirmation: string; description: string };

const CONFIRMATIONS: Record<string, string> = {
  migrate: "RUN MIGRATIONS",
  seed: "RUN SEEDER",
};

const MAINTENANCE: Array<{ action: "optimize" | "optimize-clear" | "storage-link"; label: string; confirmation: string; description: string }> = [
  {
    action: "optimize",
    label: "Optimise Application",
    confirmation: "OPTIMISE APPLICATION",
    description: "Caches configuration, routes and views so the application boots faster. Nothing is deleted.",
  },
  {
    action: "optimize-clear",
    label: "Clear All",
    confirmation: "CLEAR CACHES",
    description: "Clears the compiled configuration, route and view caches. Records, uploads and configuration are untouched.",
  },
  {
    action: "storage-link",
    label: "Create storage link",
    confirmation: "CREATE STORAGE LINK",
    description: "Publishes public/storage so uploaded branding and menu images are served. Existing files are kept.",
  },
];

export default function DeploymentSettingsPage() {
  const availability = useDeploymentAvailability();
  const { user } = useAuth();
  const [independentAccess, setIndependentAccess] = useState(false);
  const canManage = canOperateDeployment(availability, user?.roles) || independentAccess;

  const [overview, setOverview] = useState<DeploymentOverview | null>(null);
  const [adminStatus, setAdminStatus] = useState<AdminStatus | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [justDisabled, setJustDisabled] = useState(false);
  const [action, setAction] = useState<Action | null>(null);
  const [confirmation, setConfirmation] = useState("");
  const [running, setRunning] = useState(false);
  const [result, setResult] = useState<{ ok: boolean; text: string } | null>(null);
  const [accessPairingError] = useState(() => new URLSearchParams(window.location.search).get("deployment-access") === "invalid");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get<{ data: DeploymentOverview }>("/deployment/overview");
      setOverview(response.data.data);
    } catch (err: unknown) {
      const status = (err as { response?: { status?: number } })?.response?.status;
      if (status === 404) {
        setOverview(null);
        setJustDisabled(false);
      } else {
        setError("The deployment overview could not be loaded.");
      }
    } finally {
      setLoading(false);
    }
  }, []);

  const loadAdmin = useCallback(async () => {
    if (!canManage) {
      setAdminStatus(null);
      return;
    }
    try {
      const response = await api.get<{ data: AdminStatus }>("/admin/deployment/status");
      setAdminStatus(response.data.data);
    } catch {
      // The public overview still renders; the protected detail is optional.
      setAdminStatus(null);
    }
  }, [canManage]);

  useEffect(() => { void load(); }, [load]);
  useEffect(() => { void loadAdmin(); }, [loadAdmin]);
  useEffect(() => {
    let active = true;
    void api.get<{ data: { authorized: boolean } }>("/deployment/access/status")
      .then((response) => { if (active) setIndependentAccess(response.data.data.authorized); })
      .catch(() => { if (active) setIndependentAccess(false); });
    return () => { active = false; };
  }, []);

  async function run() {
    if (!action) return;
    setRunning(true);
    setError("");
    setNotice("");
    setResult(null);
    try {
      if (action.kind === "maintenance") {
        const response = await api.post<{ message: string; data: { command: string; output: string } }>(
          `/admin/deployment-actions/${action.action}`,
          { confirmation },
        );
        setResult({ ok: true, text: `${response.data.message}\n\n${response.data.data.output}` });
        setNotice(`${action.label} completed.`);
      } else {
        const body = action.kind === "migrate"
          ? { mode: action.mode, confirmation }
          : { seeder: action.seeder, confirmation };
        const endpoint = action.kind === "migrate" ? "/admin/deployment/migrate" : "/admin/deployment/seed";
        const response = await api.post<{ message: string; data: { output?: string; applied?: string[]; remaining?: string[] } }>(endpoint, body);
        const data = response.data.data;
        const applied = data.applied?.length ? `Applied ${data.applied.length} migration(s). ` : "";
        const remaining = typeof data.remaining?.length === "number" ? `${data.remaining.length} still pending.` : "";
        setResult({ ok: true, text: `${response.data.message} ${applied}${remaining}`.trim() });
        setNotice(response.data.message);
      }
      setAction(null);
      setConfirmation("");
      await Promise.all([load(), loadAdmin()]);
    } catch (err: unknown) {
      const response = (err as { response?: { status?: number; data?: { message?: string; data?: { output?: string } } } })?.response;
      const message = response?.data?.message || "The action could not run.";
      setResult({ ok: false, text: response?.data?.data?.output ? `${message}\n\n${response.data.data.output}` : message });
      setAction(null);
      setConfirmation("");
    } finally {
      setRunning(false);
    }
  }

  async function setAvailability(enabled: boolean) {
    setRunning(true);
    setError("");
    setNotice("");
    try {
      const response = await api.put<{ message: string; data: { enabled: boolean } }>(
        "/admin/deployment-management",
        { enabled },
      );
      setNotice(response.data.message);
      // The footer and every other tab re-read the switch immediately.
      window.dispatchEvent(new Event(DEPLOYMENT_AVAILABILITY_EVENT));
      if (!enabled) {
        setJustDisabled(true);
      } else {
        await load();
      }
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(message || "The availability setting could not be saved.");
    } finally {
      setRunning(false);
    }
  }

  // The backend answers 404 while the feature is off: the page does not exist.
  if (availability === false && !justDisabled) {
    return <NotFoundPage />;
  }

  // The protected status carries capabilities and actor details but no health
  // probes, so the tiles keep reading the live checks from the public overview
  // instead of falling back to "No reading" while a Super Administrator is
  // signed in.
  const status = adminStatus ? { ...adminStatus, health: overview?.health ?? adminStatus.health } : overview;
  const operations = status?.operations ?? [];

  return (
    <div className="max-w-[1440px] mx-auto px-4 md:px-6 lg:px-10 py-10 md:py-12 space-y-6">
      <header className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <p className="text-xs font-bold uppercase tracking-[0.2em] text-[var(--color-accent)]">Deployment</p>
          <h1 className="font-display mt-1 text-2xl md:text-3xl font-extrabold text-[var(--color-text)]">Deployment Settings</h1>
          <p className="mt-2 max-w-2xl text-sm text-[var(--color-text-secondary)]">
            Hosting health, migrations, approved seeders and maintenance for this installation. Anyone may read this
            page; deployment operations require an authorized deployment session.
          </p>
        </div>
        <div className="flex gap-2">
          {independentAccess && (
            <button type="button" onClick={() => {
              void api.post("/deployment/access/logout").finally(() => {
                setIndependentAccess(false);
                setAdminStatus(null);
              });
            }} className={buttonSecondary}>
              <Lock size={15} aria-hidden="true" /> Sign out
            </button>
          )}
          <button type="button" onClick={() => void Promise.all([load(), loadAdmin()])} className={buttonSecondary} disabled={loading}>
            <RefreshCw size={15} className={loading ? "animate-spin" : ""} aria-hidden="true" /> Refresh
          </button>
        </div>
      </header>

      {error && <ErrorBanner message={error} />}
      {notice && (
        <p role="status" className="flex items-start gap-2 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm text-emerald-700 dark:text-emerald-300">
          <CheckCircle2 size={16} className="mt-0.5 shrink-0" aria-hidden="true" /> {notice}
        </p>
      )}

      {justDisabled && (
        <Panel>
          <h2 className="flex items-center gap-2 text-base font-bold text-[var(--color-text)]">
            <Lock size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Deployment management is now disabled
          </h2>
          <p className="mt-2 text-sm text-[var(--color-text-secondary)]">
            This page and its API now answer 404, and the footer link has been removed. A Super Administrator can
            switch it back on from Restaurant Settings.
          </p>
          <Link to="/admin/settings" className={`${buttonPrimary} mt-4`}>Open Restaurant Settings</Link>
        </Panel>
      )}

      {availability === null || (loading && !status) ? (
        <p className="flex items-center gap-2 text-sm text-[var(--color-text-secondary)]">
          <LoaderCircle size={15} className="animate-spin" aria-hidden="true" /> Loading deployment status…
        </p>
      ) : !status ? (
        <ErrorBanner message="The deployment overview could not be loaded." />
      ) : (
        <>
          <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <StatCard label="Deployment" value={status.initialized ? "Initialised" : "Not initialised"} tone={status.initialized ? "success" : "warning"} hint={status.initialized_at ? new Date(status.initialized_at).toLocaleDateString() : "Run deploy:install on the server"} />
            <StatCard label="Database" value={status.database.connected ? "Connected" : "Unreachable"} tone={status.database.connected ? "success" : "danger"} hint={status.database.driver} />
            <StatCard label="Pending migrations" value={status.migrations.pending_count} tone={status.migrations.pending_count > 0 ? "warning" : "neutral"} hint={`${status.migrations.applied_count} applied`} />
            <StatCard label="Environment" value={status.environment} tone="neutral" hint={status.management_enabled ? "Management enabled" : "Management disabled"} />
          </div>

          <Panel>
            <h2 className="flex items-center gap-2 text-base font-bold text-[var(--color-text)]">
              <ServerCog size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Service health
            </h2>
            <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Each tile comes from a live check made for this request.</p>
            <div className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
              {(["backend", "database", "reverb", "storage"] as const).map((key) => {
                const entry = status.health?.[key];
                return (
                  <article key={key} className="rounded-xl border border-[var(--color-border)] p-3">
                    <div className="flex items-center justify-between gap-2">
                      <p className="text-sm font-semibold capitalize text-[var(--color-text)]">{key}</p>
                      <StatusPill label={entry?.ok ? "Healthy" : "Down"} tone={entry?.ok ? "success" : "danger"} />
                    </div>
                    <p className="mt-1 break-words text-xs text-[var(--color-text-secondary)]">{entry?.detail ?? "No reading"}</p>
                  </article>
                );
              })}
            </div>
          </Panel>

          {canManage ? (
            <Panel>
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                  <h2 className="flex items-center gap-2 text-base font-bold text-[var(--color-text)]">
                    <ShieldCheck size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Deployment Management Availability
                  </h2>
                  <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                    Enabled publishes this page and the footer link. Disabled removes both and makes every deployment
                    API answer 404; you can switch it back on from Restaurant Settings.
                  </p>
                </div>
                <div className="flex gap-2">
                  <button type="button" className={buttonPrimary} disabled={running || status.management_enabled} onClick={() => void setAvailability(true)}>Enabled</button>
                  <button type="button" className={buttonSecondary} disabled={running || !status.management_enabled} onClick={() => void setAvailability(false)}>Disabled</button>
                </div>
              </div>
            </Panel>
          ) : (
            <Panel>
              <h2 className="flex items-center gap-2 text-base font-bold text-[var(--color-text)]">
                <Lock size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Deployment access
              </h2>
              <p className="mt-2 text-sm text-[var(--color-text-secondary)]">
                Enter a one-time pairing code created on the deployment host to authorize this browser for deployment operations.
              </p>
              {accessPairingError && <p role="alert" className="mt-3 text-sm text-red-600">That pairing code is invalid, expired or already used.</p>}
              <form method="post" action={`${getApiBaseUrl()}/deployment/access/pair`} className="mt-4 flex flex-wrap items-end gap-3">
                <label className="min-w-64 flex-1 text-sm font-medium text-[var(--color-text)]">
                  One-time pairing code
                  <input name="pairing_code" type="password" autoComplete="one-time-code" required maxLength={200} className={`${inputClass} mt-1 w-full`} />
                </label>
                <button type="submit" className={buttonPrimary}>Authorize deployment access</button>
              </form>
            </Panel>
          )}

          {canManage && <SyncBuildManager />}

          <Panel>
            <div className="flex flex-wrap items-start justify-between gap-3">
              <div>
                <h2 className="flex items-center gap-2 text-base font-bold text-[var(--color-text)]"><Database size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Migrations</h2>
                <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                  Both modes apply <strong>pending</strong> migrations only. They never reset, refresh or wipe the database.
                </p>
              </div>
              {canManage && (
                <div className="flex flex-wrap gap-2">
                  <button type="button" className={buttonPrimary} disabled={!adminStatus?.capabilities.migrate || running} onClick={() => { setAction({ kind: "migrate", mode: "normal" }); setConfirmation(""); setResult(null); }}>
                    <Wrench size={15} aria-hidden="true" /> Run pending migrations
                  </button>
                  <button type="button" className={buttonSecondary} disabled={!adminStatus?.capabilities.migrate || running} onClick={() => { setAction({ kind: "migrate", mode: "force" }); setConfirmation(""); setResult(null); }}>
                    <Rocket size={15} aria-hidden="true" /> Force run (production)
                  </button>
                </div>
              )}
            </div>
            {status.migrations.pending_count > 0 && adminStatus?.migrations.pending?.length ? (
              <ul className="mt-4 space-y-1 rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3 font-mono text-xs text-[var(--color-text-secondary)]">
                {adminStatus.migrations.pending.map((migration) => <li key={migration}>{migration}</li>)}
              </ul>
            ) : (
              <p className="mt-4 rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3 text-sm text-[var(--color-text-secondary)]">
                {status.migrations.pending_count > 0
                  ? `${status.migrations.pending_count} migration(s) pending.`
                  : "Nothing to migrate — every migration in the repository has been applied."}
              </p>
            )}
          </Panel>

          <Panel>
            <h2 className="flex items-center gap-2 text-base font-bold text-[var(--color-text)]"><Wrench size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Approved seeders</h2>
            <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
              Only these seeders may run here. Each one creates missing records and never overwrites existing data.
            </p>
            <div className="mt-4 grid gap-3 md:grid-cols-2">
              {status.seeders.map((seeder) => (
                <article key={seeder.key} className="rounded-xl border border-[var(--color-border)] p-3">
                  <div className="flex items-start justify-between gap-2">
                    <div className="min-w-0">
                      <p className="text-sm font-semibold text-[var(--color-text)]">{seeder.label}</p>
                      <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{seeder.description}</p>
                    </div>
                    <StatusPill label={seeder.group === "essential" ? "Essential" : "Bootstrap"} tone={seeder.group === "essential" ? "success" : "warning"} />
                  </div>
                  <div className="mt-3 flex items-center justify-between gap-2">
                    <span className="text-xs text-[var(--color-text-secondary)]">
                      {seeder.last_run_at ? `Last run ${new Date(seeder.last_run_at).toLocaleString()} (${seeder.last_status})` : "Never run here"}
                    </span>
                    {canManage && (
                      <button
                        type="button"
                        className={buttonSecondary}
                        disabled={!adminStatus?.capabilities.seed || running}
                        onClick={() => { setAction({ kind: "seed", seeder: seeder.key, label: seeder.label }); setConfirmation(""); setResult(null); }}
                      >
                        Run
                      </button>
                    )}
                  </div>
                </article>
              ))}
            </div>
          </Panel>

          {canManage && (
            <Panel>
              <h2 className="flex items-center gap-2 text-base font-bold text-[var(--color-text)]"><Zap size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Optimisation &amp; maintenance</h2>
              <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                These run the approved Laravel commands. They clear generated caches and publish the storage link; they
                never delete customers, orders, reservations, payments, uploads or configuration.
              </p>
              <div className="mt-4 grid gap-3 md:grid-cols-3">
                {MAINTENANCE.map((item) => (
                  <article key={item.action} className="rounded-xl border border-[var(--color-border)] p-3">
                    <p className="text-sm font-semibold text-[var(--color-text)]">{item.label}</p>
                    <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{item.description}</p>
                    <button
                      type="button"
                      className={`${buttonSecondary} mt-3`}
                      disabled={running}
                      onClick={() => { setAction({ kind: "maintenance", ...item }); setConfirmation(""); setResult(null); }}
                    >
                      {item.action === "storage-link" ? <HardDrive size={15} aria-hidden="true" /> : <Zap size={15} aria-hidden="true" />} {item.label}
                    </button>
                  </article>
                ))}
              </div>
            </Panel>
          )}

          {canManage && <HostingSettingsPanel />}

          <Panel>
            <h2 className="flex items-center gap-2 text-base font-bold text-[var(--color-text)]"><History size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Recent deployment operations</h2>
            {operations.length === 0 ? (
              <p className="mt-3 text-sm text-[var(--color-text-secondary)]">No deployment operations recorded yet.</p>
            ) : (
              <div className="mt-3 overflow-x-auto">
                <table className="w-full min-w-[560px] text-left text-sm">
                  <thead>
                    <tr className="border-b border-[var(--color-border)] text-[11px] uppercase tracking-wider text-[var(--color-text-secondary)]">
                      <th className="py-2 pr-3">Action</th>
                      <th className="py-2 pr-3">Result</th>
                      {canManage && <th className="py-2 pr-3">Actor</th>}
                      <th className="py-2">When</th>
                    </tr>
                  </thead>
                  <tbody>
                    {operations.map((operation) => (
                      <tr key={operation.id} className="border-b border-[var(--color-border)]/60 last:border-0">
                        <td className="py-2 pr-3 font-mono text-xs">{operation.action}</td>
                        <td className="py-2 pr-3"><StatusPill label={operation.status} tone={operation.status === "success" ? "success" : operation.status === "failed" ? "danger" : "warning"} /></td>
                        {canManage && <td className="py-2 pr-3 text-xs text-[var(--color-text-secondary)]">{operation.actor ?? "—"}</td>}
                        <td className="py-2 text-xs text-[var(--color-text-secondary)]">{operation.finished_at ? new Date(operation.finished_at).toLocaleString() : "—"}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </Panel>
        </>
      )}

      {action && (
        <Modal
          title={action.kind === "migrate"
            ? (action.mode === "force" ? "Force migration run" : "Run pending migrations")
            : action.kind === "seed" ? `Run ${action.label}` : action.label}
          onClose={() => { if (!running) { setAction(null); setConfirmation(""); } }}
          footer={
            <div className="flex justify-end gap-2">
              <button type="button" className={buttonSecondary} disabled={running} onClick={() => { setAction(null); setConfirmation(""); }}>Cancel</button>
              <button
                type="button"
                className={buttonPrimary}
                disabled={running || confirmation !== (action.kind === "maintenance" ? action.confirmation : CONFIRMATIONS[action.kind])}
                onClick={() => void run()}
              >
                {running ? <LoaderCircle size={15} className="animate-spin" aria-hidden="true" /> : null}
                {running ? "Running…" : "Run now"}
              </button>
            </div>
          }
        >
          <div className="space-y-3 text-sm text-[var(--color-text-secondary)]">
            {action.kind === "migrate" && (
              <p>
                This applies the pending migrations listed above. It preserves existing data and Laravel's migration
                tracking. {action.mode === "force"
                  ? "The force flag only supplies Laravel's production confirmation; it is not a database reset."
                  : "Laravel requires the production confirmation flag for a non-interactive run; the server supplies it automatically."}
              </p>
            )}
            {action.kind === "seed" && (
              <p>This runs the approved “{action.label}” seeder. Missing records are created; existing ones are left untouched.</p>
            )}
            {action.kind === "maintenance" && <p>{action.description}</p>}
            {result && !result.ok && (
              <pre className="max-h-48 overflow-auto whitespace-pre-wrap rounded-lg border border-rose-500/30 bg-rose-500/10 p-2 text-xs text-rose-700 dark:text-rose-300">{result.text}</pre>
            )}
            <label className="block">
              <span className="mb-1 block text-xs font-bold uppercase tracking-wider">
                Type {action.kind === "maintenance" ? action.confirmation : CONFIRMATIONS[action.kind]} to confirm
              </span>
              <input value={confirmation} onChange={(event) => setConfirmation(event.target.value)} className={inputClass} autoComplete="off" />
            </label>
          </div>
        </Modal>
      )}

      {result && (
        <p role="status" className={`flex items-start gap-2 rounded-xl border p-3 text-sm ${result.ok ? "border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300" : "border-rose-500/30 bg-rose-500/10 text-rose-700 dark:text-rose-300"}`}>
          {result.ok ? <CheckCircle2 size={16} className="mt-0.5 shrink-0" aria-hidden="true" /> : <AlertCircle size={16} className="mt-0.5 shrink-0" aria-hidden="true" />}
          <span className="whitespace-pre-wrap">{result.text}</span>
        </p>
      )}
    </div>
  );
}

/** APP_URL, CORS and Sanctum domains, written to the backend .env. */
function HostingSettingsPanel() {
  const [values, setValues] = useState({
    app_url: "",
    cors_allowed_origins: "",
    sanctum_stateful_domains: "",
    frontend_url: "",
    reverb_host: "",
    reverb_port: "",
    reverb_scheme: "",
  });
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [message, setMessage] = useState<{ ok: boolean; text: string } | null>(null);

  useEffect(() => {
    void (async () => {
      try {
        const response = await api.get<{ data: typeof values }>("/admin/deployment-settings");
        setValues((current) => ({ ...current, ...response.data.data }));
      } catch {
        setMessage({ ok: false, text: "Hosting settings could not be loaded." });
      } finally {
        setLoading(false);
      }
    })();
  }, []);

  async function save() {
    setSaving(true);
    setMessage(null);
    try {
      const response = await api.put<{ message: string; data: typeof values }>("/admin/deployment-settings", values);
      setValues((current) => ({ ...current, ...response.data.data }));
      setMessage({ ok: true, text: response.data.message });
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setMessage({ ok: false, text: message || "Hosting settings could not be saved." });
    } finally {
      setSaving(false);
    }
  }

  return (
    <Panel>
      <h2 className="text-base font-bold text-[var(--color-text)]">Hosting &amp; service endpoints</h2>
      <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
        Written to the backend environment file. Changes apply after the cached config is cleared. Credentials
        (application keys, Reverb secrets, database passwords) are never shown or accepted here.
      </p>
      {message && (
        <p role="status" className={`mt-3 rounded-xl border p-3 text-sm ${message.ok ? "border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300" : "border-rose-500/30 bg-rose-500/10 text-rose-700 dark:text-rose-300"}`}>{message.text}</p>
      )}
      {loading ? (
        <p className="mt-3 flex items-center gap-2 text-sm text-[var(--color-text-secondary)]"><LoaderCircle size={15} className="animate-spin" aria-hidden="true" /> Loading…</p>
      ) : (
        <div className="mt-4 grid gap-3 md:grid-cols-2 lg:grid-cols-3">
          {([
            ["app_url", "Backend application URL"],
            ["frontend_url", "Public frontend URL"],
            ["cors_allowed_origins", "CORS allowed origins"],
            ["sanctum_stateful_domains", "Sanctum stateful domains"],
            ["reverb_host", "Reverb host"],
            ["reverb_port", "Reverb port"],
            ["reverb_scheme", "Reverb scheme (http/https)"],
          ] as const).map(([key, label]) => (
            <label key={key} className="block">
              <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">{label}</span>
              <input value={values[key]} onChange={(event) => setValues((current) => ({ ...current, [key]: event.target.value }))} className={inputClass} />
            </label>
          ))}
        </div>
      )}
      <div className="mt-4 flex justify-end">
        <button type="button" className={buttonPrimary} disabled={saving || loading} onClick={() => void save()}>
          {saving ? "Saving…" : "Save hosting URLs"}
        </button>
      </div>
    </Panel>
  );
}
