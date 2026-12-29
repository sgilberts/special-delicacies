import { useCallback, useEffect, useState } from "react";
import { AlertCircle, CheckCircle2, Database, History, LoaderCircle, RefreshCw, Rocket, ShieldAlert, Wrench } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import Tooltip from "@/components/ui/Tooltip";
import {
  ErrorBanner, Modal, PageHeader, Panel, StatCard, StatusPill,
  buttonPrimary, buttonSecondary, inputClass,
} from "@/components/inventory/InventoryUi";

interface DeploymentStatus {
  initialized: boolean;
  initialized_at: string | null;
  last_install_at: string | null;
  management_enabled: boolean;
  environment: string;
  database: { connected: boolean; driver: string; database: string; error?: string };
  migrations: { pending: string[]; pending_count: number; applied_count: number; repository: boolean };
  seeders: Array<{ key: string; label: string; group: "essential" | "bootstrap"; description: string; last_status: string | null; last_run_at: string | null }>;
  operations: Array<{ id: number; action: string; status: string; actor: string; environment: string | null; summary: string | null; finished_at: string | null }>;
  capabilities: { migrate: boolean; seed: boolean };
}

type Action = { kind: "migrate"; mode: "normal" | "force" } | { kind: "seed"; seeder: string; label: string };

const CONFIRMATIONS: Record<Action["kind"], string> = { migrate: "RUN MIGRATIONS", seed: "RUN SEEDER" };

export default function AdminDeploymentPage() {
  const { user } = useAuth();
  const isSuperAdmin = user?.roles?.includes("super-admin") ?? false;

  const [status, setStatus] = useState<DeploymentStatus | null>(null);
  const [loading, setLoading] = useState(true);
  const [unavailable, setUnavailable] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [action, setAction] = useState<Action | null>(null);
  const [confirmation, setConfirmation] = useState("");
  const [running, setRunning] = useState(false);
  const [result, setResult] = useState<{ ok: boolean; text: string } | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get<{ data: DeploymentStatus }>("/admin/deployment/status");
      setStatus(response.data.data);
      setUnavailable(false);
    } catch (err: unknown) {
      const code = (err as { response?: { status?: number } })?.response?.status;
      if (code === 404) setUnavailable(true);
      else setError("Deployment status could not be loaded.");
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => { void load(); }, [load]);

  async function run() {
    if (!action) return;
    setRunning(true);
    setError("");
    setNotice("");
    setResult(null);
    try {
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
      setAction(null);
      setConfirmation("");
      await load();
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

  if (unavailable || !isSuperAdmin) {
    return (
      <div className="mx-auto max-w-xl py-16 text-center">
        <ShieldAlert size={28} className="mx-auto text-[var(--color-text-secondary)]" aria-hidden="true" />
        <h1 className="mt-3 text-lg font-bold text-[var(--color-text)]">Page not available</h1>
        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
          This page is not available. If deployment management was switched off, a Super Administrator can enable it
          again from Restaurant Settings.
        </p>
      </div>
    );
  }

  return (
    <div className="space-y-6">
      <PageHeader
        title="Deployment"
        subtitle="Database connectivity, pending migrations, approved seeders and hosting configuration."
        actions={
          <button type="button" onClick={() => void load()} className={buttonSecondary} disabled={loading}>
            <RefreshCw size={15} className={loading ? "animate-spin" : ""} aria-hidden="true" /> Refresh
          </button>
        }
      />

      {error && <ErrorBanner message={error} />}
      {notice && (
        <p role="status" className="flex items-start gap-2 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm text-emerald-700 dark:text-emerald-300">
          <CheckCircle2 size={16} className="mt-0.5 shrink-0" aria-hidden="true" /> {notice}
        </p>
      )}

      {loading && !status ? (
        <p className="flex items-center gap-2 text-sm text-[var(--color-text-secondary)]">
          <LoaderCircle size={15} className="animate-spin" aria-hidden="true" /> Loading deployment status…
        </p>
      ) : status && (
        <>
          <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <StatCard label="Deployment" value={status.initialized ? "Initialised" : "Not initialised"} tone={status.initialized ? "success" : "warning"} hint={status.initialized_at ? new Date(status.initialized_at).toLocaleDateString() : "Run deploy:install on the server"} />
            <StatCard label="Database" value={status.database.connected ? "Connected" : "Unreachable"} tone={status.database.connected ? "success" : "danger"} hint={`${status.database.driver} · ${status.database.database}`} />
            <StatCard label="Pending migrations" value={status.migrations.pending_count} tone={status.migrations.pending_count > 0 ? "warning" : "neutral"} hint={`${status.migrations.applied_count} applied`} />
            <StatCard label="Environment" value={status.environment} tone="neutral" hint={status.management_enabled ? "Management enabled" : "Management disabled"} />
          </div>

          {!status.database.connected && (
            <p role="alert" className="flex items-start gap-2 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-700 dark:text-rose-300">
              <AlertCircle size={16} className="mt-0.5 shrink-0" aria-hidden="true" />
              {status.database.error ?? "The database could not be reached."}
            </p>
          )}

          <Panel>
            <div className="flex flex-wrap items-start justify-between gap-3">
              <div>
                <h2 className="flex items-center gap-2 text-base font-bold text-[var(--color-text)]"><Database size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Migrations</h2>
                <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                  Both modes apply <strong>pending</strong> migrations only. They never reset, refresh or wipe the database,
                  and Laravel's migration table stays authoritative.
                </p>
              </div>
              <div className="flex flex-wrap gap-2">
                <Tooltip label="Apply only migrations that have not run yet">
                  <button type="button" className={buttonPrimary} disabled={!status.capabilities.migrate || running} onClick={() => { setAction({ kind: "migrate", mode: "normal" }); setConfirmation(""); setResult(null); }}>
                    <Wrench size={15} aria-hidden="true" /> Run pending migrations
                  </button>
                </Tooltip>
                <Tooltip label="Same pending migrations with Laravel's production confirmation flag supplied explicitly">
                  <button type="button" className={buttonSecondary} disabled={!status.capabilities.migrate || running} onClick={() => { setAction({ kind: "migrate", mode: "force" }); setConfirmation(""); setResult(null); }}>
                    <Rocket size={15} aria-hidden="true" /> Force run (production)
                  </button>
                </Tooltip>
              </div>
            </div>

            {status.migrations.pending_count > 0 ? (
              <ul className="mt-4 space-y-1 rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3 font-mono text-xs text-[var(--color-text-secondary)]">
                {status.migrations.pending.map((migration) => <li key={migration}>{migration}</li>)}
              </ul>
            ) : (
              <p className="mt-4 rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3 text-sm text-[var(--color-text-secondary)]">
                Nothing to migrate — every migration in the repository has been applied.
              </p>
            )}
          </Panel>

          <Panel>
            <h2 className="flex items-center gap-2 text-base font-bold text-[var(--color-text)]"><Wrench size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Approved seeders</h2>
            <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
              Only these seeders may run here. Each one creates missing records and never overwrites existing data,
              roles, settings or passwords, so a retry is safe.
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
                    <button
                      type="button"
                      className={buttonSecondary}
                      disabled={!status.capabilities.seed || running}
                      onClick={() => { setAction({ kind: "seed", seeder: seeder.key, label: seeder.label }); setConfirmation(""); setResult(null); }}
                    >
                      Run
                    </button>
                  </div>
                </article>
              ))}
            </div>
          </Panel>

          <Panel>
            <h2 className="flex items-center gap-2 text-base font-bold text-[var(--color-text)]"><History size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Recent deployment operations</h2>
            {status.operations.length === 0 ? (
              <p className="mt-3 text-sm text-[var(--color-text-secondary)]">No deployment operations recorded yet.</p>
            ) : (
              <div className="mt-3 overflow-x-auto">
                <table className="w-full min-w-[560px] text-left text-sm">
                  <thead>
                    <tr className="border-b border-[var(--color-border)] text-[11px] uppercase tracking-wider text-[var(--color-text-secondary)]">
                      <th className="py-2 pr-3">Action</th>
                      <th className="py-2 pr-3">Result</th>
                      <th className="py-2 pr-3">Actor</th>
                      <th className="py-2">When</th>
                    </tr>
                  </thead>
                  <tbody>
                    {status.operations.map((operation) => (
                      <tr key={operation.id} className="border-b border-[var(--color-border)]/60 last:border-0">
                        <td className="py-2 pr-3 font-mono text-xs">{operation.action}</td>
                        <td className="py-2 pr-3"><StatusPill label={operation.status} tone={operation.status === "success" ? "success" : operation.status === "failed" ? "danger" : "warning"} /></td>
                        <td className="py-2 pr-3 text-xs text-[var(--color-text-secondary)]">{operation.actor}</td>
                        <td className="py-2 text-xs text-[var(--color-text-secondary)]">{operation.finished_at ? new Date(operation.finished_at).toLocaleString() : "—"}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </Panel>

          <HostingSettingsPanel />
        </>
      )}

      {action && (
        <Modal
          title={action.kind === "migrate" ? (action.mode === "force" ? "Force migration run" : "Run pending migrations") : `Run ${action.label}`}
          onClose={() => { if (!running) { setAction(null); setConfirmation(""); } }}
          footer={
            <div className="flex justify-end gap-2">
              <button type="button" className={buttonSecondary} disabled={running} onClick={() => { setAction(null); setConfirmation(""); }}>Cancel</button>
              <button type="button" className={buttonPrimary} disabled={running || confirmation !== CONFIRMATIONS[action.kind]} onClick={() => void run()}>
                {running ? <LoaderCircle size={15} className="animate-spin" aria-hidden="true" /> : null}
                {running ? "Running…" : "Run now"}
              </button>
            </div>
          }
        >
          <div className="space-y-3 text-sm text-[var(--color-text-secondary)]">
            {action.kind === "migrate" ? (
              <p>
                This applies the pending migrations listed above. It preserves existing data and Laravel's migration
                tracking. {action.mode === "force"
                  ? "The force flag only supplies Laravel's production confirmation; it is not a database reset."
                  : "Laravel requires the production confirmation flag for a non-interactive run; the server supplies it automatically."}
              </p>
            ) : (
              <p>This runs the approved “{action.label}” seeder. Missing records are created; existing ones are left untouched.</p>
            )}
            {result && !result.ok && (
              <pre className="max-h-48 overflow-auto whitespace-pre-wrap rounded-lg border border-rose-500/30 bg-rose-500/10 p-2 text-xs text-rose-700 dark:text-rose-300">{result.text}</pre>
            )}
            <label className="block">
              <span className="mb-1 block text-xs font-bold uppercase tracking-wider">Type {CONFIRMATIONS[action.kind]} to confirm</span>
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
  const [values, setValues] = useState({ app_url: "", cors_allowed_origins: "", sanctum_stateful_domains: "" });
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
      <h2 className="text-base font-bold text-[var(--color-text)]">Hosting URLs</h2>
      <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Written to the backend environment file. Changes apply after the cached config is cleared.</p>
      {message && (
        <p role="status" className={`mt-3 rounded-xl border p-3 text-sm ${message.ok ? "border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300" : "border-rose-500/30 bg-rose-500/10 text-rose-700 dark:text-rose-300"}`}>{message.text}</p>
      )}
      {loading ? (
        <p className="mt-3 flex items-center gap-2 text-sm text-[var(--color-text-secondary)]"><LoaderCircle size={15} className="animate-spin" aria-hidden="true" /> Loading…</p>
      ) : (
        <div className="mt-4 grid gap-3 md:grid-cols-3">
          {([
            ["app_url", "Application URL"],
            ["cors_allowed_origins", "CORS allowed origins"],
            ["sanctum_stateful_domains", "Sanctum stateful domains"],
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
